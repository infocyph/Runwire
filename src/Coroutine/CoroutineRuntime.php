<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine;

use Closure;
use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Coroutine\Internal\FiberScheduler;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\RequestContext;
use LogicException;

/**
 * Runs structured coroutine scopes on a single scheduler and event loop.
 */
final class CoroutineRuntime
{
    private readonly CoroutinePolicy $policy;

    private readonly FiberScheduler $scheduler;

    private int $attachedRequestScopes = 0;

    private bool $requestRunning = false;

    private bool $running = false;

    /**
     * Creates a coroutine runtime with optional loop and scheduler policy overrides.
     */
    public function __construct(
        ?LoopInterface $loop = null,
        ?CoroutinePolicy $policy = null,
    ) {
        $this->policy = $policy ?? new CoroutinePolicy();
        $this->scheduler = new FiberScheduler(
            $loop ?? new SelectLoop(),
            $this->policy,
        );
    }

    /** @internal */
    public function activeTaskCount(): int
    {
        return $this->scheduler->activeTaskCount();
    }

    /**
     * Attach one request scope to the existing scheduler without driving its loop.
     *
     * @template TResult
     * @return Task<TResult>
     * @param callable(CoroutineScope): TResult $callback
     * @param callable(Task<TResult>): void|null $completed
     * @throws \LogicException
     * @throws \Throwable
     */
    public function attachRequest(RequestContext $context, callable $callback, ?callable $completed = null): Task
    {
        if ($this->running) {
            throw new LogicException('Attached request scopes cannot start while standalone coroutine execution owns the loop.');
        }
        if ($context->completed()) {
            throw new LogicException('Completed request context cannot own coroutine work.');
        }

        $context->cancellation->throwIfCancelled();
        $source = CancellationSource::linked($context->cancellation, $context->deadline());
        $scope = new CoroutineScope($this->scheduler, $source);
        $closure = Closure::fromCallable($callback);
        $completion = $completed === null ? null : Closure::fromCallable($completed);
        $closed = false;
        ++$this->attachedRequestScopes;
        $settle = function (Task $task) use ($scope, $completion, &$closed): void {
            $closed = true;

            try {
                $scope->close();
            } finally {
                --$this->attachedRequestScopes;
                $completion?->__invoke($task);
            }
        };

        try {
            return $this->scheduler->spawn(
                static fn() => $scope->execute($closure),
                $source,
                static function (Task $task) use (&$settle): void {
                    if (!$task->isComplete() || $settle === null) {
                        return;
                    }
                    $notify = $settle;
                    $settle = null;
                    $notify($task);
                },
            );
        } catch (\Throwable $error) {
            if (!$closed) {
                try {
                    $scope->close();
                } finally {
                    --$this->attachedRequestScopes;
                }
            }

            throw $error;
        }
    }

    /**
     * Returns a snapshot of the current coroutine runtime diagnostics.
     */
    public function diagnostics(): CoroutineDiagnosticsSnapshot
    {
        return $this->scheduler->diagnostics(
            rootScopesActive: $this->running ? 1 : 0,
            requestScopesActive: ($this->requestRunning ? 1 : 0) + $this->attachedRequestScopes,
        );
    }

    /**
     * Retry an explicitly failed native wake without driving the owning reactor.
     * @throws \Throwable
     */
    public function recoverPendingWork(): void
    {
        $this->scheduler->recoverPendingWork();
    }

    /**
     * @template TResult
     * @return TResult
     * @param callable(CoroutineScope): TResult $callback
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     * @throws \OverflowException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException
     * @throws \Throwable
     * @param-immediately-invoked-callable $callback
     */
    public function run(callable $callback): mixed
    {
        return $this->execute(new CancellationSource(), $callback);
    }

    /**
     * @template TResult
     * @return TResult
     * @param callable(CoroutineScope): TResult $callback
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     * @throws \OverflowException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     * @param-immediately-invoked-callable $callback
     */
    public function runRequest(RequestContext $context, callable $callback): mixed
    {
        if ($context->completed()) {
            throw new LogicException('Completed request context cannot own coroutine work.');
        }

        $context->cancellation->throwIfCancelled();
        $this->requestRunning = true;

        try {
            return $this->execute(
                CancellationSource::linked($context->cancellation, $context->deadline()),
                $callback,
            );
        } finally {
            $this->requestRunning = false;
        }
    }

    /**
     * Create a runtime using the same scheduler policy on an externally owned loop.
     */
    public function withLoop(LoopInterface $loop): self
    {
        return new self($loop, $this->policy);
    }

    /**
     * @template TResult
     * @return TResult
     * @param callable(CoroutineScope): TResult $callback
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     * @throws \OverflowException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException
     * @throws \Throwable
     * @param-immediately-invoked-callable $callback
     */
    private function execute(CancellationSource $source, callable $callback): mixed
    {
        if ($this->running || $this->attachedRequestScopes > 0) {
            $source->dispose();

            throw new LogicException(
                $this->running
                    ? 'Nested CoroutineRuntime::run() cannot start a second event loop; use the active scope.'
                    : 'Standalone coroutine execution cannot drive a loop with attached request scopes.',
            );
        }

        $this->running = true;
        $scope = new CoroutineScope($this->scheduler, $source);
        $closure = Closure::fromCallable($callback);

        try {
            $root = $this->scheduler->spawn(
                static fn() => $scope->execute($closure),
                $source,
            );
            $this->scheduler->drive();

            $result = $root->result();
            $this->scheduler->assertRetired();

            return $result;
        } finally {
            $scope->close();
            $this->running = false;
        }
    }
}
