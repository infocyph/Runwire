<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Metrics\Enum\ApplicationErrorClass;
use Infocyph\Runwire\Metrics\Enum\ProtocolMetric;
use Infocyph\Runwire\Metrics\RuntimeMetricsSnapshot;

/**
 * Aggregates per-worker runtime metric snapshots into a supervisor-wide snapshot.
 */
final class RuntimeMetricsAggregator
{
    /** @param list<RuntimeMetricsSnapshot> $snapshots */
    public static function aggregate(array $snapshots): RuntimeMetricsSnapshot
    {
        $protocol = self::zeroedProtocol();
        $errors = self::zeroedErrors();
        $totals = self::zeroedTotals();
        $sampledAt = 0;
        $eventLoopTickNanoseconds = 0;
        $eventLoopLagNanoseconds = 0;
        $requestLifetimeHighWaterNanoseconds = 0;
        $connectionLifetimeHighWaterNanoseconds = 0;
        $requestMemoryDeltaHighWaterBytes = 0;
        $workerAgeSeconds = 0.0;
        $workerBusySeconds = 0.0;

        foreach ($snapshots as $snapshot) {
            $sampledAt = max($sampledAt, $snapshot->sampledAtMonotonicNanoseconds);
            self::addTotals($totals, $snapshot);
            self::addMap($protocol, $snapshot->protocol);
            self::addMap($errors, $snapshot->errors);
            $eventLoopTickNanoseconds = max($eventLoopTickNanoseconds, $snapshot->eventLoopTickNanoseconds);
            $eventLoopLagNanoseconds = max($eventLoopLagNanoseconds, $snapshot->eventLoopLagNanoseconds);
            $requestLifetimeHighWaterNanoseconds = max(
                $requestLifetimeHighWaterNanoseconds,
                $snapshot->requestLifetimeHighWaterNanoseconds,
            );
            $connectionLifetimeHighWaterNanoseconds = max(
                $connectionLifetimeHighWaterNanoseconds,
                $snapshot->connectionLifetimeHighWaterNanoseconds,
            );
            $requestMemoryDeltaHighWaterBytes = max(
                $requestMemoryDeltaHighWaterBytes,
                $snapshot->requestMemoryDeltaHighWaterBytes,
            );
            $workerAgeSeconds = self::maxFinite($workerAgeSeconds, $snapshot->workerAgeSeconds);
            $workerBusySeconds = self::maxFinite($workerBusySeconds, $snapshot->workerBusySeconds);
        }

        return new RuntimeMetricsSnapshot(
            sampledAtMonotonicNanoseconds: $sampledAt,
            requestsTotal: $totals['requests_total'],
            requestsActive: $totals['requests_active'],
            requestsFailedTotal: $totals['requests_failed'],
            connectionsActive: $totals['connections_active'],
            connectionsAcceptedTotal: $totals['connections_accepted'],
            connectionsPeak: $totals['connections_peak'],
            streamsPeak: $totals['streams_peak'],
            bytesReadTotal: $totals['bytes_read'],
            bytesWrittenTotal: $totals['bytes_written'],
            memoryCurrentBytes: $totals['memory_current'],
            memoryPeakBytes: $totals['memory_peak'],
            timersActive: $totals['timers_active'],
            deferredBacklog: $totals['deferred_backlog'],
            eventLoopTickNanoseconds: $eventLoopTickNanoseconds,
            eventLoopLagNanoseconds: $eventLoopLagNanoseconds,
            callbackOverrunsTotal: $totals['callback_overruns'],
            backpressureEventsTotal: $totals['backpressure_events'],
            queuedBytesCurrent: $totals['queued_bytes_current'],
            queuedBytesPeak: $totals['queued_bytes_peak'],
            queuedBytesLimit: $totals['queued_bytes_limit'],
            rejectedConnectionsTotal: $totals['rejected_connections'],
            rejectedRequestsTotal: $totals['rejected_requests'],
            requestLifetimeHighWaterNanoseconds: $requestLifetimeHighWaterNanoseconds,
            connectionLifetimeHighWaterNanoseconds: $connectionLifetimeHighWaterNanoseconds,
            requestMemoryDeltaHighWaterBytes: $requestMemoryDeltaHighWaterBytes,
            workerAgeSeconds: $workerAgeSeconds,
            workerBusySeconds: $workerBusySeconds,
            protocol: $protocol,
            errors: $errors,
        );
    }

