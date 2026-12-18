<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Metrics\RuntimeMetrics;
use Infocyph\Runwire\Metrics\RuntimeMetricsSnapshot;
use Infocyph\Runwire\Metrics\RuntimeTelemetryView;

it('maps runtime measurements without mislabeling admissions or inventing HTTP semantic attributes', function (): void {
    $sample = new RuntimeMetricsSnapshot(
        sampledAtMonotonicNanoseconds: 123,
        requestsTotal: 9,
        requestsActive: 2,
        requestsFailedTotal: 1,
        bytesReadTotal: 512,
        eventLoopLagNanoseconds: 250_000_000,
        protocol: ['untrusted-label' => 10],
        errors: ['private-value' => 1],
    );
    $view = RuntimeTelemetryView::scalars($sample);
    expect($view)->toHaveCount(19)
        ->and($view['runwire.http.requests.admitted'])->toBe(['kind' => 'counter', 'unit' => '{request}', 'value' => 9])
        ->and($view['runwire.http.requests.active']['kind'])->toBe('gauge')
        ->and($view['runwire.network.io.read'])->toBe(['kind' => 'counter', 'unit' => 'By', 'value' => 512])
        ->and($view['runwire.loop.lag.duration'])->toBe(['kind' => 'gauge', 'unit' => 's', 'value' => 0.25])
        ->and(json_encode($view, JSON_THROW_ON_ERROR))->not->toContain('private-value', 'untrusted-label', 'http.server.request.duration');
});

it('exports bounded explicit duration buckets and omits saturated sums without creating disabled instrumentation', function (): void {
    $metrics = new RuntimeMetrics();
    expect(RuntimeTelemetryView::histograms($metrics))->toBeNull();
    $metrics->enableLatencyDistributions();
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1, lifetimeNanoseconds: 100_000);
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1, lifetimeNanoseconds: 100_001);
    $metrics->connectionClosed(ProtocolVersion::HTTP_2, lifetimeNanoseconds: PHP_INT_MAX);
    $view = RuntimeTelemetryView::histograms($metrics);
    \PHPUnit\Framework\Assert::assertNotNull($view);
    \PHPUnit\Framework\Assert::assertCount(3, $view);
    $sample = $view[2];
    expect($sample['name'])->toBe('runwire.http.connection.duration')
        ->and($sample['attributes'])->toBe(['network.protocol.version' => '1.1'])
        ->and($sample['unit'])->toBe('s')
        ->and($sample['explicit_bounds'])->toHaveCount(16)
        ->and($sample['explicit_bounds'][0])->toBe(0.0001)
        ->and($sample['bucket_counts'])->toHaveCount(17)
        ->and(array_sum($sample['bucket_counts']))->toBe(2)
        ->and($sample['bucket_counts'][0])->toBe(1)
        ->and($sample['bucket_counts'][1])->toBe(1)
        ->and($sample['count'])->toBe(2)
        ->and($sample['sum'])->toBe(200_001 / 1_000_000_000);
});
