<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;
use Infocyph\Runwire\Coroutine\Internal\CancellationWait;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Client\OutboundHttpHandle;
use Infocyph\Runwire\Http\Headers;
use Throwable;

/** @internal FIFO request ownership before stream admission. */
final class Http2PoolWaiter
{
    public ?int $timer = null;

    public ?CancellationWait $wait = null;

    /**
     * @param Closure(int,Headers):void $headers
     * @param (Closure(string):void)|ClientResponseBodyObserver $body
     * @param Closure(?Throwable):void $completion
     */
    public function __construct(
        public readonly ClientRequest $request,
        public readonly OutboundHttpHandle $handle,
        public readonly Closure $headers,
        public readonly Closure|ClientResponseBodyObserver $body,
        public readonly Closure $completion,
        public readonly ?int $started = null,
    ) {}
}
