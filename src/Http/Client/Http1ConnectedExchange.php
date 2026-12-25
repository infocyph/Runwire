<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Client\Internal\ClientExchangeDeadline;
use Infocyph\Runwire\Http\Client\Internal\ClientReceiveFlow;
use Infocyph\Runwire\Http\Client\Internal\ClientUploadWakeup;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\TransientTransportException;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakReference;

/**
 * Experimental one-request HTTP/1.1 exchange on an already verified socket.
 *
 * No DNS, pooling, HTTP fallback or implicit redirect is performed here.
 * Upload production must call resumeUpload() when temporarily starved.
 */
final class Http1ConnectedExchange
{
    private readonly Closure $bodyCallback;

    private readonly Closure $completion;

    private readonly Closure $headCallback;

    private readonly Http1ClientResponseParser $parser;

    private readonly ?ClientReceiveFlow $receiveFlow;

    private readonly ?ClientResponseBodyObserver $responseObserver;

    private readonly Http1ClientRequestWriter $writer;

    private ?int $closeObserver = null;

    private bool $pumping = false;

    private bool $receivePaused = false;

    private bool $settled = false;

    private bool $started = false;

    private ?CancellationSubscription $subscription = null;

    private ?int $timer = null;

    private ?ClientUploadWakeup $uploadWakeup = null;

    /**
     * @param callable(int, \Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Connection, ?Throwable):void $onComplete
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $connection,
        private readonly ClientRequest $request,
        callable $onHeaders,
        callable $onBody,
        callable $onComplete,
    ) {
        $uri = $request->uriForSend();
        $parts = parse_url($uri);
        $tls = is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https';
        if ($connection->isEncrypted() !== $tls
            || $request->protocol->negotiate($connection->negotiatedProtocol(), $tls) !== ProtocolVersion::HTTP_1_1) {
            throw new InvalidArgumentException('HTTP/1.1 exchange requires the exact requested verified transport and ALPN.');
        }
        VerifiedOutboundTlsPeers::assertOrigin($connection, $uri);
        $this->headCallback = function (int $status, Headers $headers) use ($onHeaders): void {
            if (!$this->settled) {
                $onHeaders($status, $headers);
            }
        };
        $this->bodyCallback = function (string $bytes) use ($onBody): void {
            if (!$this->settled) {
                $onBody($bytes);
            }
        };
        $this->completion = Closure::fromCallable($onComplete);
        $this->responseObserver = $onBody instanceof ClientResponseBodyObserver ? $onBody : null;
        $this->receiveFlow = $this->responseObserver?->receiveFlow();
        $this->writer = new Http1ClientRequestWriter($request);
        $this->parser = new Http1ClientResponseParser($request->method === 'HEAD');
    }

    /**
     * Abort this logical request without returning a reusable connection.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function close(): void
    {
        if ($this->settled) {
            $this->retireTimer();

            return;
        }
        $this->finish(new RuntimeException('HTTP/1.1 exchange was closed before completion.'));
    }

    /**
     * Resume an incremental request body source after it has produced new data.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function resumeUpload(): void
    {
        if ($this->started && !$this->settled) {
            $this->pump();
        }
    }

    /**
     * Exclusively attach the connection and begin bounded request forwarding.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function start(): void
    {
        if ($this->started || $this->settled || !$this->connection->isPoolIdleSafe()) {
            throw new InvalidArgumentException('HTTP/1.1 exchange requires one fresh, unclaimed, open socket.');
        }
        $this->started = true;

        try {
            $this->receiveFlow?->attachH1($this->resumeReceive(...));
            $this->connection->handoffCallbacks(
                $this,
                function (): void {
                    $this->consume();
                },
                function (): void {
                    $this->pump();
                },
                function (): void {
                    $this->endOfInput();
                },
            );
            $this->closeObserver = $this->connection->registerCloseObserver(function (Connection $connection): void {
                $message = 'HTTP/1.1 connection closed during response.';
                $this->finish(match ($connection->closeReason()) {
                    CloseReason::PEER_CLOSED, CloseReason::READ_ERROR, CloseReason::WRITE_ERROR => new TransientTransportException($message),
                    default => new RuntimeException($message),
                });
            });
            if ($this->isSettled()) {
                return;
            }
            $this->armDeadline();
            $this->attachUploadWakeup();
            $this->pump();
        } catch (Throwable $error) {
            $this->finish($error);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \RuntimeException
     */
    private function armDeadline(): void
    {
        $token = $this->request->cancellation;
        $timeout = ClientExchangeDeadline::seconds($this->request, 'HTTP/1.1');

        $owner = WeakReference::create($this);
        $this->timer = $this->loop->delay($timeout, static function () use ($owner): void {
            $exchange = $owner->get();
            if ($exchange instanceof self) {
                $exchange->timer = null;
                $exchange->finish(new RuntimeException('HTTP/1.1 response deadline expired.'));
            }
        });
        $this->subscription = $token?->onCancel(function () use ($token): void {
            $this->finish(new CancelledException($token->reason() ?? CancellationReason::HOST_CANCELLED));
        });
    }

