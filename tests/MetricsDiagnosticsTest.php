<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Metrics\DefaultRequestIdPolicy;
use Infocyph\Runwire\Metrics\Enum\ApplicationErrorClass;
use Infocyph\Runwire\Metrics\Enum\ProtocolMetric;
use Infocyph\Runwire\Metrics\GcPolicy;
use Infocyph\Runwire\Metrics\RandomRequestIdGenerator;
use Infocyph\Runwire\Metrics\RequestIdGeneratorInterface;
use Infocyph\Runwire\Metrics\RuntimeMetrics;
use Infocyph\Runwire\Metrics\RuntimeMetricsSnapshot;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\RuntimeCapabilities;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Runwire\Supervisor\Enum\SupervisorEventType;
use Infocyph\Runwire\Supervisor\Internal\LifecycleEmitter;
use Infocyph\Runwire\Supervisor\Internal\RuntimeMetricsAggregator;
use Infocyph\Runwire\Supervisor\SupervisorEvent;

/**
 * @throws \InvalidArgumentException
 */
function batchERuntimeContext(?RuntimeMetrics $metrics = null): RuntimeContext
{
    return RuntimeContext::fromCapabilities(
        new RuntimeCapabilities(
            driver: RuntimeDriver::NATIVE,
            persistentProcess: true,
            persistentApplication: true,
            ownsListener: true,
            ownsEventLoop: true,
            ownsWorkerPool: true,
            supportsHttp1: true,
            supportsHttp2: true,
        ),
        mode: 'native',
        workerSlot: 0,
        generation: 1,
        pid: 1234,
        concurrent: false,
        metrics: $metrics,
    );
}

it('round-trips the versioned bounded metrics snapshot contract', function (): void {
    $metrics = new RuntimeMetrics();
    $metrics->connectionOpened(ProtocolVersion::HTTP_2);
    $metrics->observeQueuedBytes(1_024, 67_108_864);
    $metrics->setProtocol(ProtocolMetric::HPACK_TABLE_BYTES, 512);
    $metrics->recordError(ApplicationErrorClass::PROTOCOL_ERROR);
    $snapshot = $metrics->snapshot();
    $array = $snapshot->toArray();

    $decoded = RuntimeMetricsSnapshot::fromArray($array);
    $unknown = $array;
    $unknown['schema_version'] = 99;
    \PHPUnit\Framework\Assert::assertNotNull($decoded);

    expect($decoded->protocol[ProtocolMetric::HPACK_TABLE_BYTES->value])->toBe(512)
        ->and($decoded->queuedBytesCurrent)->toBe(1_024)
        ->and($decoded->queuedBytesPeak)->toBe(1_024)
        ->and($decoded->queuedBytesLimit)->toBe(67_108_864)
        ->and($decoded->errors[ApplicationErrorClass::PROTOCOL_ERROR->value])->toBe(1)
        ->and(array_keys($decoded->protocol))->toHaveCount(count(ProtocolMetric::cases()))
        ->and(array_keys($decoded->errors))->toHaveCount(count(ApplicationErrorClass::cases()))
        ->and(RuntimeMetricsSnapshot::fromArray($unknown))->toBeNull();
});

it('applies request-id policy without forcing a tracing header convention', function (): void {
    $runtime = batchERuntimeContext();
    $generator = new class implements RequestIdGeneratorInterface {
        #[\Override]
        public function generate(RuntimeContext $runtime): string
        {
            return 'generated-' . $runtime->pid;
        }
    };
    $policy = new DefaultRequestIdPolicy($generator);

    expect($policy->resolve($runtime, 'incoming-123'))->toBe('incoming-123')
        ->and($policy->resolve($runtime, "bad\nvalue"))->toBe('generated-1234');
});

it('accounts request failures and adaptive GC policy through the common lifecycle', function (): void {
    $metrics = new RuntimeMetrics();
    $runtime = batchERuntimeContext($metrics);
    $application = new RuntimeApplication(
        static function (): void {
            throw new RuntimeException('handler failed');
        },
        runtimeContext: $runtime,
        requestExecution: new RequestExecutionPolicy(
            gc: new GcPolicy(requestInterval: 2, growthBytes: 0, minimumIntervalSeconds: 0.001),
        ),
    );
    $request = new HttpRequest(
        'GET',
        '/metrics',
        ProtocolVersion::HTTP_2,
        new Headers(),
        new BufferedRequestBody(''),
    );
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function (): void {},
        1_024,
    );

    expect(fn() => $application->handle($request, $writer))->toThrow(RuntimeException::class);

    $snapshot = $application->snapshot();
    expect($snapshot->requestsTotal)->toBe(1)
        ->and($snapshot->requestsActive)->toBe(0)
        ->and($snapshot->requestsFailedTotal)->toBe(1)
        ->and($snapshot->protocol[ProtocolMetric::HTTP2_STREAMS_TOTAL->value])->toBe(1)
        ->and($snapshot->protocol[ProtocolMetric::HTTP2_STREAMS_ACTIVE->value])->toBe(0)
        ->and($snapshot->errors[ApplicationErrorClass::HANDLER_EXCEPTION->value])->toBe(1);
});

