<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine;

use Closure;
use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Coroutine\Enum\TaskGroupFailureMode;
use Infocyph\Runwire\Coroutine\Enum\TaskState;
use Infocyph\Runwire\Coroutine\Exception\TaskGroupException;
use Infocyph\Runwire\Coroutine\Internal\FiberScheduler;
use Infocyph\Runwire\Coroutine\Internal\ScopeComposition;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use LogicException;
use OverflowException;
use Throwable;
use WeakReference;

/**
 * Owns structured child tasks, cancellation, synchronization, and task-local state.
 */
final class CoroutineScope
{
    /** @var array<int, Task> */
    private array $children = [];

    private bool $closed = false;

    /** @var array<int, Throwable> */
    private array $collectedFailures = [];

    /** @var array<int, int> */
    private array $failureChecks = [];

    private int $nextShutdownId = 1;

    private ?Throwable $primaryFailure = null;

    /** @var list<Throwable> */
    private array $secondaryFailures = [];

    /** @var WeakReference<self>|null */
    private ?WeakReference $selfReference = null;

    /** @var array<int, Closure(): void> */
    private array $shutdownCallbacks = [];

    /** @internal */
    public function __construct(
        private readonly FiberScheduler $scheduler,
        private readonly CancellationSource $source,
        private readonly TaskGroupFailureMode $failureMode = TaskGroupFailureMode::FAIL_FAST,
    ) {}

    /**
     * Validate scope and current task cancellation before acquiring external resources.
     * @internal
     * @throws \Throwable
     */
    public function assertActiveTask(): void
    {
        $this->assertOpen();
        $this->source->token()->throwIfCancelled();
        $this->scheduler->currentCancellation()->throwIfCancelled();
    }

    /**
     * Await borrowed futures in input order without taking cancellation ownership.
     *
     * @param array<int, Future> $futures
     * @return list<mixed>
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function awaitAll(array $futures): array
    {
        $this->assertOpen();

        return ScopeComposition::awaitAll($futures);
    }

    /**
     * Await the first settled borrowed future. Already settled inputs use list order.
     * The selected failure is thrown; other futures remain owned by their callers.
     *
     * @param array<int, Future> $futures
     * @return array{index:int,value:mixed}
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function awaitFirst(array $futures): array
    {
        $this->assertOpen();

        return ScopeComposition::awaitFirst($this, $futures);
    }

    /**
     * Creates a reusable barrier bound to this scope's scheduler.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function barrier(int $parties): Barrier
    {
        $this->assertOpen();

        return new Barrier($this->scheduler, $parties, $this->scheduler->maxWaitersPerPrimitive());
    }

    /** @internal */
    public function cancelChildren(CancellationReason $reason): void
    {
        foreach ($this->children as $task) {
            if (!$task->isComplete()) {
                $task->cancel($reason);
            }
        }
    }

    /**
     * Returns the cancellation token shared by work owned by this scope.
     */
    public function cancellation(): CancellationToken
    {
        return $this->source->token();
    }

    /**
     * Creates a channel bound to this scope's scheduler.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function channel(int $capacity = 0): Channel
    {
        $this->assertOpen();

        return new Channel($this->scheduler, $capacity, $this->scheduler->maxWaitersPerPrimitive());
    }

    /**
     * @internal
     * @throws \Throwable
     */
    public function close(): void
    {
        if ($this->closed) {
            $failure = $this->cancelFailureChecks();
            if ($failure !== null) {
                throw $failure;
            }

            return;
        }

        $this->closed = true;
        $firstError = $this->cancelFailureChecks();
        $callbacks = $this->shutdownCallbacks;
        $this->shutdownCallbacks = [];

        try {
            foreach ($callbacks as $callback) {
                try {
                    $callback();
                } catch (Throwable $error) {
                    $firstError ??= $error;
                }
            }
        } finally {
            $this->children = [];
            $this->source->dispose();
        }

        if ($firstError !== null) {
            throw $firstError;
        }
    }

