<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Metrics\DiagnosticsPolicy;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Throwable;

/**
 * Runs native datagram servers inside native event loops.
 */
final class NativeDatagramWorker
{
    /**
     * Attach a datagram worker to an existing loop without taking loop ownership.
     * @throws \Throwable
     */
    public static function attach(
        LoopInterface $loop,
        WorkerContext $context,
        BoundDatagramServer $bound,
        bool $ownsLoop = false,
    ): NativeWorkerHandle {
        $context->attachLoop($loop);
        $handler = $bound->definition->handlerFor($context);
        $drained = false;
        $stopWatcher = null;

        $stop = static function () use ($context, $bound, $loop, $ownsLoop, &$drained): void {
            if ($drained) {
                return;
            }

            $context->consumeStopWake();
            $drained = true;

            try {
                $bound->listener->close();
            } finally {
                if ($ownsLoop) {
                    $loop->stop();
                }
            }
        };

        $close = static function () use ($loop, &$stopWatcher, $bound, &$drained): void {
            $failures = [];
            ApplicationShutdown::collect(
                $failures,
                static function () use ($loop, &$stopWatcher): void {
                    NativeWorkerHandle::cancelWatcher($loop, $stopWatcher);
                },
                $bound->listener->close(...),
            );
            $drained = true;
            ApplicationShutdown::resolve(null, $failures);
        };

        try {
            $bound->listener->start($loop, $handler);
            $stopWatcher = $loop->onReadable(
                $context->stopStream(),
                static function () use ($stop): void {
                    $stop();
                },
            );
            $context->ready();
        } catch (Throwable $error) {
            $failures = [];
            ApplicationShutdown::collect($failures, $close);
            ApplicationShutdown::resolve($error, $failures);
        }

        return new NativeWorkerHandle(
            stop: static function () use ($context): void {
                $context->requestStop();
            },
            forceStop: static function () use ($context, $stop): void {
                $failures = [];
                ApplicationShutdown::collect($failures, $context->requestStop(...), $stop);
                ApplicationShutdown::resolve(null, $failures);
            },
            close: $close,
            drained: static function () use (&$drained): bool {
                return $drained;
            },
        );
    }

    /**
     * Runs the bound datagram listener until worker shutdown is requested.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    public static function run(
        WorkerContext $context,
        BoundDatagramServer $bound,
        DiagnosticsPolicy $diagnostics = new DiagnosticsPolicy(),
    ): void {
        $loop = new SelectLoop($diagnostics->callbackOverrunSeconds);
        $handle = self::attach($loop, $context, $bound, ownsLoop: true);

        $handle->drive($loop);
    }
}