it('exposes bounded event-loop health without retaining callback history', function (): void {
    $loop = new SelectLoop(0.000001);
    $loop->defer(static function (): void {
        usleep(1_000);
    });
    $loop->delay(0.0, static function () use ($loop): void {
        $loop->stop();
    });
    $before = $loop->diagnostics();
    $loop->run();
    $after = $loop->diagnostics();

    expect($before->timersActive)->toBe(1)
        ->and($before->deferredBacklog)->toBe(1)
        ->and($after->callbackOverrunsTotal)->toBeGreaterThanOrEqual(1)
        ->and($after->maxTickNanoseconds)->toBeGreaterThan(0);
});

it('isolates and classifies lifecycle-listener failures for expanded events', function (): void {
    $emitter = new LifecycleEmitter();
    $delivered = 0;
    $emitter->listen(static function (): void {
        throw new RuntimeException('listener failed');
    });
    $emitter->listen(static function (SupervisorEvent $event) use (&$delivered): void {
        if ($event->type === SupervisorEventType::REQUEST_DEADLINE_EXCEEDED) {
            ++$delivered;
        }
    });

    $emitter->emit(new SupervisorEvent(
        SupervisorEventType::REQUEST_DEADLINE_EXCEEDED,
        hrtime(true) / 1_000_000_000,
    ));

    expect($delivered)->toBe(1)
        ->and($emitter->listenerFailures())->toBe(1)
        ->and($emitter->failureCounts()[SupervisorEventType::REQUEST_DEADLINE_EXCEEDED->value])->toBe(1);
});

it('generates unpredictable fixed-width request identifiers', function (): void {
    $generator = new RandomRequestIdGenerator();
    $runtime = batchERuntimeContext();
    $ids = [];

    for ($i = 0; $i < 64; ++$i) {
        $id = $generator->generate($runtime);
        expect(preg_match('/^[a-f0-9]{32}$/D', $id))->toBe(1);
        $ids[] = $id;
    }

    expect(array_unique($ids))->toHaveCount(64);
});

it('initializes separate metrics accumulators without sharing enum counter state', function (): void {
    $first = new RuntimeMetrics();
    $second = new RuntimeMetrics();
    $first->connectionOpened(ProtocolVersion::HTTP_2);
    $first->recordError(ApplicationErrorClass::PROTOCOL_ERROR);

    $initial = $second->snapshot();
    expect($initial->protocol[ProtocolMetric::HTTP2_CONNECTIONS_TOTAL->value])->toBe(0)
        ->and($initial->errors[ApplicationErrorClass::PROTOCOL_ERROR->value])->toBe(0)
        ->and(array_keys($initial->protocol))->toBe(array_map(
            static fn(ProtocolMetric $metric): string => $metric->value,
            ProtocolMetric::cases(),
        ))
        ->and(array_keys($initial->errors))->toBe(array_map(
            static fn(ApplicationErrorClass $error): string => $error->value,
            ApplicationErrorClass::cases(),
        ));
});

it('retains aggregate queued-byte pressure across worker snapshots', function (): void {
    $left = new RuntimeMetrics();
    $left->observeQueuedBytes(70, 128);
    $left->observeQueuedBytes(30, 128);
    $right = new RuntimeMetrics();
    $right->observeQueuedBytes(90, 256);
    $right->observeQueuedBytes(50, 256);

    $snapshot = RuntimeMetricsAggregator::aggregate([$left->snapshot(), $right->snapshot()]);
    expect($snapshot->queuedBytesCurrent)->toBe(80)
        ->and($snapshot->queuedBytesPeak)->toBe(160)
        ->and($snapshot->queuedBytesLimit)->toBe(384)
        ->and(RuntimeMetricsAggregator::aggregate([])->queuedBytesCurrent)->toBe(0);
});

