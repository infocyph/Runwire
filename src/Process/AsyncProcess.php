<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process;

use Closure;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Deferred;
use Infocyph\Runwire\Exception\ProcessException;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Process\Internal\DetachedProcessReaper;
use Infocyph\Runwire\Process\Internal\ProcessInvocation;
use LogicException;
use Throwable;

/** A loop-owned native subprocess with explicit cancellation and result ownership. */
final class AsyncProcess
{
    private readonly int $ownerPid;

    private bool $advancing = false;

    private ?Deferred $awaiter = null;

    /** @var (Closure(self): void)|null */
    private ?Closure $completed = null;

    private ?Throwable $failure = null;

    /** @var list<int> */
    private array $handles = [];

    private ?Throwable $retiringFailure = null;

    private bool $started = false;

    private int $wakeGeneration = 0;

    /**
     * @internal
     * @throws \LogicException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private ?ProcessInvocation $invocation,
        private ?ProcessResult $result = null,
    ) {
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new LogicException('Unable to determine asynchronous process owner.');
        }
        $this->ownerPid = $pid;
    }

    /**
     * Wait in a coroutine on the owning loop without taking process ownership.
     * One pending waiter is supported; cancelling it does not cancel the process.
     * @throws \Throwable
     */
    public function await(CoroutineScope $scope): ProcessResult
    {
        $this->assertOwner();
        if (!$scope->usesLoop($this->loop)) {
            throw new LogicException('Asynchronous process requires its owning loop.');
        }
        if ($this->isComplete()) {
            return $this->result();
        }
        if ($this->awaiter !== null) {
            throw new LogicException('Asynchronous process supports at most one pending coroutine waiter.');
        }
        $deferred = $scope->deferred();
        $this->awaiter = $deferred;

        try {
            $deferred->future()->await();

            return $this->result();
        } finally {
            $this->awaiter = null;
        }
    }

    /**
     * Request graceful cancellation on the owning loop.
     * @throws \LogicException
     */
    public function cancel(): void
    {
        $this->assertOwner();
        $this->invocation?->cancel();
    }

    /**
     * Abandon a live invocation without waiting; force termination and retain detached ownership.
     * Prefer cancel() and drive the loop to completion when a terminal result is needed.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertOwner();
        if ($this->advancing) {
            throw new LogicException('Cannot close an asynchronous process from its active I/O callback; request cancellation instead.');
        }
        if (!$this->isComplete()) {
            $this->settle(null, $this->retiringFailure ?? new ProcessException('Asynchronous process was explicitly closed before completion.'));
        } elseif (($failure = ReadinessRegistration::cancel($this->loop, $this->handles)) !== null) {
            throw $failure;
        }
    }

    /**
     * Determine whether a result or failure has been published.
     * @throws \LogicException
     */
    public function isComplete(): bool
    {
        $this->assertOwner();

        return $this->invocation === null;
    }

    /**
     * Register one pending completion observer, or notify an already completed handle immediately.
     * @param callable(self): void $callback
     * @throws \Throwable
     */
    public function onComplete(callable $callback): void
    {
        $this->assertOwner();
        if ($this->completed !== null) {
            throw new LogicException('Asynchronous process already has a completion observer.');
        }
        if ($this->isComplete()) {
            $callback($this);

            return;
        }
        $this->completed = Closure::fromCallable($callback);
    }

    /**
     * Resize a live native terminal without introducing a separate process owner.
     * @throws \Throwable
     */
    public function resizeTerminal(int $rows, int $columns): void
    {
        $this->assertOwner();
        $invocation = $this->invocation ?? throw new LogicException('Native terminal is no longer live.');
        $invocation->resizeTerminal($rows, $columns);
    }

    /**
     * Return the terminal result or throw its stored failure.
     * @throws \Throwable
     */
    public function result(): ProcessResult
    {
        $this->assertOwner();
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->result ?? throw new LogicException('Asynchronous process has not completed.');
    }

    /**
     * Sample portable live invocation counters; null once terminal ownership is released.
     * @return array{elapsedSeconds:float,inputProducedBytes:int,stdoutBytes:int,stderrBytes:int,retainedOutputBytes:int,openPipes:int}|null
     * @throws \LogicException
     */
    public function sampleResources(): ?array
    {
        $this->assertOwner();

        return $this->invocation?->sampleResources();
    }

