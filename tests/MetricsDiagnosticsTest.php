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
