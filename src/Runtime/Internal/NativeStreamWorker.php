<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Metrics\DiagnosticsPolicy;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\UnixListener;
use Infocyph\Runwire\Protocol\FramedConnection;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Throwable;

/**
 * Runs framed TCP or Unix-domain stream sessions inside native event loops.
 */
final class NativeStreamWorker
{
    /**
     * Attach a stream worker to an existing loop without taking loop ownership.
     * @throws \Throwable
     */
    public static function attach(
        LoopInterface $loop,
        WorkerContext $context,
        BoundStreamServer $bound,
        bool $ownsLoop = false,
    ): NativeWorkerHandle {
        $context->attachLoop($loop);
        $sessions = [];
        $state = new WorkerStopState($ownsLoop);
        $handler = $bound->definition->handlerFor($context);

        $stopWatcher = null;
        $close = static function () use ($loop, &$stopWatcher, $bound, &$sessions): void {
            $failures = [];
            ApplicationShutdown::collect($failures, static function () use ($loop, &$stopWatcher): void {
                NativeWorkerHandle::cancelWatcher($loop, $stopWatcher);
            });
            self::retireSessions($sessions, $failures);
            ApplicationShutdown::collect($failures, static function () use ($bound): void {
                self::closeWorkerListener($bound);
            });
            ApplicationShutdown::resolve(null, $failures);
        };

        try {
            $bound->listener->setBufferBudget($context->bufferBudget);
            $bound->listener->start($loop, function (Connection $connection) use ($loop, $bound, $handler, &$sessions, $state): void {
                if ($state->isStopping()) {
                    $connection->closeGracefully();

                    return;
                }
                $session = new FramedConnection(
                    $loop,
                    $connection,
                    $bound->definition->codec(),
                    $handler,
                    $bound->definition->maxFramesPerTick,
                );
                $id = spl_object_id($connection);
                $sessions[$id] = $session;
                $connection->onClose(static function () use (&$sessions, $id, $loop, $state): void {
                    unset($sessions[$id]);
                    if ($sessions === []) {
                        $state->stopLoopIfStopping($loop);
                    }
                });
            });

            $stopWatcher = $loop->onReadable(
                $context->stopStream(),
                static function () use ($context, $bound, $loop, &$sessions, $state): void {
                    self::beginDrain($context, $bound, $loop, $sessions, $state);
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
            forceStop: static function () use ($context, $bound, $loop, &$sessions, $state): void {
                $failures = [];
                ApplicationShutdown::collect(
                    $failures,
                    $context->requestStop(...),
                    static function () use ($context, $bound, $loop, &$sessions, $state): void {
                        self::beginDrain($context, $bound, $loop, $sessions, $state);
                    },
                );
                self::retireSessions($sessions, $failures);
                $state->stopLoopIfStopping($loop);
                ApplicationShutdown::resolve(null, $failures);
            },
            close: $close,
            drained: static function () use (&$sessions, $state): bool {
                return $state->isStopping() && $sessions === [];
            },
        );
    }

    /**
     * Runs the bound stream listener until worker shutdown is requested.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    public static function run(
        WorkerContext $context,
        BoundStreamServer $bound,
        DiagnosticsPolicy $diagnostics = new DiagnosticsPolicy(),
    ): void {
        $loop = new SelectLoop($diagnostics->callbackOverrunSeconds);
        $handle = self::attach($loop, $context, $bound, ownsLoop: true);

        $handle->drive($loop);
    }

    /**
     * @param array<int, FramedConnection> $sessions
     * @throws \LogicException
     * @throws \Throwable
     */
    private static function beginDrain(
        WorkerContext $context,
        BoundStreamServer $bound,
        LoopInterface $loop,
        array &$sessions,
        WorkerStopState $state,
    ): void {
        $context->consumeStopWake();
        if ($state->isStopping()) {
            return;
        }

        $state->stop();
        $failures = [];
        ApplicationShutdown::collect($failures, static function () use ($bound): void {
            self::closeWorkerListener($bound);
        });
        foreach ($sessions as $session) {
            ApplicationShutdown::collect($failures, $session->closeGracefully(...));
        }
        if ($failures !== []) {
            self::retireSessions($sessions, $failures);
            $state->stopLoopIfStopping($loop);
            ApplicationShutdown::resolve(null, $failures);
        }
        if ($sessions === []) {
            $state->stopLoopIfStopping($loop);
        }
    }

    /**
     * @throws \Throwable
     */
    private static function closeWorkerListener(BoundStreamServer $bound): void
    {
        if ($bound->listener instanceof UnixListener) {
            $bound->listener->close(false);

            return;
        }
        $bound->listener->close();
    }

    /**
     * @param array<int, FramedConnection> $sessions
     * @param list<Throwable> $failures
     */
    private static function retireSessions(array $sessions, array &$failures): void
    {
        foreach ($sessions as $session) {
            ApplicationShutdown::collect($failures, $session->abort(...));
        }
    }
}