it('normalizes nonfinite metric durations at the snapshot decoding boundary', function (): void {
    $decoded = RuntimeMetricsSnapshot::fromArray([
        'schema_version' => RuntimeMetricsSnapshot::SCHEMA_VERSION,
        'worker_age_seconds' => INF,
        'worker_busy_seconds' => NAN,
    ]);
    expect($decoded?->workerAgeSeconds)->toBe(0.0)
        ->and($decoded?->workerBusySeconds)->toBe(0.0);

    $finite = RuntimeMetricsSnapshot::fromArray([
        'schema_version' => RuntimeMetricsSnapshot::SCHEMA_VERSION,
        'worker_age_seconds' => 2.5,
        'worker_busy_seconds' => -1,
    ]);
    expect($finite?->workerAgeSeconds)->toBe(2.5)
        ->and($finite?->workerBusySeconds)->toBe(0.0);
});

it('saturates aggregated metric counters rather than overflowing integer storage', function (): void {
    $metric = ProtocolMetric::HTTP2_CONNECTIONS_TOTAL->value;
    $first = new RuntimeMetricsSnapshot(
        sampledAtMonotonicNanoseconds: 1,
        requestsTotal: PHP_INT_MAX,
        queuedBytesCurrent: PHP_INT_MAX,
        protocol: [$metric => PHP_INT_MAX],
    );
    $second = new RuntimeMetricsSnapshot(
        sampledAtMonotonicNanoseconds: 2,
        requestsTotal: 1,
        queuedBytesCurrent: 1,
        protocol: [$metric => 1],
    );
    $snapshot = RuntimeMetricsAggregator::aggregate([$first, $second]);
    expect($snapshot->requestsTotal)->toBe(PHP_INT_MAX)
        ->and($snapshot->queuedBytesCurrent)->toBe(PHP_INT_MAX)
        ->and($snapshot->protocol[$metric])->toBe(PHP_INT_MAX);
});

it('saturates network and pressure counters instead of overflowing typed metrics', function (): void {
    $metrics = new RuntimeMetrics();
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1, PHP_INT_MAX, PHP_INT_MAX, 0, PHP_INT_MAX);
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1, 1, 1, 0, 1);
    $metrics->recordBackpressure(PHP_INT_MAX);
    $snapshot = $metrics->snapshot();
    expect($snapshot->bytesReadTotal)->toBe(PHP_INT_MAX)
        ->and($snapshot->bytesWrittenTotal)->toBe(PHP_INT_MAX)
        ->and($snapshot->backpressureEventsTotal)->toBe(PHP_INT_MAX);
});

it('saturates aggregate error increments independently of the request failure count', function (): void {
    $metrics = new RuntimeMetrics();
    $metrics->recordError(ApplicationErrorClass::HANDLER_EXCEPTION, PHP_INT_MAX, true);
    $metrics->recordError(ApplicationErrorClass::HANDLER_EXCEPTION, 1, true);
    $metrics->recordError(ApplicationErrorClass::PROTOCOL_ERROR, 2);
    $snapshot = $metrics->snapshot();
    expect($snapshot->requestsFailedTotal)->toBe(PHP_INT_MAX)
        ->and($snapshot->errors[ApplicationErrorClass::HANDLER_EXCEPTION->value])->toBe(PHP_INT_MAX)
        ->and($snapshot->errors[ApplicationErrorClass::PROTOCOL_ERROR->value])->toBe(2);
});

