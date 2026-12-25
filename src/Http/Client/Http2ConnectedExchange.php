<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Client\Internal\ClientExchangeDeadline;
use Infocyph\Runwire\Http\Client\Internal\ClientUploadWakeup;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientSession;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientWritePumpTrait;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Http2\FrameParser;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakReference;

/**
 * Experimental single-request HTTP/2 exchange on verified TLS ALPN h2.
 * Unpooled and one-shot: no stream multiplexing, trailers or server push.
 */
final class Http2ConnectedExchange
{
    use Http2ClientWritePumpTrait;

    private readonly Closure $completion;

    private readonly FrameParser $frames;

    private readonly ?ClientResponseBodyObserver $responseObserver;

    private readonly Http2ClientSession $session;

    private ?int $closeObserver = null;

    private string $outgoing = '';

    private bool $settled = false;

    private bool $started = false;

    private ?CancellationSubscription $subscription = null;

    private ?int $timer = null;

    private ?ClientUploadWakeup $uploadWakeup = null;

    /**
     * @param callable(int,\Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Connection,?Throwable):void $onComplete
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
        if ($connection->state() !== ConnectionState::OPEN || !$connection->isEncrypted()
            || $connection->negotiatedProtocol() !== 'h2'
            || $request->protocol->negotiate('h2', true) !== ProtocolVersion::HTTP_2) {
            throw new InvalidArgumentException('HTTP/2 exchange requires a live verified TLS h2 transport and approved protocol.');
        }

        VerifiedOutboundTlsPeers::assertOrigin($connection, $request->uriForSend());
        $this->session = new Http2ClientSession($request, $onHeaders, $onBody);
        $this->frames = new FrameParser();
        $this->completion = Closure::fromCallable($onComplete);
        $this->responseObserver = $onBody instanceof ClientResponseBodyObserver ? $onBody : null;
    }

    /**
     * Abort this connection-scoped request and release all callbacks.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function close(): void
    {
        if ($this->settled) {
            $failure = ConnectionCallbackDispatcher::retire(null, $this->retireLoopHandles(...), $this->connection->abort(...));
            if ($failure !== null) {
                throw $failure;
            }

            return;
        }
        $this->finish(new RuntimeException('HTTP/2 exchange closed before response completion.'));
    }

    /**
     * Resume temporarily starved upload production without polling.
     * @throws \Throwable
     */
    public function resumeUpload(): void
    {
        if ($this->started && !$this->settled) {
            $this->session->resumeUpload();
            $this->pump();
        }
    }