    /**
     * Creates a deferred result bound to this scope's scheduler.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function deferred(): Deferred
    {
        $this->assertOpen();

        return $this->scheduler->deferred();
    }

    /**
     * @template TResult
     * @return TResult
     * @internal
     * @param callable(self): TResult $callback
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     * @param-immediately-invoked-callable $callback
     */
    public function execute(callable $callback): mixed
    {
        $closure = $callback(...);
        $primary = null;

        try {
            $result = $closure($this);
            $this->cancellation()->throwIfCancelled();
            $this->join();

            return $result;
        } catch (Throwable $error) {
            $primary = $error;
            $this->joinAfterFailure($error);

            throw $error;
        } finally {
            $this->closeAfterExecution($primary);
        }
    }

    /** @return list<Throwable> */
    public function failures(): array
    {
        if ($this->failureMode === TaskGroupFailureMode::COLLECT_ALL) {
            $failures = $this->collectedFailures;
            ksort($failures);

            return array_values($failures);
        }
        if ($this->primaryFailure === null) {
            return [];
        }

        return [$this->primaryFailure, ...$this->secondaryFailures];
    }

    /**
     * @template TResult
     * @return TResult
     * @param callable(self): TResult $callback
     * @throws \LogicException
     * @throws \Throwable
     * @param-immediately-invoked-callable $callback
     */
    public function group(
        callable $callback,
        TaskGroupFailureMode $failureMode = TaskGroupFailureMode::FAIL_FAST,
        ?RequestDeadline $deadline = null,
    ): mixed {
        $this->assertActiveTask();
        $source = $this->source->childForCaller($this->scheduler->currentCancellation(), $deadline);
        $group = new self($this->scheduler, $source, $failureMode);
        $closure = $callback(...);

        try {
            $task = $this->spawnOwned(
                static fn() => $group->execute($closure),
                $source,
            );

            return self::awaitGroupTask($task);
        } finally {
            $group->close();
        }
    }

    /**
     * Reports whether the current task has a value for the given task-local key.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function hasLocal(TaskLocal $key): bool
    {
        $this->assertOpen();

        return $this->scheduler->hasTaskLocal($key);
    }

    /**
     * @internal
     * @throws \Infocyph\Runwire\Coroutine\Exception\TaskGroupException
     * @throws \Throwable
     */
    public function join(bool $propagateFailure = true, bool $cleanup = false): void
    {
        $tasks = $this->children;

        foreach ($tasks as $task) {
            $this->joinTask($task, $cleanup);
        }

        $this->children = [];
        $cleanupFailure = $this->cancelFailureChecks();
        $failures = $propagateFailure ? $this->failures() : [];
        if ($failures === []) {
            if ($cleanupFailure !== null) {
                throw $cleanupFailure;
            }

            return;
        }
        if ($cleanupFailure !== null) {
            $this->recordFailure($cleanupFailure);
        }
        if ($this->failureMode === TaskGroupFailureMode::COLLECT_ALL) {
            throw new TaskGroupException($failures);
        }

        throw $failures[0];
    }

    /**
     * Returns the current task-local value for the given key.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function local(TaskLocal $key): mixed
    {
        $this->assertOpen();

        return $this->scheduler->taskLocal($key);
    }

    /** @internal Return the owning loop for bounded native resource cleanup. */
    public function loop(): LoopInterface
    {
        return $this->scheduler->loop();
    }

