<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Metrics;

use Infocyph\Runwire\Http\Enum\ProtocolVersion;

/**
 * Fixed-size worker-local duration distributions. No request identifiers or
 * user-controlled dimensions; the final bucket is strictly above the last bound.
 */
final class RuntimeLatencyDistributions
{
    /** @var list<int> */
    public const array UPPER_BOUNDS_NS = [
        100_000, 500_000, 1_000_000, 5_000_000, 10_000_000, 25_000_000,
        50_000_000, 100_000_000, 250_000_000, 500_000_000, 1_000_000_000,
        2_500_000_000, 5_000_000_000, 10_000_000_000, 30_000_000_000, 60_000_000_000,
    ];

    /** @var array<string,array{counts:list<int>,count:int,sum_ns:int}> */
    private array $series;

    /** Allocate four fixed series only when explicitly enabled. */
    public function __construct()
    {
        $empty = ['counts' => array_fill(0, count(self::UPPER_BOUNDS_NS) + 1, 0), 'count' => 0, 'sum_ns' => 0];
        $this->series = [
            'http1_request' => $empty,
            'http2_request' => $empty,
            'http1_connection' => $empty,
            'http2_connection' => $empty,
        ];
    }

    /** Record a connection duration only when an actual close sample exists. */
    public function recordConnection(ProtocolVersion $version, int $nanoseconds): void
    {
        if ($nanoseconds > 0) {
            $this->record($version === ProtocolVersion::HTTP_1_1 ? 'http1_connection' : 'http2_connection', $nanoseconds);
        }
    }

    /** Record a completed request, including error and cancellation outcomes. */
    public function recordRequest(ProtocolVersion $version, int $nanoseconds): void
    {
        $this->record($version === ProtocolVersion::HTTP_1_1 ? 'http1_request' : 'http2_request', $nanoseconds);
    }

    /**
     * Export noncumulative inclusive buckets and a final overflow bucket.
     * @return array{upper_bounds_ns:list<int>,series:array<string,array{counts:list<int>,count:int,sum_ns:int}>}
     */
    public function snapshot(): array
    {
        return ['upper_bounds_ns' => self::UPPER_BOUNDS_NS, 'series' => $this->series];
    }

    private static function bucket(int $nanoseconds): int
    {
        foreach (self::UPPER_BOUNDS_NS as $index => $upperBound) {
            if ($nanoseconds <= $upperBound) {
                return $index;
            }
        }

        return count(self::UPPER_BOUNDS_NS);
    }

    /** @param 'http1_request'|'http2_request'|'http1_connection'|'http2_connection' $key */
    private function record(string $key, int $nanoseconds): void
    {
        $nanoseconds = max(0, $nanoseconds);
        $bucket = self::bucket($nanoseconds);
        $this->series[$key]['counts'][$bucket] += min(1, PHP_INT_MAX - $this->series[$key]['counts'][$bucket]);
        $this->series[$key]['count'] += min(1, PHP_INT_MAX - $this->series[$key]['count']);
        $this->series[$key]['sum_ns'] += min($nanoseconds, PHP_INT_MAX - $this->series[$key]['sum_ns']);
    }
}
