<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop\Internal;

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
}
