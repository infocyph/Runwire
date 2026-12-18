<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Internal;

use Fiber;
use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Coroutine\CoroutineDiagnosticsSnapshot;
use Infocyph\Runwire\Coroutine\CoroutinePolicy;
use Infocyph\Runwire\Coroutine\Deferred;
use Infocyph\Runwire\Coroutine\Enum\TaskState;
use Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException;
use Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException;
use Infocyph\Runwire\Coroutine\Exception\InvalidSuspensionException;
use Infocyph\Runwire\Coroutine\Future;
use Infocyph\Runwire\Coroutine\Task;
use Infocyph\Runwire\Coroutine\TaskLocal;
use Infocyph\Runwire\Loop\LoopDiagnosticsProviderInterface;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use LogicException;
use OverflowException;
use Throwable;

/** @internal */
final class FiberScheduler
{
    private readonly ReadyQueue $ready;

    private int $cancelledTotal = 0;

    private int $completedTotal = 0;

    private ?Task $currentTask = null;

    private bool $draining = false;

    private bool $drainScheduled = false;

    private bool $driving = false;

    private int $failedTotal = 0;

    private int $nextTaskId = 1;

    private int $readyQueueMaxDepth = 0;

    private int $resumesTotal = 0;

    /** @var array<int, SuspensionState> */
    private array $retiringSuspensions = [];

    private int $spawnedTotal = 0;

    /** @var array<int, Task> */
    private array $tasks = [];

    /**
     * Create a scheduler around the supplied loop and coroutine policy.
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly CoroutinePolicy $policy,
    ) {
        $this->ready = new ReadyQueue($this->policy->maxReadyBacklog);
    }

    /** @internal */
    public function activeTaskCount(): int
    {
        return count($this->tasks);
    }

