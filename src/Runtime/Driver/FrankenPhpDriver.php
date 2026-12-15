<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Driver;

use Closure;
use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\FrankenPhpOptions;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime\Enum\FrankenPhpMode;
use Infocyph\Runwire\Runtime\Host\HostDriverInterface;
use Infocyph\Runwire\Runtime\Host\HostRequestFactory;
use Infocyph\Runwire\Runtime\Host\NativePhpResponseWriterFactory;
use Infocyph\Runwire\Runtime\Internal\ApplicationShutdown;
use Infocyph\Runwire\Runtime\Internal\WorkerRecycleState;
use Infocyph\Runwire\Runtime\RuntimeApplicationInterface;
use Infocyph\Runwire\Supervisor\WorkerRecyclePolicy;
use LogicException;
use Throwable;

/**
 * Runs applications through FrankenPHP classic or persistent worker mode.
 */
final readonly class FrankenPhpDriver implements HostDriverInterface
{
    /** @var Closure(): HttpRequest */
    private Closure $requestFactory;

    /** @var Closure(callable): bool|null */
    private ?Closure $workerRequestHandler;

    /** @var Closure(string): ResponseWriterInterface|null */
    private ?Closure $writerFactory;

    /**
     * @param callable(): HttpRequest|null $requestFactory
     * @param callable(string): ResponseWriterInterface|null $writerFactory
     * @param callable(callable): bool|null $workerRequestHandler
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private FrankenPhpOptions $options,
        ?callable $requestFactory = null,
        ?callable $writerFactory = null,
        ?callable $workerRequestHandler = null,
        private WorkerRecyclePolicy $recyclePolicy = new WorkerRecyclePolicy(),
    ) {
        $hostRequestFactory = new HostRequestFactory();
        $this->requestFactory = $requestFactory === null
            ? static fn(): HttpRequest => $hostRequestFactory->fromGlobals($options->maxRequestBodyBytes)
            : Closure::fromCallable($requestFactory);
        $this->workerRequestHandler = $workerRequestHandler === null
            ? self::nativeWorkerRequestHandler()
            : Closure::fromCallable($workerRequestHandler);
        $this->writerFactory = $writerFactory === null ? null : Closure::fromCallable($writerFactory);
    }

    /**
     * Runs the application in resolved FrankenPHP classic or worker mode.
     * @throws \Infocyph\Runwire\Exception\ApplicationShutdownException
     * @throws \Throwable
     */
    #[\Override]
    public function run(RuntimeApplicationInterface $application): void
    {
        $failure = null;

        try {
            $application->start();
            if ($this->mode() === FrankenPhpMode::WORKER) {
                $this->runWorker($application);
            } else {
                $this->handleCurrentRequest($application);
            }
        } catch (Throwable $error) {
            $failure = $error;
        }

        ApplicationShutdown::finish($application, $failure);
    }

    /**
     * Requests driver shutdown; FrankenPHP owns its host lifecycle.
     */
    #[\Override]
    public function stop(): void {}

    /** @return Closure(callable): bool|null */
    private static function nativeWorkerRequestHandler(): ?Closure
    {
        if (!function_exists('frankenphp_handle_request')) {
            return null;
        }

        /** @var Closure(callable): bool $handler */
        $handler = \frankenphp_handle_request(...);

        return $handler;
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function handleCurrentRequest(RuntimeApplicationInterface $application): void
    {
        $request = ($this->requestFactory)();
        if ($this->writerFactory !== null) {
            $application->handle($request, ($this->writerFactory)($request->method), completeResponse: true);

            return;
        }

        new NativePhpResponseWriterFactory()->dispatch($application, $request, $this->options->maxResponseBytes);
    }

    private function mode(): FrankenPhpMode
    {
        if ($this->options->mode !== FrankenPhpMode::AUTO) {
            return $this->options->mode;
        }

        $config = getenv('FRANKENPHP_CONFIG');

        return is_string($config) && preg_match('/(?:^|\s)worker(?:\s|$)/i', $config) === 1
            ? FrankenPhpMode::WORKER
            : FrankenPhpMode::CLASSIC;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function runWorker(RuntimeApplicationInterface $application): void
    {
        if ($this->workerRequestHandler === null) {
            throw new RuntimeUnavailableException('FrankenPHP worker mode requires frankenphp_handle_request().');
        }

        $recycle = new WorkerRecycleState($this->recyclePolicy);
        while ($this->runWorkerTurn($application, $recycle, $this->workerRequestHandler)) {
            // The host owns blocking request admission.
        }
    }

    /**
     * @param Closure(callable): bool $handler
     * @throws \Throwable
     */
    private function runWorkerTurn(RuntimeApplicationInterface $application, WorkerRecycleState $recycle, Closure $handler): bool
    {
        $owner = $application;
        $failure = null;
        $active = true;
        $recycleRequested = false;

        try {
            $keepRunning = $handler(function () use (&$owner, &$failure, &$active, &$recycleRequested, $recycle): void {
                $current = $owner;
                $owner = null;

                try {
                    if ($current === null) {
                        throw new LogicException('FrankenPHP request callback is no longer owned by this host turn.');
                    }
                    $this->handleCurrentRequest($current);
                } catch (Throwable $error) {
                    if ($active) {
                        $failure ??= $error;
                    }

                    throw $error;
                } finally {
                    if ($current !== null) {
                        $recycleRequested = $recycle->recordRequestCompleted();
                    }
                }
            });
            if ($failure !== null) {
                throw $failure;
            }

            return $keepRunning && !$recycleRequested && $application->healthy();
        } finally {
            $active = false;
            $owner = null;
            $failure = null;
        }
    }
}
