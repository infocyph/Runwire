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
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use LogicException;
use OverflowException;
use Throwable;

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

    /** @var array<int, Closure(): void> */
    private array $shutdownCallbacks = [];

    /** @internal */
    public function __construct(
        private readonly FiberScheduler $scheduler,
        private readonly CancellationSource $source,
        private readonly TaskGroupFailureMode $failureMode = TaskGroupFailureMode::FAIL_FAST,
    ) {}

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
        self::validateFutureList($futures);
        $results = [];
        foreach ($futures as $future) {
            $results[] = $future->await();
        }

        return $results;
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
        self::validateFutureList($futures);
        if ($futures === []) {
            throw new \InvalidArgumentException('Await-first requires at least one future.');
        }

        $selection = $this->deferred();
        $subscriptions = [];

        try {
            foreach ($futures as $index => $future) {
                $handle = $future->subscribe(static function () use ($selection, $index): void {
                    self::resolveIfPending($selection, $index);
                });
                if ($handle === null) {
                    self::resolveIfPending($selection, $index);

                    break;
                }
                $subscriptions[$index] = $handle;
            }
            $index = $selection->future()->await();
            if (!is_int($index) || !isset($futures[$index])) {
                throw new LogicException('Invalid future selection.');
            }

            return ['index' => $index, 'value' => $futures[$index]->result()];
        } finally {
            foreach ($subscriptions as $index => $handle) {
                $futures[$index]->unsubscribe($handle);
            }
        }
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
            return;
        }

        $this->closed = true;
        $this->cancelFailureChecks();
        $callbacks = $this->shutdownCallbacks;
        $this->shutdownCallbacks = [];
        $firstError = null;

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

        try {
            $result = $closure($this);
            $this->cancellation()->throwIfCancelled();
            $this->join();

            return $result;
        } catch (Throwable $error) {
            $reason = $error instanceof CancelledException
                ? $error->reason
                : CancellationReason::SCOPE_FAILED;
            $this->cancelChildren($reason);
            $this->join(false, true);

            throw $error;
        } finally {
            // Settle owned network resources while the scheduler still owns
            // the event loop, or idle stream watchers could keep it alive.
            $this->close();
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
        $this->assertOpen();
        $source = $this->source->child($deadline);
        $group = new self($this->scheduler, $source, $failureMode);
        $closure = $callback(...);

        try {
            $task = $this->spawnOwned(
                static fn() => $group->execute($closure),
                $source,
            );

            return $task->await();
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
        $this->cancelFailureChecks();

        if (!$propagateFailure) {
            return;
        }

        $failures = $this->failures();
        if ($failures === []) {
            return;
        }
        if ($this->failureMode === TaskGroupFailureMode::COLLECT_ALL) {
            throw new TaskGroupException($failures);
        }

        throw $this->primaryFailure ?? $failures[0];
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
        if (!array_is_list($values) || count($values) > 100_000 || $concurrency < 1 || $concurrency > 1_024) {
            throw new \InvalidArgumentException('Concurrent map requires a bounded list and concurrency between 1 and 1024.');
        }
        if ($values === []) {
            return [];
        }

        $operation = Closure::fromCallable($callback);

        return $this->group(static fn(self $scope): array => $scope->mapWorkers($values, $operation, $concurrency));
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
        if ($callbacks === [] || !array_is_list($callbacks) || count($callbacks) > 1_024) {
            throw new \InvalidArgumentException('Coroutine race requires 1 to 1024 callbacks.');
        }

        return $this->group(static function (self $scope) use ($callbacks): mixed {
            $winner = $scope->deferred();
            foreach ($callbacks as $callback) {
                $scope->spawn(static function () use ($winner, $callback): void {
                    if (!$winner->future()->isComplete()) {
                        self::settleRace($winner, $callback);
                    }
                });
            }

            try {
                return $winner->future()->await();
            } finally {
                $scope->cancelChildren(CancellationReason::HOST_CANCELLED);
            }
        });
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

    /** @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException */
    private static function rejectIfPending(Deferred $winner, Throwable $error): void
    {
        if (!$winner->future()->isComplete()) {
            $winner->reject($error);
        }
    }

    /** @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException */
    private static function resolveIfPending(Deferred $winner, mixed $value): void
    {
        if (!$winner->future()->isComplete()) {
            $winner->resolve($value);
        }
    }

    /**
     * @param callable(): mixed $callback
     * @throws \Throwable
     */
    private static function settleRace(Deferred $winner, callable $callback): void
    {
        try {
            $value = $callback();
        } catch (Throwable $error) {
            self::rejectIfPending($winner, $error);

            return;
        }
        self::resolveIfPending($winner, $value);
    }

    /**
     * @param array<int, Future> $futures
     * @throws \InvalidArgumentException
     */
    private static function validateFutureList(array $futures): void
    {
        if (!array_is_list($futures) || count($futures) > 1_024) {
            throw new \InvalidArgumentException('Future selection requires a list of at most 1024 futures.');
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

        unset($this->failureChecks[$taskId]);
        $this->scheduler->loop()->cancel($handle);
    }

    private function cancelFailureChecks(): void
    {
        $handles = $this->failureChecks;
        $this->failureChecks = [];

        foreach ($handles as $handle) {
            $this->scheduler->loop()->cancel($handle);
        }
    }

    private function cancelSiblings(int $failedTaskId): void
    {
        foreach ($this->children as $taskId => $task) {
            if ($taskId !== $failedTaskId && !$task->isComplete()) {
                $task->cancel(CancellationReason::SCOPE_FAILED);
            }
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

    /**
     * @template TValue
     * @template TResult
     * @param list<TValue> $values
     * @param Closure(TValue): TResult $operation
     * @return list<TResult>
     * @throws \Throwable
     */
    private function mapWorkers(array $values, Closure $operation, int $concurrency): array
    {
        $count = count($values);
        $next = 0;
        $results = [];
        $workers = [];
        for ($worker = 0; $worker < min($concurrency, $count); ++$worker) {
            $workers[] = $this->spawn(function () use ($values, $operation, $count, &$next, &$results): void {
                while ($next < $count) {
                    $index = $next++;
                    $results[$index] = $operation($values[$index]);
                    if ($next < $count) {
                        $this->yieldNow();
                    }
                }
            });
        }
        foreach ($workers as $task) {
            $task->await();
        }
        ksort($results);

        return array_values($results);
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
        try {
            $task = $this->scheduler->spawn(
                $callback,
                $source,
                function (Task $task): void {
                    $this->onTaskChange($task);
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
