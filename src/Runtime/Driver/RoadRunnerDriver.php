<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Driver;

use Closure;
use Infocyph\Runwire\RoadRunnerOptions;
use Infocyph\Runwire\Runtime\Host\HostDriverInterface;
use Infocyph\Runwire\Runtime\Host\RoadRunnerResponseWriter;
use Infocyph\Runwire\Runtime\Host\RoadRunnerSession;
use Infocyph\Runwire\Runtime\Host\RoadRunnerSessionInterface;
use Infocyph\Runwire\Runtime\Internal\ApplicationShutdown;
use Infocyph\Runwire\Runtime\Internal\WorkerRecycleState;
use Infocyph\Runwire\Runtime\RuntimeApplicationInterface;
use Infocyph\Runwire\Supervisor\WorkerRecyclePolicy;
use Throwable;

/**
 * Runs persistent HTTP request handling through a RoadRunner worker session.
 */
final class RoadRunnerDriver implements HostDriverInterface
{
    /** @var Closure(): RoadRunnerSessionInterface */
    private readonly Closure $sessionFactory;

    private ?RoadRunnerSessionInterface $session = null;

    /**
     * @param callable(): RoadRunnerSessionInterface|null $sessionFactory
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly RoadRunnerOptions $options,
        ?callable $sessionFactory = null,
        private readonly WorkerRecyclePolicy $recyclePolicy = new WorkerRecyclePolicy(),
    ) {
        $this->sessionFactory = $sessionFactory === null
            ? RoadRunnerSession::create(...)
            : Closure::fromCallable($sessionFactory);
    }

    /**
     * Processes requests from a RoadRunner session until the worker stops or recycles.
     * @throws \Infocyph\Runwire\Exception\ApplicationShutdownException
     * @throws \Throwable
     */
    #[\Override]
    public function run(RuntimeApplicationInterface $application): void
    {
        $failure = null;

        try {
            $session = ($this->sessionFactory)();
            $this->session = $session;
            $application->start();
            $this->runRequests($session, $application);
        } catch (Throwable $error) {
            $failure = $error;
        } finally {
            $this->session = null;
        }

        ApplicationShutdown::finish($application, $failure);
    }

    /**
     * Stops the active RoadRunner session when present.
     */
    #[\Override]
    public function stop(): void
    {
        $this->session?->stop();
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function runRequests(RoadRunnerSessionInterface $session, RuntimeApplicationInterface $application): void
    {
        $recycle = new WorkerRecycleState($this->recyclePolicy);
        while (($request = $session->waitRequest($this->options->maxRequestBodyBytes)) !== null) {
            try {
                $writer = new RoadRunnerResponseWriter(
                    $session,
                    $this->options->maxResponseBytes,
                    strtoupper($request->method) === 'HEAD',
                    $request->context,
                );
                $application->handle($request, $writer, completeResponse: true);
                if (!$application->healthy()) {
                    $session->stop();

                    return;
                }
            } finally {
                if ($recycle->recordRequestCompleted()) {
                    $session->stop();
                }
            }
        }
    }
}
