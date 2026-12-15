<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Loop\LoopInterface;

/**
 * Manages worker readiness watchers, timers, and inherited readiness streams.
 */
final class ReadinessChannel
{
    private const int MAX_MESSAGE_BYTES = 6_144;

    /**
     * Close a worker readiness channel and cancel its watcher and timeout.
     * @throws \Throwable
     */
    public static function close(LoopInterface $loop, ChildRecord $record): void
    {
        $failure = ShutdownCoordinator::cleanup(
            null,
            static function () use ($loop, $record): void {
                self::cancelWatcher($loop, $record);
            },
            static function () use ($loop, $record): void {
                self::ready($loop, $record);
            },
        );
        $stream = $record->readyStream;
        $record->readyStream = null;
        $record->lifecycleBuffer = '';
        $record->discardingLifecycleFrame = false;
        if (is_resource($stream)) {
            fclose($stream);
        }
        if ($failure !== null) {
            ShutdownCoordinator::cleanup($failure, static function () use ($loop, $record): void {
                self::cancelWatcher($loop, $record);
            });

            throw $failure;
        }
    }

    /**
     * Close readiness streams inherited from existing child records.
     *
     * @param array<int, ChildRecord> $children
     */
    public static function closeInherited(array $children): void
    {
        foreach ($children as $record) {
            $stream = $record->readyStream;
            $record->readyStream = null;
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Decode bounded parent lifecycle stream chunks without retaining partial lines across generations.
     *
     * @param resource $stream
     * @param callable(string): void $onMessage
     */
    public static function readMessages(ChildRecord $record, mixed $stream, callable $onMessage): void
    {
        if ($record->readyStream !== $stream) {
            return;
        }
        $payload = fread($stream, 8_192);
        if (!is_string($payload) || $payload === '') {
            return;
        }

        if ($record->discardingLifecycleFrame) {
            $newline = strpos($payload, "\n");
            if ($newline === false) {
                return;
            }
            $payload = substr($payload, $newline + 1);
            $record->discardingLifecycleFrame = false;
        }

        $record->lifecycleBuffer .= $payload;
        while ($record->readyStream === $stream && ($newline = strpos($record->lifecycleBuffer, "\n")) !== false) {
            $message = substr($record->lifecycleBuffer, 0, $newline);
            $record->lifecycleBuffer = substr($record->lifecycleBuffer, $newline + 1);
            if ($newline <= self::MAX_MESSAGE_BYTES) {
                $onMessage($message);
            }
        }
        if (strlen($record->lifecycleBuffer) > self::MAX_MESSAGE_BYTES) {
            $record->lifecycleBuffer = '';
            $record->discardingLifecycleFrame = true;
        }
    }

    /**
     * Cancel the readiness timeout for a worker that has become ready.
     */
    public static function ready(LoopInterface $loop, ChildRecord $record): void
    {
        if ($record->readyTimerId > 0) {
            $loop->cancel($record->readyTimerId);
            $record->readyTimerId = 0;
        }
    }

    private static function cancelWatcher(LoopInterface $loop, ChildRecord $record): void
    {
        if ($record->readyWatcherId > 0) {
            $loop->cancel($record->readyWatcherId);
            $record->readyWatcherId = 0;
        }
    }
}
