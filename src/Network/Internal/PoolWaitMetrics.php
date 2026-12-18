<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\Internal\MonotonicTime;

/** Fixed-cardinality monotonic queue wait accounting for H1 and H2 owners. @internal */
final class PoolWaitMetrics
{
    private int $count = 0;

    private int $max = 0;

    private int $total = 0;

    /** Record one queue terminal transition (grant, rejection or cancellation). */
    public function observe(?int $started): void
    {
        if ($started === null) {
            return;
        }
        $duration = max(0, MonotonicTime::nowNanoseconds() - $started);
        $this->count += min(1, PHP_INT_MAX - $this->count);
        $this->total += min($duration, PHP_INT_MAX - $this->total);
        $this->max = max($this->max, $duration);
    }

    /** @return array{wait_samples:int,wait_total_ns:int,wait_max_ns:int} */
    public function snapshot(): array
    {
        return ['wait_samples' => $this->count, 'wait_total_ns' => $this->total, 'wait_max_ns' => $this->max];
    }

    /** Capture the current monotonic queue admission time. */
    public function start(): int
    {
        return MonotonicTime::nowNanoseconds();
    }
}
