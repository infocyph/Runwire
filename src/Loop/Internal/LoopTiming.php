<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop\Internal;

use Infocyph\Runwire\Internal\MonotonicTime;
use InvalidArgumentException;

/** @internal Shared bounded reactor timing arithmetic. */
final class LoopTiming
{
    /** Return observed positive lateness without overflowing native millisecond conversion. */
    public static function millisecondLag(int $elapsedNanoseconds, int $milliseconds): int
    {
        if ($milliseconds > intdiv($elapsedNanoseconds, 1_000_000)) {
            return 0;
        }

        return max(0, $elapsedNanoseconds - $milliseconds * 1_000_000);
    }

    /** Count callback overruns without wrapping the integer counter. */
    public static function overruns(int $count, int $elapsed, int $threshold): int
    {
        return $elapsed >= $threshold && $count < PHP_INT_MAX ? $count + 1 : $count;
    }

    /**
     * Validate the common native callback overrun threshold.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public static function overrunThreshold(float $seconds): int
    {
        if (!is_finite($seconds) || $seconds <= 0.0 || $seconds > 60.0) {
            throw new InvalidArgumentException('Callback overrun threshold must be finite and between 0 and 60 seconds.');
        }

        return MonotonicTime::secondsToNanoseconds($seconds);
    }

    /**
     * Round a positive nanosecond remainder up to native select precision.
     * @return array{0:int,1:int}
     */
    public static function selectTimeout(int $remaining): array
    {
        $seconds = intdiv($remaining, 1_000_000_000);
        $microseconds = intdiv(($remaining % 1_000_000_000) + 999, 1_000);

        return [$seconds + intdiv($microseconds, 1_000_000), $microseconds % 1_000_000];
    }
}
