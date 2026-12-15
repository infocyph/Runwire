<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Metrics;

use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Metrics\Internal\RuntimeLatencySeries;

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

    /** @var array<string,RuntimeLatencySeries> */
    private readonly array $series;

    /** Allocate four fixed series only when explicitly enabled. */
    public function __construct()
    {
        $this->series = [
            'http1_request' => new RuntimeLatencySeries(),
            'http2_request' => new RuntimeLatencySeries(),
            'http1_connection' => new RuntimeLatencySeries(),
            'http2_connection' => new RuntimeLatencySeries(),
        ];
    }

    /** Record a connection duration only when an actual close sample exists. */
    public function recordConnection(ProtocolVersion $version, int $nanoseconds): void
    {
        if ($nanoseconds > 0) {
            $this->series[$version === ProtocolVersion::HTTP_1_1 ? 'http1_connection' : 'http2_connection']->record($nanoseconds);
        }
    }

    /** Record a completed request, including error and cancellation outcomes. */
    public function recordRequest(ProtocolVersion $version, int $nanoseconds): void
    {
        $this->series[$version === ProtocolVersion::HTTP_1_1 ? 'http1_request' : 'http2_request']->record($nanoseconds);
    }

    /**
     * Export noncumulative inclusive buckets and a final overflow bucket.
     * @return array{upper_bounds_ns:list<int>,series:array<string,array{counts:list<int>,count:int,sum_ns:int}>}
     */
    public function snapshot(): array
    {
        return [
            'upper_bounds_ns' => self::UPPER_BOUNDS_NS,
            'series' => array_map(static fn(RuntimeLatencySeries $series): array => $series->snapshot(), $this->series),
        ];
    }
}
