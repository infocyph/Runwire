<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Closure;
use Infocyph\Runwire\Http\Http1\Internal\AdaptiveConnectionSampler;
use Infocyph\Runwire\Http\Http1\Internal\AdaptiveConnectionStrategy;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\NativeHttpConnection;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\LoopFactory;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Metrics\DiagnosticsPolicy;
use Infocyph\Runwire\Metrics\RuntimeMetrics;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Runtime\ApplicationLifecycleHooks;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\Runtime\RuntimeApplicationInterface;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Throwable;

/**
 * Runs native HTTP/1.1 and HTTP/2 sessions inside native event loops.
 */
final class NativeHttpWorker
{
    private const int HTTP1_ADAPTIVE_ACTIVE_CONNECTIONS = 256;

    /**
     * Attach an HTTP worker to an existing loop without taking loop ownership.
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Infocyph\Runwire\Exception\ApplicationShutdownException
     * @throws \Throwable
     */
    public static function attach(
        LoopInterface $loop,
        WorkerContext $context,
        BoundServer $bound,
        RuntimeContext $runtimeContext,
        RequestExecutionPolicy $requestExecution,
        ApplicationLifecycleHooks $lifecycle,
        DiagnosticsPolicy $diagnostics = new DiagnosticsPolicy(),
        bool $ownsLoop = false,
    ): NativeWorkerHandle {
        $context->attachLoop($loop);
        $sessions = [];
        $connections = [];
        $http1Adaptive = new AdaptiveConnectionStrategy(policy: $bound->definition->http1->adaptive);
        $http1Sampler = $http1Adaptive->requiresLoadSample()
            ? new AdaptiveConnectionSampler(
                activeCapacity: max(1, min(
                    self::HTTP1_ADAPTIVE_ACTIVE_CONNECTIONS,
                    $bound->definition->workerConnectionLimit,
                    $bound->listener->maxConnections(),
                )),
            )
            : null;
        $state = new WorkerStopState($ownsLoop);
        $application = $bound->definition->applicationFor(
            $context,
            $runtimeContext,
            $requestExecution,
            $lifecycle,
            $loop,
        );
        $sampler = new WorkerDiagnosticsSampler($context, $runtimeContext->metrics, $diagnostics, $loop);
        $stopWatcher = null;
        $shutdown = false;
        $applicationDraining = false;
        $drainApplication = static function () use ($application, $context, $state, &$sessions, &$applicationDraining): void {
            self::drainApplication($application, $context, $state, $sessions, $applicationDraining);
        };
        $handler = self::requestHandler($application, $context, $sampler, $drainApplication);

        try {
            $application->start();
            $bound->listener->setBufferBudget($context->bufferBudget);
            $bound->listener->start(
                $loop,
                static function (Connection $connection) use (
                    $loop,
                    $bound,
                    $handler,
                    $drainApplication,
                    &$sessions,
                    &$connections,
                    $http1Adaptive,
                    $http1Sampler,
                    $state,
                    $runtimeContext,
                    $requestExecution,
                    $sampler,
                ): void {
                    $connectionLimit = LoopFactory::connectionLimit($loop);
                    if ($connectionLimit !== null && count($connections) >= $connectionLimit) {
                        $connection->abort(CloseReason::LOCAL_ABORT);
                        $runtimeContext->metrics->recordRejectedConnection();
                        $sampler->sample();

                        return;
                    }

                    self::attachConnection(
                        $connection,
                        $loop,
                        $bound,
                        $handler,
                        $sessions,
                        $connections,
                        $http1Adaptive,
                        $http1Sampler,
                        $state,
                        $runtimeContext->metrics,
                        $sampler,
                        $requestExecution,
                    );
                    $connection->onClose($drainApplication);
                },
            );
            $stopWatcher = $loop->onReadable(
                $context->stopStream(),
                static function () use ($drainApplication, $context, $bound, $loop, &$sessions, &$connections, $state, $sampler): void {
                    self::beginDrain($drainApplication, $context, $bound, $loop, $sessions, $connections, $state);
                    $sampler->sample(true);
                },
            );

            $sampler->sample(true);
            $context->ready();
        } catch (Throwable $error) {
            $failures = [];

            ApplicationShutdown::collect(
                $failures,
                static function () use ($loop, &$stopWatcher): void {
                    NativeWorkerHandle::cancelWatcher($loop, $stopWatcher);
                },
                $bound->listener->close(...),
            );

            ApplicationShutdown::finish(
                $application,
                $error,
                $context->shutdownReason(),
                $failures,
            );
        }

        $runtimeContext->metrics->setHttpBackpressureSource(static function () use (&$sessions, &$connections): array {
            return NativeHttpConnection::pressureSummary($sessions, $connections);
        });

        return new NativeWorkerHandle(
            stop: static function () use ($context): void {
                $context->requestStop();
            },
            forceStop: static function () use (
                $drainApplication,
                $context,
                $bound,
                $loop,
                &$sessions,
                &$connections,
                $state,
                $sampler,
            ): void {
                $failures = [];
                ApplicationShutdown::collect(
                    $failures,
                    $context->requestStop(...),
                    static function () use ($drainApplication, $context, $bound, $loop, &$sessions, &$connections, $state): void {
                        self::beginDrain($drainApplication, $context, $bound, $loop, $sessions, $connections, $state);
                    },
                    static function () use (&$connections, $loop, $state): void {
                        self::forceClose($connections, $loop, $state);
                    },
                    static function () use ($sampler): void {
                        $sampler->sample(true);
                    },
                );
                ApplicationShutdown::resolve(null, $failures);
            },
            close: static function () use (
                $loop,
                &$stopWatcher,
                $bound,
                &$connections,
                $application,
                $context,
                $sampler,
                &$shutdown,
                $state,
                $runtimeContext,
            ): void {
                $runtimeContext->metrics->setHttpBackpressureSource(null);
                self::closeWorker($loop, $stopWatcher, $bound, $connections, $application, $context, $sampler, $shutdown, $state);
            },
            drained: static function () use (&$sessions, $state): bool {
                return $state->isStopping() && $sessions === [];
            },
        );
    }

