<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Headers;
use Throwable;

/** @internal Isolate application response callbacks without interrupting HPACK or frame validation. */
final class Http2ResponseConsumer
{
    /** @var (Closure(string):void)|ClientResponseBodyObserver */
    private readonly Closure|ClientResponseBodyObserver $body;

    /** @var Closure(int,Headers):void */
    private readonly Closure $head;

    private ?Throwable $failure = null;

    /**
     * @param callable(int,Headers):void $head
     * @param callable(string):void $body
     */
    public function __construct(callable $head, callable $body)
    {
        $this->head = $head(...);
        $this->body = ClientResponseBodyObserver::preserve($body);
    }

    /** Deliver validated application bytes without throwing into the shared protocol decoder. */
    public function body(string $bytes): void
    {
        try {
            ($this->body)($bytes);
        } catch (Throwable $error) {
            $this->failure = $error;
        }
    }

    /** Report the original application failure after the current frame has been validated. */
    public function failure(): ?Throwable
    {
        return $this->failure;
    }

    /** Deliver final response metadata without interrupting shared HPACK state. */
    public function headers(int $status, Headers $headers): void
    {
        try {
            ($this->head)($status, $headers);
        } catch (Throwable $error) {
            $this->failure = $error;
        }
    }

    /** Return the optional per-stream pull receive owner. */
    public function receiveFlow(): ?ClientReceiveFlow
    {
        return $this->body instanceof ClientResponseBodyObserver ? $this->body->receiveFlow() : null;
    }

    /** Deliver validated trailers only for a successful response. */
    public function terminal(?Headers $trailers, ?Throwable $error): ?Throwable
    {
        return ClientResponseBodyObserver::complete($this->body, $trailers, $error ?? $this->failure);
    }
}
