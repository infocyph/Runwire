<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Internal\MonotonicTime;
use RuntimeException;

/** @internal Separate absolute logical request budgets from per-exchange timeouts. */
final readonly class ClientExchangeDeadline
{
    private const float EXCHANGE_TIMEOUT_SECONDS = 10.0;

    /**
     * Begin the existing ten-second response cap at exchange/stream admission,
     * never at enqueue or DNS. The original absolute deadline still applies.
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \RuntimeException
     */
    public static function seconds(ClientRequest $request, string $protocol): float
    {
        $request->cancellation?->throwIfCancelled();
        $seconds = min(self::EXCHANGE_TIMEOUT_SECONDS, self::totalRemaining($request));
        if ($seconds <= 0.0) {
            throw new RuntimeException($protocol . ' request deadline has expired.');
        }

        return $seconds;
    }

    /** Return the shortest remaining logical deadline using one monotonic sample. */
    public static function totalRemaining(ClientRequest $request): float
    {
        $now = MonotonicTime::nowNanoseconds();

        return min(
            $request->deadline?->remainingSeconds($now) ?? INF,
            $request->cancellation?->deadline()->remainingSeconds($now) ?? INF,
        );
    }
}
