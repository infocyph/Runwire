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

    /** Append a bounded read chunk, discarding an oversized frame until its delimiter. */
    public static function append(string &$buffer, bool &$discarding, string $payload): void
    {
        if ($discarding) {
            $newline = strpos($payload, "\n");
            if ($newline === false) {
                return;
            }
            $payload = substr($payload, $newline + 1);
            $discarding = false;
        }

        $buffer .= $payload;
    }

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

    /** Take one valid frame, or retain only a bounded unfinished frame. */
    public static function next(string &$buffer, bool &$discarding): ?string
    {
        while (($newline = strpos($buffer, "\n")) !== false) {
            $message = substr($buffer, 0, $newline);
            $buffer = substr($buffer, $newline + 1);
            if ($newline <= self::MAX_MESSAGE_BYTES) {
                return $message;
            }
        }
        if (strlen($buffer) > self::MAX_MESSAGE_BYTES) {
            $buffer = '';
            $discarding = true;
        }

        return null;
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

        self::append($record->lifecycleBuffer, $record->discardingLifecycleFrame, $payload);
        while ($record->readyStream === $stream && ($message = self::next($record->lifecycleBuffer, $record->discardingLifecycleFrame)) !== null) {
            $onMessage($message);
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