    /**
     * Runs the bound HTTP listener until worker shutdown and drains active sessions.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    public static function run(
        WorkerContext $context,
        BoundServer $bound,
        RuntimeContext $runtimeContext,
        RequestExecutionPolicy $requestExecution,
        ApplicationLifecycleHooks $lifecycle,
        DiagnosticsPolicy $diagnostics = new DiagnosticsPolicy(),
    ): void {
        $loop = LoopFactory::native($diagnostics);
        $handle = self::attach(
            $loop,
            $context,
            $bound,
            $runtimeContext,
            $requestExecution,
            $lifecycle,
            $diagnostics,
            ownsLoop: true,
        );

        $handle->drive($loop);
    }

    /**
     * @param Closure(HttpRequest, ResponseWriterInterface): void $handler
     * @param array<int, NativeHttpConnection> $sessions
     * @param array<int, Connection> $connections
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \LogicException
     * @throws \Throwable
     */
    private static function attachConnection(
        Connection $connection,
        LoopInterface $loop,
        BoundServer $bound,
        Closure $handler,
        array &$sessions,
        array &$connections,
        AdaptiveConnectionStrategy $http1Adaptive,
        ?AdaptiveConnectionSampler $http1Sampler,
        WorkerStopState $state,
        RuntimeMetrics $metrics,
        WorkerDiagnosticsSampler $sampler,
        RequestExecutionPolicy $requestExecution,
    ): void {
        if ($state->isStopping()) {
            $connection->closeGracefully();

            return;
        }

        $protocol = $connection->negotiatedProtocol();
        $http1TcpNoDelayDefault = true;
        if ($protocol === null || $protocol === '' || $protocol === 'http/1.1') {
            $http1TcpNoDelayDefault = $http1Adaptive->tcpNoDelay(
                $http1Sampler?->sample(count($connections)),
            );
        }

        $session = NativeHttpConnection::attach(
            $loop,
            $connection,
            $handler,
            $bound->definition->http1,
            $bound->definition->http2,
            $http1TcpNoDelayDefault,
        );
        if ($session === null) {
            return;
        }

        $session->configureUploadDeadline($requestExecution);
        $session->observeErrors($metrics);
        $metrics->connectionOpened($session->version);
        $id = spl_object_id($connection);
        $sessions[$id] = $session;
        $connections[$id] = $connection;
        $http1Sampler?->add($connection);
        $connection->onClose(static function () use (
            &$sessions,
            &$connections,
            $id,
            $loop,
            $state,
            $metrics,
            $sampler,
            $session,
            $connection,
            $http1Sampler,
        ): void {
            $session->recordConnectionFailure($metrics, $connection);
            $metrics->connectionClosed(
                $session->version,
                $connection->bytesRead(),
                $connection->bytesWritten(),
                $connection->lifetimeNanoseconds(),
                $connection->backpressureEvents(),
            );
            $http1Sampler?->remove($connection);
            unset($sessions[$id], $connections[$id]);
            $sampler->sample();
            if ($sessions === []) {
                $state->finishDrain($loop);
            }
        });
    }