    /**
     * @param array<string, int> $target
     * @param array<string, int> $source
     */
    private static function addMap(array &$target, array $source): void
    {
        foreach ($target as $key => $value) {
            $target[$key] = self::saturatingAdd($value, $source[$key] ?? 0);
        }
    }

    /** @param array<string, int> $totals */
    private static function addTotals(array &$totals, RuntimeMetricsSnapshot $snapshot): void
    {
        $totals['requests_total'] = self::saturatingAdd($totals['requests_total'], $snapshot->requestsTotal);
        $totals['requests_active'] = self::saturatingAdd($totals['requests_active'], $snapshot->requestsActive);
        $totals['requests_failed'] = self::saturatingAdd($totals['requests_failed'], $snapshot->requestsFailedTotal);
        $totals['connections_active'] = self::saturatingAdd($totals['connections_active'], $snapshot->connectionsActive);
        $totals['connections_accepted'] = self::saturatingAdd($totals['connections_accepted'], $snapshot->connectionsAcceptedTotal);
        $totals['connections_peak'] = self::saturatingAdd($totals['connections_peak'], $snapshot->connectionsPeak);
        $totals['streams_peak'] = self::saturatingAdd($totals['streams_peak'], $snapshot->streamsPeak);
        $totals['bytes_read'] = self::saturatingAdd($totals['bytes_read'], $snapshot->bytesReadTotal);
        $totals['bytes_written'] = self::saturatingAdd($totals['bytes_written'], $snapshot->bytesWrittenTotal);
        $totals['memory_current'] = self::saturatingAdd($totals['memory_current'], $snapshot->memoryCurrentBytes);
        $totals['memory_peak'] = self::saturatingAdd($totals['memory_peak'], $snapshot->memoryPeakBytes);
        $totals['timers_active'] = self::saturatingAdd($totals['timers_active'], $snapshot->timersActive);
        $totals['deferred_backlog'] = self::saturatingAdd($totals['deferred_backlog'], $snapshot->deferredBacklog);
        $totals['callback_overruns'] = self::saturatingAdd($totals['callback_overruns'], $snapshot->callbackOverrunsTotal);
        $totals['backpressure_events'] = self::saturatingAdd($totals['backpressure_events'], $snapshot->backpressureEventsTotal);
        $totals['queued_bytes_current'] = self::saturatingAdd($totals['queued_bytes_current'], $snapshot->queuedBytesCurrent);
        $totals['queued_bytes_peak'] = self::saturatingAdd($totals['queued_bytes_peak'], $snapshot->queuedBytesPeak);
        $totals['queued_bytes_limit'] = self::saturatingAdd($totals['queued_bytes_limit'], $snapshot->queuedBytesLimit);
        $totals['rejected_connections'] = self::saturatingAdd($totals['rejected_connections'], $snapshot->rejectedConnectionsTotal);
        $totals['rejected_requests'] = self::saturatingAdd($totals['rejected_requests'], $snapshot->rejectedRequestsTotal);
    }

    private static function maxFinite(float $left, float $right): float
    {
        return is_finite($right) ? max($left, $right) : $left;
    }

    private static function saturatingAdd(int $left, int $right): int
    {
        $left = max(0, $left);
        $right = max(0, $right);

        return $right > PHP_INT_MAX - $left ? PHP_INT_MAX : $left + $right;
    }

    /** @return array<string, int> */
    private static function zeroedErrors(): array
    {
        return array_fill_keys(
            array_map(static fn(ApplicationErrorClass $item): string => $item->value, ApplicationErrorClass::cases()),
            0,
        );
    }

    /** @return array<string, int> */
    private static function zeroedProtocol(): array
    {
        return array_fill_keys(
            array_map(static fn(ProtocolMetric $item): string => $item->value, ProtocolMetric::cases()),
            0,
        );
    }

    /** @return array<string, int> */
    private static function zeroedTotals(): array
    {
        return [
            'requests_total' => 0,
            'requests_active' => 0,
            'requests_failed' => 0,
            'connections_active' => 0,
            'connections_accepted' => 0,
            'connections_peak' => 0,
            'streams_peak' => 0,
            'bytes_read' => 0,
            'bytes_written' => 0,
            'memory_current' => 0,
            'memory_peak' => 0,
            'timers_active' => 0,
            'deferred_backlog' => 0,
            'callback_overruns' => 0,
            'backpressure_events' => 0,
            'queued_bytes_current' => 0,
            'queued_bytes_peak' => 0,
            'queued_bytes_limit' => 0,
            'rejected_connections' => 0,
            'rejected_requests' => 0,
        ];
    }
}
