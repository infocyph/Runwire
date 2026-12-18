<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\Http\Client\Internal\ClientReceiveFlow;
use Infocyph\Runwire\Http\Headers;
use Throwable;

/** Opt-in body callback carrying a separate terminal trailer callback across H1 and H2. */
final readonly class ClientResponseBodyObserver
{
    /** @var Closure(string):void */
    private Closure $body;

    /** @var Closure(?Throwable):void|null */
    private ?Closure $terminalCallback;

    /** @var Closure(Headers):void */
    private Closure $trailerCallback;

    /**
     * @param callable(string):void $onBody
     * @param callable(Headers):void $onTrailers
     * @param (callable(?Throwable):void)|null $onTerminal
     */
    public function __construct(callable $onBody, callable $onTrailers, ?callable $onTerminal = null, private ?ClientReceiveFlow $flow = null)
    {
        $this->body = $onBody(...);
        $this->trailerCallback = $onTrailers(...);
        $this->terminalCallback = $onTerminal === null ? null : $onTerminal(...);
    }

    /** Consume one application body slice. */
    public function __invoke(string $bytes): void
    {
        ($this->body)($bytes);
    }

    /**
     * @internal Finalize the body on every terminal result and deliver trailers only on success.
     * Consumer failure is isolated to the owning request and reported by completion.
     * @param callable(string):void $body
     */
    public static function complete(callable $body, ?Headers $trailers, ?Throwable $error): ?Throwable
    {
        if (!$body instanceof self) {
            return $error;
        }

        $body->flow?->retire();

        try {
            $body->terminalCallback?->__invoke($error);
            if ($error === null && $trailers !== null) {
                $body->trailers($trailers);
            }
        } catch (Throwable $failure) {
            return $error ?? $failure;
        }

        return $error;
    }

    /**
     * @internal Preserve opt-in metadata when storing an existing body callable.
     * @param callable(string):void $body
     * @return (Closure(string):void)|self
     */
    public static function preserve(callable $body): Closure|self
    {
        return $body instanceof self ? $body : $body(...);
    }

    /** @internal Receive-credit owner for an explicitly pull-driven response. */
    public function receiveFlow(): ?ClientReceiveFlow
    {
        return $this->flow;
    }

    /** Publish a validated terminal trailer field section. */
    public function trailers(Headers $trailers): void
    {
        ($this->trailerCallback)($trailers);
    }
}
