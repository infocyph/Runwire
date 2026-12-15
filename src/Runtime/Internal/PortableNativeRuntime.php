<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Runtime\RuntimeSelection;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Supervisor\Enum\WorkerRole;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerRecyclePolicy;
use LogicException;
use Throwable;

/**
 * Runs native listeners in one process when prefork process capabilities are unavailable.
 */
final class PortableNativeRuntime
{
    /** @var list<WorkerContext> */
    private array $contexts = [];

    private ?int $drainDeadlineTimer = null;

    private ?int $drainPollTimer = null;

    private bool $driving = false;

    /** @var list<NativeWorkerHandle> */
    private array $handles = [];

    private ?SelectLoop $loop = null;

    private bool $started = false;

    private bool $stopping = false;

    /**
     * @param array<string, BoundServer|BoundStreamServer|BoundDatagramServer> $bound
     */
    public function __construct(
        private readonly array $bound,
        private readonly RuntimeSelection $selection,
        private readonly RuntimeOptions $options,
    ) {}

    /**
     * Run all bound native listeners on one shared SelectLoop.
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    public function run(): void
    {
        if ($this->started) {
            throw new LogicException('Portable native runtime can only be run once.');
        }

        $loop = new SelectLoop($this->options->diagnostics->callbackOverrunSeconds);
        $this->loop = $loop;
        $this->started = true;
        $failure = null;

        try {
            foreach ($this->bound as $name => $target) {
                $this->attachTarget($name, $target);
                if ($this->stopping) {
                    break;
                }
            }
            if (!$this->stopping) {
                $this->driving = true;
                $loop->run();
            }
        } catch (Throwable $error) {
            $failure = $error;
        } finally {
            $this->driving = false;
        }

        $this->close($failure);
    }

    /**
     * Request graceful or forced shutdown of the portable runtime.
     * @throws \OverflowException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function stop(bool $force = false): void
    {
        $loop = $this->loop;
        if ($loop === null) {
            return;
        }

        if (!$this->driving) {
            $this->stopping = true;

            return;
        }
        if ($force) {
            $this->forceStop($loop);

            return;
        }

        $this->stopGracefully($loop);
    }

    private static function groupName(
        string $name,
        BoundServer|BoundStreamServer|BoundDatagramServer $target,
    ): string {
        return match (true) {
            $target instanceof BoundServer => 'http:' . $name,
            $target instanceof BoundStreamServer => $target->definition->transport->value . ':' . $name,
            $target instanceof BoundDatagramServer => 'udp:' . $name,
        };
    }

    private function allDrained(): bool
    {
        return array_all($this->handles, fn(NativeWorkerHandle $handle): bool => $handle->drained());
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function attachTarget(
        string $name,
        BoundServer|BoundStreamServer|BoundDatagramServer $target,
    ): void {
        $role = $target instanceof BoundServer ? WorkerRole::HTTP : WorkerRole::CUSTOM;
        $context = $this->newContext(self::groupName($name, $target), $role);
        $loop = $this->requiredLoop();

        $this->handles[] = match (true) {
            $target instanceof BoundServer => NativeHttpWorker::attach(
                $loop,
                $context,
                $target,
                $this->runtimeContext($context),
                $this->options->requestExecution,
                $this->options->applicationLifecycle,
                $this->options->diagnostics,
            ),
            $target instanceof BoundStreamServer => NativeStreamWorker::attach($loop, $context, $target),
            $target instanceof BoundDatagramServer => NativeDatagramWorker::attach($loop, $context, $target),
        };
    }

    /** @throws \Throwable */
    private function cancelDrainTimers(): void
    {
        $loop = $this->loop;
        if ($loop === null) {
            return;
        }
        $failures = [];
        ApplicationShutdown::collect(
            $failures,
            function () use ($loop): void {
                NativeWorkerHandle::cancelWatcher($loop, $this->drainPollTimer);
            },
            function () use ($loop): void {
                NativeWorkerHandle::cancelWatcher($loop, $this->drainDeadlineTimer);
            },
        );
        ApplicationShutdown::resolve(null, $failures);
    }