it('collects fixed optional per-protocol duration buckets without altering the versioned metrics wire format', function (): void {
    $metrics = new RuntimeMetrics();
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1, lifetimeNanoseconds: 100_000);
    expect($metrics->latencyDistributions())->toBeNull();
    $metrics->enableLatencyDistributions();
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1);
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1, lifetimeNanoseconds: 100_000);
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1, lifetimeNanoseconds: 100_001);
    $metrics->connectionClosed(ProtocolVersion::HTTP_2, lifetimeNanoseconds: PHP_INT_MAX);
    $metrics->connectionClosed(ProtocolVersion::HTTP_2, lifetimeNanoseconds: PHP_INT_MAX);
    $metrics->enableLatencyDistributions();
    $context = \Infocyph\Runwire\RequestContext::create(batchERuntimeContext($metrics));
    $metrics->requestStarted(ProtocolVersion::HTTP_2);
    $metrics->requestCompleted($context, ProtocolVersion::HTTP_2, 0, ApplicationErrorClass::HANDLER_EXCEPTION);
    $sample = $metrics->latencyDistributions();
    \PHPUnit\Framework\Assert::assertNotNull($sample);
    $h1 = $sample['series']['http1_connection'];
    $h2 = $sample['series']['http2_connection'];
    expect($sample['upper_bounds_ns'])->toHaveCount(16)
        ->and($sample['series'])->toHaveCount(4)
        ->and($h1['counts'])->toHaveCount(17)
        ->and($h1['counts'][0])->toBe(1)
        ->and($h1['counts'][1])->toBe(1)
        ->and($h1['count'])->toBe(2)
        ->and($h1['sum_ns'])->toBe(200_001)
        ->and($h2['counts'][16])->toBe(2)
        ->and($h2['count'])->toBe(2)
        ->and($h2['sum_ns'])->toBe(PHP_INT_MAX)
        ->and($sample['series']['http2_request']['count'])->toBe(1)
        ->and($sample['series']['http1_request']['count'])->toBe(0);
    $metrics->connectionClosed(ProtocolVersion::HTTP_1_1, lifetimeNanoseconds: 100_000);
    expect($sample['series']['http1_connection']['count'])->toBe(2)
        ->and(array_key_exists('latency_distributions', $metrics->snapshot()->toArray()))->toBeFalse();
    $context->complete();
});

it('classifies every cancellation consistently through direct and lifecycle accounting', function (CancellationReason $reason, ApplicationErrorClass $error): void {
    $direct = new RuntimeMetrics();
    $context = \Infocyph\Runwire\RequestContext::create(batchERuntimeContext($direct));
    $direct->requestStarted(ProtocolVersion::HTTP_1_1);
    $context->cancel($reason);
    $direct->requestCompleted($context, ProtocolVersion::HTTP_1_1, 0);
    $context->complete();

    $metrics = new RuntimeMetrics();
    $application = new RuntimeApplication(
        static function (HttpRequest $request) use ($reason): void {
            $request->context->cancel($reason);
        },
        requestCleanup: static function (): void {
            throw new RuntimeException('cleanup failed after cancellation');
        },
        runtimeContext: batchERuntimeContext($metrics),
    );
    $request = new HttpRequest('GET', '/cancel', ProtocolVersion::HTTP_1_1, new Headers(), new BufferedRequestBody(''));
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function (): void {},
        1_024,
    );
    expect(fn() => $application->handle($request, $writer))->toThrow(\Infocyph\Runwire\Exception\RequestLifecycleException::class);
    foreach ([$direct->snapshot(), $application->snapshot()] as $snapshot) {
        expect($snapshot->requestsFailedTotal)->toBe(1)
            ->and($snapshot->requestsActive)->toBe(0)
            ->and($snapshot->errors[$error->value])->toBe(1)
            ->and(array_sum($snapshot->errors))->toBe(1);
    }
    expect($application->healthy())->toBeFalse()
        ->and($request->context->completed())->toBeTrue();
})->with([
    [CancellationReason::DEADLINE_EXCEEDED, ApplicationErrorClass::DEADLINE_EXCEEDED],
    [CancellationReason::HOST_CANCELLED, ApplicationErrorClass::TRANSPORT_ERROR],
    [CancellationReason::SCOPE_FAILED, ApplicationErrorClass::HANDLER_EXCEPTION],
    [CancellationReason::TRANSPORT_CANCELLED, ApplicationErrorClass::CLIENT_CANCELLED],
    [CancellationReason::WORKER_SHUTDOWN, ApplicationErrorClass::TRANSPORT_ERROR],
]);

