<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\Http\Headers;
use Throwable;

/** Opt-in body callback carrying a separate terminal trailer callback across H1 and H2. */
final readonly class ClientResponseBodyObserver
{
    /** @var Closure(string):void */
    private Closure $body;

    /** @var Closure(Headers):void */
    private Closure $trailerCallback;

    /**
     * @param callable(string):void $onBody
     * @param callable(Headers):void $onTrailers
     */
    public function __construct(callable $onBody, callable $onTrailers)
    {
        $this->body = $onBody(...);
        $this->trailerCallback = $onTrailers(...);
    }

    /** Consume one application body slice. */
    public function __invoke(string $bytes): void
    {
        ($this->body)($bytes);
    }

    /**
     * @internal Deliver validated trailers only on successful terminal response.
     * Consumer failure is isolated to the owning request and reported by completion.
     * @param callable(string):void $body
     */
    public static function complete(callable $body, ?Headers $trailers, ?Throwable $error): ?Throwable
    {
        if ($error !== null || $trailers === null || !$body instanceof self) {
            return $error;
        }

        try {
            $body->trailers($trailers);
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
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

    /** Publish a validated terminal trailer field section. */
    public function trailers(Headers $trailers): void
    {
        ($this->trailerCallback)($trailers);
    }
}
