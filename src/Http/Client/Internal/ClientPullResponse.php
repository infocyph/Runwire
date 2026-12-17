<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Deferred;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Client\ClientResponseInterface;
use Infocyph\Runwire\Http\Client\OutboundHttpHandle;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\RequestBodyInterface;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use LogicException;
use RuntimeException;
use Throwable;

/** @internal Scope-owned response metadata and the shared incremental body contract. */
final class ClientPullResponse implements ClientResponseInterface, RequestBodyInterface
{
    private readonly ClientReceiveFlow $flow;

    private readonly Deferred $head;

    private bool $closed = false;

    private ?Throwable $failure = null;

    private ?OutboundHttpHandle $handle = null;

    private ?Headers $headers = null;

    private ?int $shutdown = null;

    private ?int $status = null;

    private ?Headers $trailers = null;

    /**
     * @throws \Throwable
     */
    public function __construct(private readonly CoroutineScope $scope)
    {
        $this->flow = new ClientReceiveFlow();
        $this->head = $scope->deferred();
        $this->shutdown = $scope->registerShutdown($this->close(...));
    }

    /**
     * Wait for the final response head.
     * @throws \Throwable
     */
    public function awaitHeaders(): void
    {
        $this->head->future()->await();
    }

    /** Return this response's shared incremental body. */
    #[\Override]
    public function body(): RequestBodyInterface
    {
        return $this;
    }

    /** Report the unread application bytes. */
    #[\Override]
    public function bufferedBytes(): int
    {
        return $this->flow->body->bufferedBytes();
    }

    /**
     * Cancel an unfinished exchange and release buffered bytes and scope ownership.
     * @throws \Throwable
     */
    #[\Override]
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $handle = $this->handle;
        $this->handle = null;
        $this->flow->retire();
        $this->releaseScope();
        $failure = ConnectionCallbackDispatcher::retire(null, $this->flow->body->discardBuffered(...));
        $failure = ConnectionCallbackDispatcher::retire($failure, function () use ($handle): void {
            $handle?->cancel();
        }, function (): void {
            if (!$this->head->future()->isComplete()) {
                $this->head->reject(new RuntimeException('HTTP pull response closed before headers.'));
            }
        }, $this->flow->body->finish(...));
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Settle after trailers and transport retirement, including errors before or after headers.
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    public function complete(?Throwable $error): void
    {
        $this->handle = null;
        $this->flow->retire();
        if ($this->closed) {
            return;
        }
        $this->failure = $error;
        if ($this->status === null) {
            $this->releaseScope();
            $this->head->reject($error ?? new RuntimeException('HTTP exchange ended before response headers.'));

            return;
        }
        if ($this->bufferedBytes() === 0) {
            $this->releaseScope();
        }

        try {
            $this->flow->body->finish($error === null ? $this->trailers : null);
        } catch (Throwable $observerFailure) {
            $this->failure ??= $observerFailure;
        }
    }

    /**
     * Report termination after buffered data has been consumed.
     * @throws \Throwable
     */
    #[\Override]
    public function eof(): bool
    {
        $this->assertReadable();

        return $this->flow->body->eof();
    }

    /**
     * Return the immutable final head.
     * @throws \LogicException
     */
    #[\Override]
    public function headers(): Headers
    {
        return $this->headers ?? throw new LogicException('Response headers have not arrived.');
    }

    /**
     * Install the incremental data notification.
     * @param callable(RequestBodyInterface):void $callback
     * @throws \Throwable
     */
    #[\Override]
    public function onData(callable $callback): RequestBodyInterface
    {
        $this->flow->body->onData(function () use ($callback): void {
            $callback($this);
        });

        return $this;
    }

    /**
     * Install the terminal notification.
     * @param callable(RequestBodyInterface):void $callback
     * @throws \Throwable
     */
    #[\Override]
    public function onEnd(callable $callback): RequestBodyInterface
    {
        $this->flow->body->onEnd(function () use ($callback): void {
            $callback($this);
        });

        return $this;
    }

    /**
     * Settle the head independently from subsequent DATA.
     * @throws \Throwable
     */
    public function publishHeaders(int $status, Headers $headers): void
    {
        if ($this->closed || $this->status !== null) {
            return;
        }
        $this->status = $status;
        $this->headers = $headers;
        $this->head->resolve(null);
    }

    /**
     * Consume at most the requested bytes and return transport receive credit.
     * @throws \Throwable
     */
    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        $this->assertReadable();
        $bytes = $this->flow->body->read($maxBytes);
        if ($this->flow->body->eof()) {
            $this->releaseScope();
        }

        return $bytes;
    }

    /** Report the accepted application bytes. */
    #[\Override]
    public function receivedBytes(): int
    {
        return $this->flow->body->receivedBytes();
    }

    /** Preserve the transport-specific flow through the existing callback dispatchers. */
    public function responseObserver(): ClientResponseBodyObserver
    {
        return new ClientResponseBodyObserver(
            $this->flow->receive(...),
            function (Headers $trailers): void {
                $this->trailers = $trailers;
            },
            flow: $this->flow,
        );
    }

    /**
     * Retain the exact unfinished outbound owner, including synchronous cancellation races.
     * @throws \Throwable
     */
    public function retainHandle(OutboundHttpHandle $handle): void
    {
        if ($handle->settled()) {
            return;
        }
        if ($this->closed) {
            $handle->cancel();

            return;
        }
        $this->handle = $handle;
    }

    /**
     * Return the final response status.
     * @throws \LogicException
     */
    #[\Override]
    public function status(): int
    {
        return $this->status ?? throw new LogicException('Response status has not arrived.');
    }

    /** Return validated terminal trailers after EOF. */
    #[\Override]
    public function trailers(): ?Headers
    {
        return $this->failure === null ? $this->flow->body->trailers() : null;
    }

    /**
     * Return the negotiated response protocol.
     * @throws \LogicException
     */
    #[\Override]
    public function version(): ProtocolVersion
    {
        return $this->flow->version();
    }

    /** @throws \Throwable */
    private function assertReadable(): void
    {
        if (!$this->closed && $this->failure !== null && $this->bufferedBytes() === 0) {
            throw $this->failure;
        }
    }

    private function releaseScope(): void
    {
        if ($this->shutdown !== null) {
            $this->scope->unregisterShutdown($this->shutdown);
            $this->shutdown = null;
        }
    }
}