    /**
     * @internal
     * @throws \Throwable
     */
    public function start(): void
    {
        $this->assertOwner();
        if ($this->started || $this->isComplete()) {
            return;
        }
        $this->started = true;

        try {
            $this->handles = [$this->loop->defer($this->wakeCallback())];
        } catch (Throwable $error) {
            $this->settle(null, $error);

            throw $error;
        }
    }

    /** @throws \Throwable */
    private function advance(): void
    {
        $this->assertOwner();
        $invocation = $this->invocation;
        if ($invocation === null || $this->advancing) {
            return;
        }
        $cleanup = ReadinessRegistration::cancel($this->loop, $this->handles);
        if ($cleanup !== null) {
            $this->settle(null, $this->retiringFailure ?? $cleanup);

            return;
        }
        if ($this->retiringFailure !== null) {
            $this->pollRetirement($invocation, $this->retiringFailure);

            return;
        }
        $this->advancing = true;
        $result = null;
        $failure = null;

        try {
            $result = $invocation->advance();
            if ($result === null) {
                $this->schedule($invocation);
            }
        } catch (Throwable $error) {
            $failure = $error;
        } finally {
            $this->advancing = false;
        }
        if ($failure !== null) {
            $this->beginRetirement($invocation, $failure);
        } elseif ($result !== null) {
            $this->settle($result, null);
        }
    }

    /** @throws \LogicException */
    private function assertOwner(): void
    {
        if (getmypid() !== $this->ownerPid) {
            throw new LogicException('Asynchronous process cannot be used by a forked child.');
        }
    }

    /**
     * Keep ownership and defer terminal publication while force termination is settling.
     * @throws \Throwable
     */
    private function beginRetirement(ProcessInvocation $invocation, Throwable $failure): void
    {
        $this->retiringFailure = $failure;
        ++$this->wakeGeneration;
        if (ReadinessRegistration::cancel($this->loop, $this->handles) !== null) {
            $this->settle(null, $failure);

            return;
        }

        try {
            $invocation->beginRetirement();
        } catch (Throwable) {
            // A failing signal or pipe close must not replace the original failure.
        }
        $this->pollRetirement($invocation, $failure);
    }

    /** @throws \Throwable */
    private function pollRetirement(ProcessInvocation $invocation, Throwable $failure): void
    {
        try {
            $delay = $invocation->retirementDelay();
            if ($delay > 0.0) {
                $this->handles = [$this->loop->delay($delay, $this->wakeCallback())];

                return;
            }
        } catch (Throwable) {
            // If status or scheduling is unavailable, detach within the existing ownership bound.
        }
        $this->settle(null, $failure);
    }

    /** @throws \Throwable */
    private function schedule(ProcessInvocation $invocation): void
    {
        $wait = $invocation->readiness();
        if ($wait['micros'] === 0) {
            $this->handles[] = $this->loop->defer($this->wakeCallback());

            return;
        }

        $this->handles[] = ReadinessRegistration::register(
            $this->loop,
            $wait['read'],
            $wait['write'],
            $wait['micros'] / 1_000_000,
            $this->wakeCallback(),
            function (int $handle): void {
                $this->handles[] = $handle;
            },
        );
    }

    /** @throws \Throwable */
    private function settle(?ProcessResult $result, ?Throwable $failure): void
    {
        $invocation = $this->invocation;
        ++$this->wakeGeneration;
        $cleanup = ReadinessRegistration::cancel($this->loop, $this->handles);
        $failure ??= $cleanup;

        try {
            $invocation?->close($failure, false);
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        if ($failure !== null) {
            try {
                DetachedProcessReaper::schedule($this->loop);
            } catch (Throwable) {
                // The detached reaper retains process ownership; preserve the initiating failure.
            }
        }
        $this->invocation = null;
        $this->result = $result;
        $this->failure = $failure;
        $this->retiringFailure = null;
        $awaiter = $this->awaiter;
        $this->awaiter = null;
        $callback = $this->completed;
        $this->completed = null;

        try {
            $awaiter?->resolve(null);
        } finally {
            $callback?->__invoke($this);
        }
    }

    /** @return Closure(): void */
    private function wakeCallback(): Closure
    {
        $generation = ++$this->wakeGeneration;

        return function () use ($generation): void {
            if ($generation === $this->wakeGeneration) {
                $this->advance();
            }
        };
    }
}