    /**
     * Retry unresolved retirement before admitting another native suspension or task.
     * @throws \Throwable
     */
    public function assertRetired(): void
    {
        $failure = null;
        foreach ($this->retiringSuspensions as $state) {
            $error = $this->retireSuspension($state);
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Suspend the current task until the future completes.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function awaitFuture(
        Future $future,
        bool $cancellable = true,
        bool $ignoreCancellationOnCompletion = false,
    ): mixed {
        $this->requireCurrentTask();

        if ($future->isComplete()) {
            return $future->result();
        }

        return Fiber::suspend(new FutureSuspension(
            $future,
            $cancellable,
            $ignoreCancellationOnCompletion,
        ));
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function currentCancellation(): CancellationToken
    {
        return $this->requireCurrentTask()->cancellation();
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function currentTaskId(): int
    {
        return $this->requireCurrentTask()->id();
    }

    /**
     * Create a deferred result bound to this scheduler.
     */
    public function deferred(): Deferred
    {
        return new Deferred($this, $this->policy->maxFutureWaiters);
    }

    /** @internal */
    public function diagnostics(
        int $rootScopesActive = 0,
        int $requestScopesActive = 0,
        int $backgroundScopesActive = 0,
        int $backgroundTasksActive = 0,
    ): CoroutineDiagnosticsSnapshot {
        $runnableTasks = 0;
        $suspendedTasks = 0;
        foreach ($this->tasks as $task) {
            switch ($task->state()) {
                case TaskState::NEW:
                case TaskState::RUNNABLE:
                case TaskState::RUNNING:
                    ++$runnableTasks;

                    break;
                case TaskState::SUSPENDED:
                    ++$suspendedTasks;

                    break;
                default:
                    break;
            }
        }

        $loopTimersActive = 0;
        $loopDeferredBacklog = 0;
        $loopReadWatchers = 0;
        $loopWriteWatchers = 0;
        if ($this->loop instanceof LoopDiagnosticsProviderInterface) {
            $loopDiagnostics = $this->loop->diagnostics();
            $loopTimersActive = $loopDiagnostics->timersActive;
            $loopDeferredBacklog = $loopDiagnostics->deferredBacklog;
            $loopReadWatchers = $loopDiagnostics->readWatchers;
            $loopWriteWatchers = $loopDiagnostics->writeWatchers;
        }
        $now = hrtime(true);

        return new CoroutineDiagnosticsSnapshot(
            sampledAtMonotonicNanoseconds: is_int($now) ? $now : (int) $now,
            activeTasks: count($this->tasks),
            runnableTasks: $runnableTasks,
            suspendedTasks: $suspendedTasks,
            completedTotal: $this->completedTotal,
            failedTotal: $this->failedTotal,
            cancelledTotal: $this->cancelledTotal,
            spawnedTotal: $this->spawnedTotal,
            readyQueueDepth: $this->ready->count(),
            readyQueueMaxDepth: $this->readyQueueMaxDepth,
            resumesTotal: $this->resumesTotal,
            rootScopesActive: $rootScopesActive,
            requestScopesActive: $requestScopesActive,
            backgroundScopesActive: $backgroundScopesActive,
            backgroundTasksActive: $backgroundTasksActive,
            loopTimersActive: $loopTimersActive,
            loopDeferredBacklog: $loopDeferredBacklog,
            loopReadWatchers: $loopReadWatchers,
            loopWriteWatchers: $loopWriteWatchers,
            maxTasks: $this->policy->maxTasks,
            maxReadyBacklog: $this->policy->maxReadyBacklog,
            maxWaitersPerPrimitive: $this->policy->maxWaitersPerPrimitive,
            maxResumesPerTick: $this->policy->maxResumesPerTick,
        );
    }

    /**
     * Drive the underlying event loop until all scheduled tasks settle.
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function drive(): void
    {
        if ($this->driving) {
            throw new LogicException('Coroutine scheduler event loop is already being driven.');
        }

        $this->driving = true;

        try {
            if (!$this->ready->isEmpty()) {
                $this->scheduleDrain();
            }
            $this->loop->run();
            if (!$this->ready->isEmpty()) {
                $this->recoverPendingWork();
                $this->loop->run();
            }
            if ($this->tasks === []) {
                return;
            }

            $deadlock = CoroutineDeadlockException::fromSnapshot($this->diagnostics());
            $this->cancelAll(CancellationReason::HOST_CANCELLED);
            if (!$this->ready->isEmpty()) {
                $this->scheduleDrain();
                $this->loop->run();
            }

            throw $deadlock;
        } finally {
            $this->driving = false;
        }
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function hasTaskLocal(TaskLocal $key): bool
    {
        return $this->requireCurrentTask()->taskLocalState()->has($key);
    }

    /**
     * Return the event loop owned by this scheduler.
     */
    public function loop(): LoopInterface
    {
        return $this->loop;
    }

    /** @internal */
    public function maxWaitersPerPrimitive(): int
    {
        return $this->policy->maxWaitersPerPrimitive;
    }

    /**
     * Re-arm owned ready work after a backend rejected both wake registrations.
     * Never drives or takes ownership of the host loop.
     * @throws \Throwable
     */
    public function recoverPendingWork(): void
    {
        if (!$this->ready->isEmpty() && !$this->draining) {
            $failure = $this->scheduleDrain();
            if ($failure !== null) {
                throw $failure;
            }
        }
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function removeTaskLocal(TaskLocal $key): bool
    {
        return $this->requireCurrentTask()->taskLocalState()->remove($key);
    }

    /**
     * Enqueue a task to resume with a value.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     */
    public function resume(Task $task, mixed $value = null, bool $ignoreCancellation = false): bool
    {
        return $this->enqueueResume($task, $value, null, $ignoreCancellation);
    }

    /**
     * Enqueue a task to resume by throwing an exception into it.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     */
    public function resumeException(Task $task, Throwable $error, bool $ignoreCancellation = false): bool
    {
        return $this->enqueueResume($task, null, $error, $ignoreCancellation);
    }

    /** Preserve failed native ownership without retaining the terminal wake consumer. */
    public function retireSuspension(SuspensionState $state): ?Throwable
    {
        $failure = $state->retire($this->loop);
        $id = spl_object_id($state);
        if ($failure === null) {
            unset($this->retiringSuspensions[$id]);
        } else {
            $this->retiringSuspensions[$id] = $state;
        }

        return $failure;
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function setTaskLocal(TaskLocal $key, mixed $value): void
    {
        $this->requireCurrentTask()->taskLocalState()->set($key, $value);
    }

    /**
     * Suspend the current task for the requested duration.
     * Scheduler wakeups are required to resume without a payload.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function sleep(float $seconds): void
    {
        if (!is_finite($seconds) || $seconds < 0.0) {
            throw new \InvalidArgumentException('Coroutine sleep duration must be finite and non-negative.');
        }
        $this->requireCurrentTask();
        if ($seconds === 0.0) {
            $this->yieldNow();

            return;
        }

        if (Fiber::suspend(new LoopWaitSuspension(
            $this->loop,
            fn(\Closure $wake): int => $this->loop->delay(
                $seconds,
                static function (int $id) use ($wake): void {
                    unset($id);
                    $wake();
                },
            ),
        )) !== null) {
            throw new LogicException('Loop-backed coroutine resumed with an unexpected payload.');
        }
    }

    /**
     * @template TResult
     * @return Task<TResult>
     * @param callable(): TResult $callback
     * @internal
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function spawn(
        callable $callback,
        CancellationSource $source,
        ?\Closure $onChange = null,
    ): Task {
        $this->assertRetired();
        if (count($this->tasks) >= $this->policy->maxTasks) {
            throw new CoroutineOverflowException('Coroutine task limit exceeded.');
        }
        if ($this->nextTaskId === PHP_INT_MAX) {
            throw new OverflowException('Coroutine task ID space is exhausted.');
        }

        if (!$this->draining) {
            $failure = $this->scheduleDrain();
            if ($failure !== null) {
                throw $failure;
            }
        }

        $taskLocals = $this->currentTask?->taskLocalState()->fork() ?? new TaskLocalState();
        $task = new Task(
            $this->nextTaskId++,
            $this,
            $source,
            $callback,
            $taskLocals,
            $onChange,
        );
        $this->tasks[$task->id()] = $task;
        $this->ready->enqueue($task);
        ++$this->spawnedTotal;
        $this->readyQueueMaxDepth = max($this->readyQueueMaxDepth, $this->ready->count());

        return $task;
    }

    /**
     * Scheduler wakeups are required to resume without a payload.
     *
     * @param resource $stream
     * @throws \LogicException
     */
    public function suspendReadable(mixed $stream): void
    {
        $this->requireCurrentTask();
        if (Fiber::suspend(new LoopWaitSuspension(
            $this->loop,
            fn(\Closure $wake): int => $this->loop->onReadable(
                $stream,
                static function (mixed $readyStream, int $id) use ($wake): void {
                    unset($readyStream, $id);
                    $wake();
                },
            ),
        )) !== null) {
            throw new LogicException('Loop-backed coroutine resumed with an unexpected payload.');
        }
    }

    /**
     * Suspend until any registered stream becomes ready or the fallback deadline expires.
     * @param list<resource> $read
     * @param list<resource> $write
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function suspendStreams(array $read, array $write, float $seconds): void
    {
        $this->requireCurrentTask();
        if (count($read) + count($write) > 8 || !is_finite($seconds) || $seconds <= 0.0) {
            throw new \InvalidArgumentException('Stream wait requires at most eight watchers and a finite positive timeout.');
        }
        if (Fiber::suspend(LoopWaitSuspension::forStreams($this->loop, $read, $write, $seconds)) !== null) {
            throw new LogicException('Loop-backed coroutine resumed with an unexpected payload.');
        }
    }

    /**
     * Scheduler wakeups are required to resume without a payload.
     *
     * @param resource $stream
     * @throws \LogicException
     */
    public function suspendWritable(mixed $stream): void
    {
        $this->requireCurrentTask();
        if (Fiber::suspend(new LoopWaitSuspension(
            $this->loop,
            fn(\Closure $wake): int => $this->loop->onWritable(
                $stream,
                static function (mixed $readyStream, int $id) use ($wake): void {
                    unset($readyStream, $id);
                    $wake();
                },
            ),
        )) !== null) {
            throw new LogicException('Loop-backed coroutine resumed with an unexpected payload.');
        }
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function taskLocal(TaskLocal $key): mixed
    {
        return $this->requireCurrentTask()->taskLocalState()->get($key);
    }

    /**
     * Cooperatively yield the current task back to the scheduler.
     * Scheduler wakeups are required to resume without a payload.
     * @throws \LogicException
     */
    public function yieldNow(): void
    {
        $this->requireCurrentTask();
        if (Fiber::suspend($this) !== null) {
            throw new LogicException('Cooperative yield resumed with an unexpected payload.');
        }
    }

    private function cancelAll(CancellationReason $reason): void
    {
        foreach ($this->tasks as $task) {
            $task->cancel($reason);
        }
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     */
    private function dispatch(ReadyItem $item): void
    {
        $task = $item->task;
        $this->currentTask = $task;
        if ($this->resumesTotal < PHP_INT_MAX) {
            ++$this->resumesTotal;
        }

        try {
            $signal = $task->dispatch($item);
        } finally {
            $this->currentTask = null;
        }

        if ($task->isComplete()) {
            $this->recordTerminal($task);

            return;
        }
        if ($signal === $this) {
            $this->resume($task);

            return;
        }
        if (!$signal instanceof Suspension) {
            $this->resumeException(
                $task,
                new InvalidSuspensionException('Coroutine task suspended outside Runwire scheduler primitives.'),
            );

            return;
        }

        try {
            $signal->arm($this, $task);
        } catch (Throwable $error) {
            $this->resumeException($task, $error);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     * @throws \LogicException
     */
    private function drain(): void
    {
        $this->drainScheduled = false;
        if ($this->draining) {
            return;
        }

        $this->draining = true;

        try {
            $resumes = 0;
            while (!$this->ready->isEmpty() && $resumes < $this->policy->maxResumesPerTick) {
                $this->dispatch($this->ready->dequeue());
                ++$resumes;
            }
        } finally {
            $this->draining = false;
        }

        if (!$this->ready->isEmpty()) {
            $this->scheduleDrain();
        }
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     */
    private function enqueueResume(
        Task $task,
        mixed $value,
        ?Throwable $error,
        bool $ignoreCancellation,
    ): bool {
        if ($task->isComplete()) {
            return false;
        }
        if (!$task->markRunnable()) {
            return false;
        }

        $enqueued = $this->ready->enqueue($task, $value, $error, $ignoreCancellation);
        if ($enqueued) {
            $this->readyQueueMaxDepth = max($this->readyQueueMaxDepth, $this->ready->count());
        }
        if ($enqueued && !$this->draining) {
            $this->scheduleDrain();
        }

        return $enqueued;
    }

    private function recordTerminal(Task $task): void
    {
        match ($task->state()) {
            TaskState::CANCELLED => ++$this->cancelledTotal,
            TaskState::COMPLETED => ++$this->completedTotal,
            TaskState::FAILED => ++$this->failedTotal,
            default => null,
        };
        unset($this->tasks[$task->id()]);
        if ($this->driving && $this->tasks === [] && $this->retiringSuspensions !== []) {
            $this->loop->stop();
        }
    }

    /**
     * @throws \LogicException
     */
    private function requireCurrentTask(): Task
    {
        if ($this->currentTask === null || Fiber::getCurrent() === null) {
            throw new LogicException('Coroutine suspension requires an active Runwire task.');
        }

        return $this->currentTask;
    }

    /** Preserve committed queue ownership; explicit admission/recovery reports native failure. */
    private function scheduleDrain(): ?Throwable
    {
        if ($this->drainScheduled) {
            return null;
        }

        $wake = function (int $id): void {
            unset($id);
            $this->drain();
        };

        try {
            $this->loop->defer($wake);
        } catch (Throwable $error) {
            // An initial admission has no committed work and must fail atomically.
            if ($this->ready->isEmpty()) {
                return $error;
            }

            try {
                $this->loop->delay(0.001, $wake);
            } catch (Throwable) {
                // The bounded ready queue still owns every committed resumption.
                return $error;
            }
        }
        $this->drainScheduled = true;

        return null;
    }
}
