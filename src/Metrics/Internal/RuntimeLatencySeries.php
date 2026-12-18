<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Metrics\Internal;

use Infocyph\Runwire\Metrics\RuntimeLatencyDistributions;

/** @internal One bounded, saturating latency series, allocated only on opt-in. */
final class RuntimeLatencySeries
{
    private int $count = 0;

    /** @var array<int, int> */
    private array $counts;

    private int $sum = 0;

    /** Allocate the fixed bucket vector including overflow. */
    public function __construct()
    {
        $this->counts = array_fill(0, count(RuntimeLatencyDistributions::UPPER_BOUNDS_NS) + 1, 0);
    }

    /** Record a duration in its first matching inclusive bucket. */
    public function record(int $nanoseconds): void
    {
        $duration = max(0, $nanoseconds);
        $bucket = self::bucket($duration);
        $this->counts[$bucket] += min(1, PHP_INT_MAX - $this->counts[$bucket]);
        $this->count += min(1, PHP_INT_MAX - $this->count);
        $this->sum += min($duration, PHP_INT_MAX - $this->sum);
    }

    /** @return array{counts:list<int>,count:int,sum_ns:int} */
    public function snapshot(): array
    {
        return ['counts' => array_values($this->counts), 'count' => $this->count, 'sum_ns' => $this->sum];
    }

    private static function bucket(int $nanoseconds): int
    {
        foreach (RuntimeLatencyDistributions::UPPER_BOUNDS_NS as $index => $upperBound) {
            if ($nanoseconds <= $upperBound) {
                return $index;
            }
        }

        return count(RuntimeLatencyDistributions::UPPER_BOUNDS_NS);
    }
}