it('bounds direct diagnostic serialization and aggregation to the fixed metric taxonomy', function (): void {
    $labels = [];
    for ($index = 0; $index < 4_096; ++$index) {
        $labels['secret-label-' . $index] = $index;
    }
    $sample = new RuntimeMetricsSnapshot(
        sampledAtMonotonicNanoseconds: 1,
        workerAgeSeconds: INF,
        workerBusySeconds: NAN,
        protocol: $labels + [ProtocolMetric::HTTP1_CONNECTIONS_TOTAL->value => 3],
        errors: $labels + [ApplicationErrorClass::PROTOCOL_ERROR->value => -1],
    );
    $wire = $sample->toArray();
    $encoded = json_encode($wire, JSON_THROW_ON_ERROR);
    expect(strlen($encoded))->toBeLessThan(4_096)
        ->and($encoded)->not->toContain('secret-label-')
        ->and($wire['protocol'])->toHaveCount(count(ProtocolMetric::cases()))
        ->and($wire['errors'])->toHaveCount(count(ApplicationErrorClass::cases()))
        ->and($wire['worker_age_seconds'])->toBe(0.0)
        ->and($wire['worker_busy_seconds'])->toBe(0.0);
    $decoded = RuntimeMetricsSnapshot::fromArray($wire);
    expect($decoded?->protocol[ProtocolMetric::HTTP1_CONNECTIONS_TOTAL->value])->toBe(3)
        ->and($decoded?->errors[ApplicationErrorClass::PROTOCOL_ERROR->value])->toBe(0);

    $aggregate = RuntimeMetricsAggregator::aggregate([
        $sample,
        new RuntimeMetricsSnapshot(2, workerAgeSeconds: 7.0, workerBusySeconds: 2.0),
    ]);
    expect($aggregate->workerAgeSeconds)->toBe(7.0)
        ->and($aggregate->workerBusySeconds)->toBe(2.0)
        ->and($aggregate->protocol)->toHaveCount(count(ProtocolMetric::cases()))
        ->and($aggregate->errors)->toHaveCount(count(ApplicationErrorClass::cases()));
});

it('keeps seeded protocol and network counters within integer storage on admission', function (): void {
    $metrics = new RuntimeMetrics();
    $metrics->observeNetwork(PHP_INT_MAX, PHP_INT_MAX, 0, 0, PHP_INT_MAX);
    foreach ([ProtocolMetric::HTTP2_CONNECTIONS_ACTIVE, ProtocolMetric::HTTP2_CONNECTIONS_TOTAL, ProtocolMetric::HTTP2_STREAMS_ACTIVE, ProtocolMetric::HTTP2_STREAMS_TOTAL] as $metric) {
        $metrics->setProtocol($metric, PHP_INT_MAX);
    }
    $metrics->connectionOpened(ProtocolVersion::HTTP_2);
    $metrics->recordRejectedConnection();
    $metrics->requestStarted(ProtocolVersion::HTTP_2);
    $snapshot = $metrics->snapshot();
    expect($snapshot->connectionsActive)->toBe(PHP_INT_MAX)
        ->and($snapshot->connectionsAcceptedTotal)->toBe(PHP_INT_MAX)
        ->and($snapshot->rejectedConnectionsTotal)->toBe(PHP_INT_MAX)
        ->and($snapshot->protocol[ProtocolMetric::HTTP2_STREAMS_TOTAL->value])->toBe(PHP_INT_MAX)
        ->and($snapshot->protocol[ProtocolMetric::HTTP2_CONNECTIONS_TOTAL->value])->toBe(PHP_INT_MAX);
});

it('classifies native protocol and transport events without counting them as additional failed requests', function (): void {
    $metrics = new RuntimeMetrics();
    $cases = [
        ApplicationErrorClass::fromHttp1Failure(408),
        ApplicationErrorClass::fromHttp1Failure(413),
        ApplicationErrorClass::fromHttp1Failure(400),
        ApplicationErrorClass::fromHttp2Failure(\Infocyph\Runwire\Http\Http2\Enum\ErrorCode::COMPRESSION_ERROR),
        \Infocyph\Runwire\Http\Http2\Internal\StreamError::timeout(1, 'opaque')->classification(),
        ApplicationErrorClass::fromCloseReason(\Infocyph\Runwire\Network\Enum\CloseReason::TLS_UNVERIFIED_EOF),
    ];
    foreach ($cases as $failure) {
        \PHPUnit\Framework\Assert::assertNotNull($failure);
        $metrics->recordError($failure);
    }
    $snapshot = $metrics->snapshot();
    expect($snapshot->requestsFailedTotal)->toBe(0)
        ->and($snapshot->errors[ApplicationErrorClass::DEADLINE_EXCEEDED->value])->toBe(2)
        ->and($snapshot->errors[ApplicationErrorClass::OVERLOAD_REJECTION->value])->toBe(1)
        ->and($snapshot->errors[ApplicationErrorClass::PROTOCOL_ERROR->value])->toBe(2)
        ->and($snapshot->errors[ApplicationErrorClass::TRANSPORT_ERROR->value])->toBe(1)
        ->and(ApplicationErrorClass::fromCloseReason(\Infocyph\Runwire\Network\Enum\CloseReason::LOCAL_GRACEFUL))->toBeNull()
        ->and(ApplicationErrorClass::fromCloseReason(\Infocyph\Runwire\Network\Enum\CloseReason::IDLE_TIMEOUT))->toBeNull();
});
