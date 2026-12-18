<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Metrics\DiagnosticsPolicy;
use Infocyph\Runwire\Metrics\RuntimeMetrics;
use Infocyph\Runwire\Runtime\Internal\WorkerDiagnosticsSampler;
use Infocyph\Runwire\Supervisor\WorkerContext;
use PHPUnit\Framework\Assert;

it('retains local queue diagnostics without a supervisor receiver', function (): void {
    $context = new WorkerContext('portable', 0, 1, posix_getpid(), posix_getppid());
    $metrics = new RuntimeMetrics();
    $sampler = new WorkerDiagnosticsSampler($context, $metrics, new DiagnosticsPolicy(), new SelectLoop());
    try {
        expect($context->hasMetricsReceiver())->toBeFalse()
            ->and($context->bufferBudget->reserve(100))->toBeTrue();
        $sampler->sample(true);
        expect($metrics->snapshot()->queuedBytesCurrent)->toBe(100);
        $context->bufferBudget->release(100);
        $sampler->sample(true);
        expect($metrics->snapshot()->queuedBytesCurrent)->toBe(0);
    } finally {
        $context->close();
    }
});

it('limits supervisor report cadence while retaining forced terminal reports', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    [$parent, $child] = $pair;
    $context = new WorkerContext('supervised', 0, 1, posix_getpid(), posix_getppid(), $child);
    stream_set_blocking($parent, false);
    $metrics = new RuntimeMetrics();
    $sampler = new WorkerDiagnosticsSampler($context, $metrics, new DiagnosticsPolicy(workerReportIntervalSeconds: 60.0));
    try {
        expect($context->hasMetricsReceiver())->toBeTrue();
        $sampler->sample(true);
        $sampler->sample();
        $sampler->sample();
        $sampler->sample(true);
        $wire = stream_get_contents($parent);
        Assert::assertIsString($wire);
        expect(substr_count($wire, "M:"))->toBe(2)
            ->and(substr_count($wire, "\n"))->toBe(2);
    } finally {
        $context->close();
        fclose($parent);
    }
    expect($context->hasMetricsReceiver())->toBeFalse();
});

it('sends only the fixed bounded metric schema to a real supervisor channel', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    [$parent, $child] = $pair;
    $context = new WorkerContext('supervised', 0, 1, posix_getpid(), posix_getppid(), $child);
    stream_set_blocking($parent, false);
    try {
        $context->reportMetrics(new \Infocyph\Runwire\Metrics\RuntimeMetricsSnapshot(
            sampledAtMonotonicNanoseconds: 1,
            workerAgeSeconds: INF,
            errors: ['secret-diagnostic-label' => 3],
        ));
        $wire = stream_get_contents($parent);
        Assert::assertIsString($wire);
        expect($wire)->toStartWith('M:')
            ->and($wire)->not->toContain('secret-diagnostic-label')
            ->and(strlen($wire))->toBeLessThan(4_096);
    } finally {
        $context->close();
        fclose($parent);
    }
});