    private function attachUploadWakeup(): void
    {
        if ($this->settled || !$this->request->body instanceof ClientBodyReadyInterface) {
            return;
        }
        $owner = new ClientUploadWakeup($this->resumeUpload(...));
        $this->uploadWakeup = $owner;
        $owner->start($this->request->body);
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function consume(): void
    {
        if ($this->settled || $this->receivePaused) {
            return;
        }

        try {
            $remaining = 65_536;
            while ($remaining > 0 && $this->connection->receivedBytes() > 0 && !$this->isSettled()) {
                $bytes = $this->connection->read(min($remaining, 8_192));
                $remaining -= strlen($bytes);
                $this->parser->push(
                    $bytes,
                    $this->headCallback,
                    $this->bodyCallback,
                    function (): void {
                        $this->finish(null);
                    },
                );
                if ($this->receiveFlow !== null && $this->pauseReceive()) {
                    return;
                }
            }
            $this->continueReceive();
        } catch (Throwable $error) {
            $this->finish($error);
        }
    }

    /** @throws \Throwable */
    private function continueReceive(): void
    {
        if ($this->isSettled()) {
            return;
        }
        if ($this->connection->receivedBytes() > 0) {
            $this->loop->defer($this->consume(...));
        } elseif ($this->receiveFlow !== null && $this->connection->peerReadClosed()) {
            $this->endOfInput();
        }
    }

    private function deliverTrailers(?Throwable $error): ?Throwable
    {
        return $this->responseObserver === null ? $error : ClientResponseBodyObserver::complete($this->responseObserver, $this->parser->trailers(), $error);
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function endOfInput(): void
    {
        if ($this->settled) {
            return;
        }

        if ($this->receiveFlow !== null && $this->connection->receivedBytes() > 0) {
            $this->connection->preservePeerEof();
            $this->consume();

            return;
        }

        try {
            $this->parser->finish(function (): void {
                $this->finish(null);
            });
        } catch (Throwable $error) {
            $this->finish($error);
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function finish(?Throwable $error): void
    {
        if ($this->settled) {
            return;
        }
        $this->settled = true;
        $wakeup = $this->uploadWakeup;
        $this->uploadWakeup = null;

        try {
            $wakeup?->close();
        } catch (Throwable $failure) {
            $error ??= $failure;
        }
        $this->subscription?->unsubscribe();
        $this->subscription = null;
        $error = ConnectionCallbackDispatcher::retire($error, $this->retireTimer(...));
        if ($this->timer !== null) {
            ConnectionCallbackDispatcher::retire($error, $this->retireTimer(...));
        }
        if ($this->closeObserver !== null) {
            $this->connection->unregisterCloseObserver($this->closeObserver);
            $this->closeObserver = null;
        }
        if ($this->connection->callbacksOwnedBy($this)) {
            $this->connection->releaseCallbacks($this);
        }
        $error = $this->deliverTrailers($error);
        $canReuse = $error === null && $this->writer->done() && $this->parser->keepAlive()
            && $this->connection->isPoolIdleSafe();
        if (!$canReuse) {
            $error = ConnectionCallbackDispatcher::retire($error, $this->connection->abort(...));
        }
        ($this->completion)($canReuse ? $this->connection : null, $error);
    }

    private function isSettled(): bool
    {
        return $this->settled;
    }

    /** @throws \Throwable */
    private function pauseReceive(): bool
    {
        if ($this->isSettled() || $this->receiveFlow?->body->pressured() !== true) {
            return false;
        }
        $this->receivePaused = true;
        $this->connection->pauseReads();

        return true;
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function pump(): void
    {
        if ($this->settled || $this->pumping || $this->writer->done()) {
            return;
        }
        $this->pumping = true;

        try {
            for ($frames = 0; $frames < 8; ++$frames) {
                if (!$this->sendFrame()) {
                    return;
                }
            }
            // Yield after eight bounded chunks. Pressure-driven writes
            // resume from Connection::onDrain instead of spinning.
            if (!$this->connection->isWritePressured()) {
                $this->loop->defer(function (): void {
                    $this->pump();
                });
            }
        } catch (Throwable $error) {
            $this->finish($error);
        } finally {
            $this->pumping = false;
        }
    }

    /** @throws \Throwable */
    private function resumeReceive(): void
    {
        if ($this->settled || !$this->receivePaused) {
            return;
        }
        $this->receivePaused = false;

        try {
            $this->connection->resumeReads();
            $this->consume();
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, fn() => $this->finish($error));

            throw $error;
        }
    }

    /** Preserve a rejected native timer handle for bounded retry. @throws \Throwable */
    private function retireTimer(): void
    {
        if ($this->timer !== null) {
            $this->loop->cancel($this->timer);
            $this->timer = null;
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function sendFrame(): bool
    {
        if ($this->settled || $this->writer->done()) {
            return false;
        }

        $available = $this->connection->availableWriteBytes();
        if ($available < 32) {
            return false;
        }

        // Reserve framing overhead; the serialized body chunk must fit
        // even when a caller configures a much smaller send queue.
        $bytes = $this->writer->next(min(4_096, $available - 16));
        if (strlen($bytes) > $available) {
            throw new RuntimeException('HTTP/1.1 request head or trailer exceeds the bounded socket capacity.');
        }
        if ($bytes === '') {
            return false;
        }
        if (!$this->connection->write($bytes)->accepted()) {
            throw new RuntimeException('HTTP/1.1 request write exceeded the bounded socket capacity.');
        }

        return !$this->connection->isWritePressured();
    }
}