    /**
     * @param Closure(): void $drainApplication
     * @param array<int, NativeHttpConnection> $sessions
     * @param array<int, Connection> $connections
     * @throws \LogicException
     * @throws \Throwable
     */
    private static function beginDrain(
        Closure $drainApplication,
        WorkerContext $context,
        BoundServer $bound,
        LoopInterface $loop,
        array &$sessions,
        array &$connections,
        WorkerStopState $state,
    ): void {
        $context->consumeStopWake();
        if ($state->isStopping()) {
            return;
        }

        $state->stop();
        $failures = [];
        ApplicationShutdown::collect($failures, $bound->listener->close(...), $drainApplication);
        foreach ($sessions as $session) {
            ApplicationShutdown::collect($failures, $session->drain(...));
        }
        if ($failures !== []) {
            ApplicationShutdown::collect($failures, static function () use ($connections, $loop, $state): void {
                self::forceClose($connections, $loop, $state);
            });
            ApplicationShutdown::resolve(null, $failures);
        }
        if ($sessions === []) {
            $state->stopLoopIfStopping($loop);
        } elseif ($context->recycling()) {
            $state->scheduleGrace(
                $loop,
                $context->recyclePolicy->gracefulTimeoutSeconds,
                static function () use (&$connections, $loop, $state): void {
                    self::forceClose($connections, $loop, $state);
                },
            );
        }
    }

    /**
     * @param array<int, Connection> $connections
     * @throws \LogicException
     * @throws \Throwable
     */
    private static function closeWorker(
        LoopInterface $loop,
        ?int &$stopWatcher,
        BoundServer $bound,
        array $connections,
        RuntimeApplicationInterface $application,
        WorkerContext $context,
        WorkerDiagnosticsSampler $sampler,
        bool &$shutdown,
        WorkerStopState $state,
    ): void {
        $failures = [];
        ApplicationShutdown::collect($failures, static function () use ($state, $loop): void {
            $state->cancelGrace($loop);
        });
        ApplicationShutdown::collect($failures, static function () use ($loop, &$stopWatcher): void {
            NativeWorkerHandle::cancelWatcher($loop, $stopWatcher);
        });
        foreach ($connections as $connection) {
            ApplicationShutdown::collect($failures, static function () use ($connection): void {
                $connection->abort(CloseReason::LOCAL_ABORT);
            });
        }
        ApplicationShutdown::collect(
            $failures,
            static function () use ($sampler): void {
                $sampler->sample(true);
            },
            $bound->listener->close(...),
        );
        if (!$shutdown) {
            $shutdown = true;
            ApplicationShutdown::finish($application, reason: $context->shutdownReason(), additionalFailures: $failures);

            return;
        }
        ApplicationShutdown::resolve(null, $failures);
    }

    private static function completionCallback(
        RuntimeApplicationInterface $application,
        WorkerContext $context,
        HttpRequest $request,
        WorkerDiagnosticsSampler $sampler,
    ): Closure {
        $completed = false;

        return static function () use (
            $application,
            $context,
            $request,
            $sampler,
            &$completed,
        ): void {
            if ($completed) {
                return;
            }

            $completed = true;
            $context->recordRequestCompleted();
            if ($request->context->cancellation->reason() === CancellationReason::DEADLINE_EXCEEDED) {
                $context->reportDeadlineExceeded($request->context->requestId);
            }
            if (!$application->healthy()) {
                $context->requestStop();
            }
            $sampler->sample();
        };
    }

    /** @param array<int, NativeHttpConnection> $sessions */
    private static function drainApplication(
        RuntimeApplicationInterface $application,
        WorkerContext $context,
        WorkerStopState $state,
        array $sessions,
        bool &$applicationDraining,
    ): void {
        if (!$state->isStopping() || $applicationDraining) {
            return;
        }

        foreach ($sessions as $session) {
            if ($session->hasPendingRequestAdmission()) {
                return;
            }
        }

        $applicationDraining = true;
        $application->drain($context->shutdownReason());
    }

    /**
     * @param array<int, Connection> $connections
     * @throws \Throwable
     */
    private static function forceClose(array $connections, LoopInterface $loop, WorkerStopState $state): void
    {
        $failures = [];
        foreach ($connections as $connection) {
            ApplicationShutdown::collect($failures, static function () use ($connection): void {
                $connection->abort(CloseReason::LOCAL_ABORT);
            });
        }
        $state->stopLoopIfStopping($loop);
        ApplicationShutdown::resolve(null, $failures);
    }

    /**
     * @param Closure(): void|null $drainApplication
     * @return Closure(HttpRequest, ResponseWriterInterface): void
     */
    private static function requestHandler(
        RuntimeApplicationInterface $application,
        WorkerContext $context,
        WorkerDiagnosticsSampler $sampler,
        ?Closure $drainApplication = null,
    ): Closure {
        return static function (HttpRequest $request, ResponseWriterInterface $writer) use ($application, $context, $sampler, $drainApplication): void {
            $context->recordRequestStarted();
            $complete = self::completionCallback($application, $context, $request, $sampler);

            $request->context->observeCompletion($complete);

            try {
                $application->handle($request, $writer);
            } catch (Throwable $error) {
                if (!$request->context->hasOwnedWork()) {
                    $complete();
                }

                throw $error;
            } finally {
                $drainApplication?->__invoke();
            }
        };
    }
}
