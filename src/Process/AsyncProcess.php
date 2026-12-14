<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process;

use Closure;
use Infocyph\Runwire\Exception\ProcessException;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Process\Internal\ProcessInvocation;
use LogicException;
use Throwable;

/** A loop-owned native subprocess with explicit cancellation and result ownership. */
final class AsyncProcess
{
    private readonly int $ownerPid;

    private bool $advancing = false;

    /** @var (Closure(self): void)|null */
    private ?Closure $completed = null;

    private ?Throwable $failure = null;

    /** @var list<int> */
    private array $handles = [];

    private ?Throwable $retiringFailure = null;

    private bool $started = false;

    /** @internal @throws \LogicException */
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

    /** Request graceful cancellation on the owning loop. @throws \LogicException */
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
        }
    }

    /** Determine whether a result or failure has been published. @throws \LogicException */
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

    /** Return the terminal result or throw its stored failure. @throws \Throwable */
    public function result(): ProcessResult
    {
        $this->assertOwner();
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->result ?? throw new LogicException('Asynchronous process has not completed.');
    }

    /** @internal @throws \Throwable */
    public function start(): void
    {
        $this->assertOwner();
        if ($this->started || $this->isComplete()) {
            return;
        }
        $this->started = true;

        try {
            $this->handles = [$this->loop->defer($this->advance(...))];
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
        ReadinessRegistration::cancel($this->loop, $this->handles);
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
                $this->handles = [$this->loop->delay($delay, $this->advance(...))];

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
        $this->handles = $wait['micros'] === 0
            ? [$this->loop->defer($this->advance(...))]
            : ReadinessRegistration::register(
                $this->loop,
                $wait['read'],
                $wait['write'],
                $wait['micros'] / 1_000_000,
                $this->advance(...),
            );
    }

    /** @throws \Throwable */
    private function settle(?ProcessResult $result, ?Throwable $failure): void
    {
        $invocation = $this->invocation;
        ReadinessRegistration::cancel($this->loop, $this->handles);

        try {
            $invocation?->close($failure, false);
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        $this->invocation = null;
        $this->result = $result;
        $this->failure = $failure;
        $this->retiringFailure = null;
        $callback = $this->completed;
        $this->completed = null;
        $callback?->__invoke($this);
    }
}