    /**
     * Bind to one open H2 socket and emit the protocol client preface.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function start(): void
    {
        if ($this->started || $this->settled || !$this->connection->isPoolIdleSafe()) {
            throw new InvalidArgumentException('HTTP/2 exchange requires a fresh live socket.');
        }
        $this->started = true;
        $this->outgoing = $this->session->start();

        try {
            $this->responseObserver?->receiveFlow()?->attachH2($this->resumeReceiveCredit(...));
            $this->connection->handoffCallbacks(
                $this,
                function (): void {
                    $this->consume();
                },
                function (): void {
                    $this->pump();
                },
                function (): void {
                    $this->finish(new RuntimeException('HTTP/2 peer disconnected before END_STREAM.'));
                },
            );
            if ($this->isSettled()) {
                return;
            }
            $this->closeObserver = $this->connection->registerCloseObserver(function (): void {
                $this->finish(new RuntimeException('HTTP/2 connection closed during response.'));
            });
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
        $seconds = ClientExchangeDeadline::seconds($this->request, 'HTTP/2');

        $owner = WeakReference::create($this);
        $this->timer = $this->loop->delay($seconds, static function (int $handle) use ($owner): void {
            $exchange = $owner->get();
            if ($exchange instanceof self && $exchange->timer === $handle) {
                $exchange->timer = null;
                $exchange->finish(new RuntimeException('HTTP/2 response deadline expired.'));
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
        if ($this->isSettled() || $this->consumeHandle !== null) {
            return;
        }

        try {
            for ($turn = 0; $turn < 8; ++$turn) {
                $bytes = $this->connection->receivedBytes() > 0
                    ? $this->connection->read(8_192)
                    : '';
                if ($this->processFrames($bytes)) {
                    return;
                }
                if ($this->connection->receivedBytes() === 0 && !$this->frames->hasCompleteFrame()) {
                    break;
                }
            }
            $this->pump();
            $this->scheduleConsume();
        } catch (Throwable $error) {
            $this->finish($error);
        }
    }

    private function deliverTrailers(?Throwable $error): ?Throwable
    {
        return $this->responseObserver === null ? $error : ClientResponseBodyObserver::complete($this->responseObserver, $this->session->trailers(), $error);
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
        $this->subscription?->unsubscribe();
        $this->subscription = null;
        $wakeup = $this->uploadWakeup;
        $this->uploadWakeup = null;
        $error = ConnectionCallbackDispatcher::retire($error, $this->session->abortUpload(...), function () use ($wakeup): void {
            $wakeup?->close();
        }, $this->retireLoopHandles(...));
        if ($this->timer !== null || $this->consumeHandle !== null || $this->pumpHandle !== null) {
            ConnectionCallbackDispatcher::retire($error, $this->retireLoopHandles(...));
        }
        $error = ConnectionCallbackDispatcher::retire($error, $this->retireCallbacks(...));
        // Not yet an active HTTP/2 connection pool: never advertise reuse.
        if ($error instanceof ConnectionError && $this->outgoing === '' && $this->connection->pendingWriteBytes() === 0) {
            try {
                $this->connection->write(FrameWriter::encode(FrameWriter::goAway(0, $error->errorCode)));
            } catch (Throwable) {
                // Best effort only: preserve the protocol error and abort even if the peer is gone.
            }
        }
        $this->outgoing = '';
        $error = ConnectionCallbackDispatcher::retire($error, $this->connection->abort(...));
        ($this->completion)(null, $this->deliverTrailers($error));
    }

    private function isSettled(): bool
    {
        return $this->settled;
    }

    /**
     * Consume at most one bounded frame batch and stop on response completion.
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function processFrames(string $bytes): bool
    {
        foreach ($this->frames->push($bytes, 32) as $frame) {
            $wire = $this->session->receive($frame);
            if ($this->settled) {
                return true;
            }
            $this->queue($wire);
            if ($this->session->done()) {
                $this->finish(null);

                return true;
            }
        }

        return false;
    }

    /** @throws \Throwable */
    private function pump(): void
    {
        try {
            $this->pumpTransport();
        } catch (Throwable $error) {
            $this->finish($error);
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function queue(string $wire): void
    {
        if ($wire === '') {
            return;
        }
        if (strlen($wire) > 131_072 - strlen($this->outgoing)) {
            throw new RuntimeException('HTTP/2 outbound control queue exceeded its memory budget.');
        }
        $this->outgoing .= $wire;
    }

    /** @throws \Throwable */
    private function resumeReceiveCredit(int $bytes): void
    {
        if ($this->settled) {
            return;
        }

        try {
            $this->queue(FrameWriter::encode(FrameWriter::windowUpdate(1, $bytes)));
            $this->pump();
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, fn() => $this->finish($error));

            throw $error;
        }
    }

    /** @throws \LogicException */
    private function retireCallbacks(): void
    {
        if ($this->closeObserver !== null) {
            $this->connection->unregisterCloseObserver($this->closeObserver);
            $this->closeObserver = null;
        }
        if ($this->connection->callbacksOwnedBy($this)) {
            $this->connection->releaseCallbacks($this);
        }
    }

    /** @throws \Throwable */
    private function retireLoopHandles(): void
    {
        $failure = ConnectionCallbackDispatcher::retire(null, $this->retireContinuations(...), function (): void {
            if ($this->timer !== null) {
                $this->loop->cancel($this->timer);
                $this->timer = null;
            }
        });
        if ($failure !== null) {
            throw $failure;
        }
    }
}