    /**
     * Map a bounded input list using structured, cooperatively scheduled workers.
     * Results follow input order; any failed worker cancels and joins siblings.
     *
     * @template TValue
     * @template TResult
     * @param array<int, TValue> $values
     * @param callable(TValue): TResult $callback
     * @return list<TResult>
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function map(array $values, callable $callback, int $concurrency = 8): array
    {
        $this->assertOpen();

        return ScopeComposition::map($this, $values, $callback, $concurrency);
    }

    /**
     * Creates a mutex bound to this scope's scheduler.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function mutex(): Mutex
    {
        $this->assertOpen();

        return new Mutex($this->scheduler, $this->scheduler->maxWaitersPerPrimitive());
    }

    /**
     * Run a bounded list of callbacks and return or throw the first settled outcome.
     * Losing tasks are cancelled and joined before this method returns.
     *
     * @template TResult
     * @param array<int, callable(): TResult> $callbacks
     * @return TResult
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function race(array $callbacks): mixed
    {
        $this->assertOpen();

        return ScopeComposition::race($this, $callbacks);
    }

    /**
     * Register an owned-resource cleanup that runs when this scope closes.
     * The returned handle can be released only after an explicit ownership handoff.
     *
     * @internal
     * @param Closure():void $callback
     * @throws \OverflowException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function registerShutdown(Closure $callback): int
    {
        $this->assertOpen();
        if ($this->nextShutdownId === PHP_INT_MAX) {
            throw new OverflowException('Coroutine scope shutdown handle space is exhausted.');
        }

        $id = $this->nextShutdownId++;
        $this->shutdownCallbacks[$id] = $callback;

        return $id;
    }

    /**
     * Removes the current task-local value for the given key.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function removeLocal(TaskLocal $key): bool
    {
        $this->assertOpen();

        return $this->scheduler->removeTaskLocal($key);
    }

    /** @return list<Throwable> */
    public function secondaryFailures(): array
    {
        return $this->secondaryFailures;
    }

    /**
     * Commit the first ready channel case. A case containing a send key sends
     * its value (including null); otherwise it receives. Already-ready cases
     * use list order. Losing registrations are removed before returning.
     *
     * @param array<array-key, mixed> $cases
     * @return array{index:int,value:mixed}
     * @throws \Throwable
     */
    public function select(array $cases): array
    {
        $this->assertOpen();

        return ScopeComposition::selectChannels($this->scheduler, $cases);
    }

    /**
     * Creates a semaphore bound to this scope's scheduler.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function semaphore(int $permits): Semaphore
    {
        $this->assertOpen();

        return new Semaphore($this->scheduler, $permits, $this->scheduler->maxWaitersPerPrimitive());
    }

    /**
     * Sets the current task-local value for the given key.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function setLocal(TaskLocal $key, mixed $value): void
    {
        $this->assertOpen();
        $this->scheduler->setTaskLocal($key, $value);
    }

    /**
     * Suspends the current task for at least the requested duration.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function sleep(float $seconds): void
    {
        $this->assertOpen();
        $this->scheduler->sleep($seconds);
    }

    /**
     * Suspend bounded native cleanup even when the owning task is cancelled.
     * @internal
     * @throws \Throwable
     */
    public function sleepForCleanup(float $seconds): void
    {
        $this->assertOpen();
        $this->scheduler->currentTaskId();
        if (!is_finite($seconds) || $seconds <= 0.0 || $seconds > 0.01) {
            throw new \InvalidArgumentException('Cleanup waits must be finite, positive and at most 10 milliseconds.');
        }
        $deferred = $this->scheduler->deferred();
        $loop = $this->scheduler->loop();
        $timer = $loop->delay($seconds, static fn() => $deferred->resolve(null));

        try {
            $deferred->future()->awaitForCleanup();
        } finally {
            $loop->cancel($timer);
        }
    }

    /**
     * @template TResult
     * @return Task<TResult>
     * @param callable(): TResult $callback
     * @throws \LogicException
     * @throws \Throwable
     */
    public function spawn(callable $callback): Task
    {
        $this->assertOpen();

        return $this->spawnOwned($callback, $this->source->child());
    }

    /** @internal */
    public function unregisterShutdown(int $id): void
    {
        unset($this->shutdownCallbacks[$id]);
    }

    /**
     * Test loop identity for independently owned asynchronous resources.
     * @internal
     */
    public function usesLoop(LoopInterface $loop): bool
    {
        return $this->scheduler->loop() === $loop;
    }