    /**
     * @throws \Throwable
     */
    private function close(?Throwable $primary): void
    {
        $failures = [];
        ApplicationShutdown::collect($failures, $this->cancelDrainTimers(...));
        foreach (array_reverse($this->handles) as $handle) {
            ApplicationShutdown::collect($failures, $handle->close(...));
        }
        foreach (array_reverse($this->contexts) as $context) {
            ApplicationShutdown::collect($failures, $context->close(...));
        }

        $this->handles = [];
        $this->contexts = [];
        $this->loop = null;

        ApplicationShutdown::resolve($primary, $failures);
    }

    private function drainTimeoutSeconds(): float
    {
        $timeout = $this->options->workerRecycle->gracefulTimeoutSeconds;
        foreach ($this->bound as $target) {
            $timeout = max($timeout, $target->definition->workerShutdownTimeoutSeconds);
        }

        return $timeout;
    }

    /** @throws \Throwable */
    private function forceStop(SelectLoop $loop): void
    {
        $this->stopping = true;
        $failures = [];
        ApplicationShutdown::collect($failures, $this->cancelDrainTimers(...));
        foreach ($this->handles as $handle) {
            ApplicationShutdown::collect($failures, static function () use ($handle): void {
                $handle->stop(true);
            });
        }
        $loop->stop();
        ApplicationShutdown::resolve(null, $failures);
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function newContext(string $group, WorkerRole $role): WorkerContext
    {
        $pid = getmypid();
        $pid = is_int($pid) ? $pid : 0;
        $context = new WorkerContext(
            group: $group,
            slot: 0,
            generation: 0,
            pid: $pid,
            parentPid: $pid,
            recyclePolicy: new WorkerRecyclePolicy(
                gracefulTimeoutSeconds: $this->options->workerRecycle->gracefulTimeoutSeconds,
            ),
            admissionPolicy: $this->options->admission,
            role: $role,
        );
        $this->contexts[] = $context;

        return $context;
    }

    private function requiredLoop(): SelectLoop
    {
        return $this->loop ?? throw new LogicException('Portable native loop is unavailable before run().');
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function runtimeContext(WorkerContext $context): RuntimeContext
    {
        return RuntimeContext::fromCapabilities(
            $this->selection->capabilities,
            'native-portable',
            workerSlot: 0,
            generation: 0,
            pid: $context->pid,
            concurrent: false,
        );
    }

    /**
     * @throws \OverflowException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function scheduleDrainCompletion(SelectLoop $loop): void
    {
        try {
            $this->drainPollTimer = $loop->repeat(0.01, function (int $timer) use ($loop): void {
                if ($this->drainPollTimer !== $timer || !$this->driving || !$this->allDrained()) {
                    return;
                }

                try {
                    $this->cancelDrainTimers();
                } finally {
                    $loop->stop();
                }
            });
            $this->drainDeadlineTimer = $loop->delay($this->drainTimeoutSeconds(), function (int $timer) use ($loop): void {
                if ($this->drainDeadlineTimer !== $timer || !$this->driving) {
                    return;
                }
                $this->drainDeadlineTimer = null;
                $this->forceStop($loop);
            });
        } catch (Throwable $error) {
            $failures = [];
            ApplicationShutdown::collect($failures, $this->cancelDrainTimers(...));
            $loop->stop();
            ApplicationShutdown::resolve($error, $failures);
        }
    }

    /**
     * @throws \OverflowException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function stopGracefully(SelectLoop $loop): void
    {
        if ($this->stopping) {
            return;
        }

        $this->stopping = true;
        $failures = [];
        foreach ($this->handles as $handle) {
            ApplicationShutdown::collect($failures, $handle->stop(...));
        }
        if ($failures !== []) {
            $loop->stop();
            ApplicationShutdown::resolve(null, $failures);
        }
        if ($this->allDrained()) {
            $loop->stop();

            return;
        }

        $this->scheduleDrainCompletion($loop);
    }
}
