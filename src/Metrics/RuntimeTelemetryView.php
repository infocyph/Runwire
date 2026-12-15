<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Metrics;

/**
 * On-demand vendor-neutral mapping for external metric producers. No SDK,
 * exporter, extra request-path instrumentation or wall-clock inference.
 */
final readonly class RuntimeTelemetryView
{
    /**
     * Project the optional fixed worker-local histograms into seconds and
     * explicit noncumulative bucket counts. Saturated series are omitted.
     * @return list<array{name:string,unit:string,attributes:array<string,string>,count:int,sum:float,explicit_bounds:list<float>,bucket_counts:list<int>}>|null
     */
    public static function histograms(RuntimeMetrics $metrics): ?array
    {
        $snapshot = $metrics->latencyDistributions();
        if ($snapshot === null) {
            return null;
        }
        $bounds = array_map(self::seconds(...), $snapshot['upper_bounds_ns']);
        $result = [];
        foreach ($snapshot['series'] as $key => $series) {
            if ($series['count'] === PHP_INT_MAX || $series['sum_ns'] === PHP_INT_MAX) {
                continue;
            }
            $result[] = [
                'name' => str_ends_with($key, '_request') ? 'runwire.http.request.duration' : 'runwire.http.connection.duration',
                'unit' => 's',
                'attributes' => ['network.protocol.version' => str_starts_with($key, 'http1_') ? '1.1' : '2'],
                'count' => $series['count'],
                'sum' => self::seconds($series['sum_ns']),
                'explicit_bounds' => $bounds,
                'bucket_counts' => $series['counts'],
            ];
        }

        return $result;
    }

    /**
     * Export selected operational measurements with explicit units and
     * counter/gauge semantics. Values describe this snapshot, not deltas.
     * @return array<string,array{kind:string,unit:string,value:int|float}>
     */
    public static function scalars(RuntimeMetricsSnapshot $sample): array
    {
        return [
            'runwire.http.requests.admitted' => self::point('counter', '{request}', $sample->requestsTotal),
            'runwire.http.requests.active' => self::point('gauge', '{request}', $sample->requestsActive),
            'runwire.http.requests.failed' => self::point('counter', '{request}', $sample->requestsFailedTotal),
            'runwire.http.requests.rejected' => self::point('counter', '{request}', $sample->rejectedRequestsTotal),
            'runwire.network.connections.active' => self::point('gauge', '{connection}', $sample->connectionsActive),
            'runwire.network.connections.accepted' => self::point('counter', '{connection}', $sample->connectionsAcceptedTotal),
            'runwire.network.connections.rejected' => self::point('counter', '{connection}', $sample->rejectedConnectionsTotal),
            'runwire.network.io.read' => self::point('counter', 'By', $sample->bytesReadTotal),
            'runwire.network.io.written' => self::point('counter', 'By', $sample->bytesWrittenTotal),
            'runwire.network.buffer.current' => self::point('gauge', 'By', $sample->queuedBytesCurrent),
            'runwire.network.buffer.limit' => self::point('gauge', 'By', $sample->queuedBytesLimit),
            'runwire.php.memory.current' => self::point('gauge', 'By', $sample->memoryCurrentBytes),
            'runwire.php.memory.peak' => self::point('gauge', 'By', $sample->memoryPeakBytes),
            'runwire.loop.timers.active' => self::point('gauge', '{timer}', $sample->timersActive),
            'runwire.loop.deferred.pending' => self::point('gauge', '{callback}', $sample->deferredBacklog),
            'runwire.loop.tick.duration' => self::point('gauge', 's', self::seconds($sample->eventLoopTickNanoseconds)),
            'runwire.loop.lag.duration' => self::point('gauge', 's', self::seconds($sample->eventLoopLagNanoseconds)),
            'runwire.loop.callback.overruns' => self::point('counter', '{callback}', $sample->callbackOverrunsTotal),
            'runwire.network.backpressure.events' => self::point('counter', '{event}', $sample->backpressureEventsTotal),
        ];
    }

    /** @return array{kind:string,unit:string,value:int|float} */
    private static function point(string $kind, string $unit, int|float $value): array
    {
        return ['kind' => $kind, 'unit' => $unit, 'value' => $value];
    }

    private static function seconds(int $nanoseconds): float
    {
        return $nanoseconds / 1_000_000_000;
    }
}