    /**
     * @param resource $stream
     * @throws \LogicException
     * @throws \Throwable
     */
    public function waitReadable(mixed $stream): void
    {
        $this->assertOpen();
        $this->scheduler->suspendReadable($stream);
    }

    /**
     * Wait for any bounded stream readiness or the fallback timeout.
     * @internal
     * @param list<resource> $read
     * @param list<resource> $write
     * @throws \Throwable
     */
    public function waitStreams(array $read, array $write, float $seconds): void
    {
        $this->assertOpen();
        $this->scheduler->suspendStreams($read, $write, $seconds);
    }

    /**
     * @param resource $stream
     * @throws \LogicException
     * @throws \Throwable
     */
    public function waitWritable(mixed $stream): void
    {
        $this->assertOpen();
        $this->scheduler->suspendWritable($stream);
    }

    /**
     * @template TResult
     * @return TResult
     * @param callable(self): TResult $callback
     * @throws \LogicException
     * @throws \Throwable
     * @param-immediately-invoked-callable $callback
     */
    public function withDeadline(
        RequestDeadline $deadline,
        callable $callback,
        TaskGroupFailureMode $failureMode = TaskGroupFailureMode::FAIL_FAST,
    ): mixed {
        return $this->group($callback, $failureMode, $deadline);
    }

    /**
     * Cooperatively yields execution to other runnable tasks.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function yieldNow(): void
    {
        $this->assertOpen();
        $this->scheduler->yieldNow();
    }

    /**
     * @template TResult
     * @param Task<TResult> $task
     * @return TResult
     * @throws \Throwable
     */
    private static function awaitGroupTask(Task $task): mixed
    {
        try {
            return $task->await();
        } catch (Throwable $error) {
            if (!$task->isComplete()) {
                $task->cancel($error instanceof CancelledException ? $error->reason : CancellationReason::SCOPE_FAILED);

                try {
                    $task->awaitForCleanup();
                } catch (Throwable) {
                    // Preserve the original failure while joining cancelled work.
                }
            }

            throw $error;
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new LogicException('Coroutine scope is already closed.');
        }
        if ($this->failureMode === TaskGroupFailureMode::FAIL_FAST && $this->primaryFailure !== null) {
            throw $this->primaryFailure;
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function awaitTask(Task $task, bool $cleanup): void
    {
        if ($cleanup) {
            $task->awaitForCleanup();

            return;
        }

        $task->await();
    }

    private function cancelFailureCheck(int $taskId): void
    {
        $handle = $this->failureChecks[$taskId] ?? null;
        if ($handle === null) {
            return;
        }

        $this->scheduler->loop()->cancel($handle);
        unset($this->failureChecks[$taskId]);
    }

    private function cancelFailureChecks(): ?Throwable
    {
        $failure = null;
        foreach (array_keys($this->failureChecks) as $taskId) {
            try {
                $this->cancelFailureCheck($taskId);
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }

        return $failure;
    }

    private function cancelSiblings(int $failedTaskId): void
    {
        foreach ($this->children as $taskId => $task) {
            if ($taskId !== $failedTaskId && !$task->isComplete()) {
                $task->cancel(CancellationReason::SCOPE_FAILED);
            }
        }
    }

    /**
     * Preserve the original callback or child failure across scope shutdown.
     * @throws \Throwable
     */
    private function closeAfterExecution(?Throwable $primary): void
    {
        try {
            $this->close();
        } catch (Throwable $error) {
            if ($primary === null) {
                throw $error;
            }
            $this->recordFailure($primary);
            $this->recordFailure($error);
        }
    }

    private function handleDeferredFailure(Task $task): void
    {
        unset($this->failureChecks[$task->id()]);
        if ($this->closed || $task->observed()) {
            return;
        }
        if ($task->state() !== TaskState::FAILED) {
            return;
        }

        $error = $task->failure();
        if ($error === null) {
            return;
        }

        $this->recordFailure($error);
        $this->cancelSiblings($task->id());
        unset($this->children[$task->id()]);
    }

    /**
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    private function handleJoinedCancellation(CancelledException $error, bool $cleanup): void
    {
        if (!$cleanup && $this->cancellation()->isCancelled()) {
            throw $error;
        }
    }

    /**
     * @throws \Throwable
     */
    private function handleJoinedFailure(Task $task, Throwable $error, bool $cleanup): void
    {
        if ($task->state() !== TaskState::FAILED) {
            if (!$cleanup) {
                throw $error;
            }

            return;
        }
        if ($this->failureMode === TaskGroupFailureMode::COLLECT_ALL) {
            $this->recordCollectAllFailure($task->id(), $error);

            return;
        }

        $this->recordFailure($error);
        $this->cancelSiblings($task->id());
    }

    /** Cancel and join children without replacing the original failure. */
    private function joinAfterFailure(Throwable $primary): void
    {
        $reason = $primary instanceof CancelledException
            ? $primary->reason
            : CancellationReason::SCOPE_FAILED;
        $this->cancelChildren($reason);

        try {
            $this->join(false, true);
        } catch (Throwable $error) {
            $this->recordFailure($primary);
            $this->recordFailure($error);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    private function joinTask(Task $task, bool $cleanup): void
    {
        if ($task->isComplete() && $task->observed()) {
            unset($this->children[$task->id()]);

            return;
        }

        try {
            $this->awaitTask($task, $cleanup);
        } catch (CancelledException $error) {
            $this->handleJoinedCancellation($error, $cleanup);
        } catch (Throwable $error) {
            $this->handleJoinedFailure($task, $error, $cleanup);
        }

        unset($this->children[$task->id()]);
    }

    private function onTaskChange(Task $task): void
    {
        if (!$task->isComplete()) {
            return;
        }
        if ($task->observed()) {
            $this->cancelFailureCheck($task->id());
            unset($this->children[$task->id()]);

            return;
        }
        if ($task->state() !== TaskState::FAILED) {
            unset($this->children[$task->id()]);

            return;
        }

        $error = $task->failure();
        if ($error === null || $this->closed) {
            return;
        }
        if ($this->failureMode === TaskGroupFailureMode::COLLECT_ALL) {
            $this->recordCollectAllFailure($task->id(), $error);
            unset($this->children[$task->id()]);

            return;
        }
        if (isset($this->failureChecks[$task->id()])) {
            return;
        }

        $this->scheduleFailureCheck($task);
    }

    private function recordCollectAllFailure(int $taskId, Throwable $error): void
    {
        $this->collectedFailures[$taskId] = $error;
    }

    private function recordFailure(Throwable $error): void
    {
        if ($this->primaryFailure === null) {
            $this->primaryFailure = $error;

            return;
        }
        if ($this->primaryFailure === $error) {
            return;
        }

        foreach ($this->secondaryFailures as $secondary) {
            if ($secondary === $error) {
                return;
            }
        }

        $this->secondaryFailures[] = $error;
    }

    private function scheduleFailureCheck(Task $task): void
    {
        try {
            $this->failureChecks[$task->id()] = $this->scheduler->loop()->defer(
                function (int $id) use ($task): void {
                    unset($id);
                    $this->handleDeferredFailure($task);
                },
            );
        } catch (Throwable) {
            // A rejected defer must not erase the original unobserved failure.
            $this->handleDeferredFailure($task);
        }
    }

    /**
     * @template TResult
     * @return Task<TResult>
     * @param callable(): TResult $callback
     * @throws \Throwable
     */
    private function spawnOwned(callable $callback, CancellationSource $source): Task
    {
        $owner = $this->selfReference ??= WeakReference::create($this);

        try {
            $task = $this->scheduler->spawn(
                $callback,
                $source,
                static function (Task $task) use ($owner): void {
                    $owner->get()?->onTaskChange($task);
                },
            );
        } catch (Throwable $error) {
            $source->dispose();

            throw $error;
        }

        $this->children[$task->id()] = $task;

        return $task;
    }
}
