<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Internal;

use Infocyph\Runwire\Coroutine\Future;
use Infocyph\Runwire\Coroutine\Task;
use Throwable;

/** @internal */
final readonly class FutureSuspension implements Suspension
{
    /**
     * Create a suspension waiting on a future.
     */
    public function __construct(
        private Future $future,
        private bool $cancellable = true,
        private bool $ignoreCancellationOnCompletion = false,
    ) {}

    /**
     * Arm the future suspension for the supplied task.
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     * @throws \OverflowException
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function arm(FiberScheduler $scheduler, Task $task): void
    {
        if ($this->future->isComplete()) {
            $this->resumeFromFuture($scheduler, $task);

            return;
        }

        if ($this->cancellable && $task->cancellation()->deadline()->monotonicNanoseconds !== null) {
            $scheduler->assertRetired();
        }

        $state = new SuspensionState();
        $finishFuture = function () use ($state, $scheduler, $task): void {
            if (!$this->settle($state)) {
                return;
            }
            $cleanup = $scheduler->retireSuspension($state);
            $this->resumeFromFuture($scheduler, $task, $cleanup);
        };

        if ($this->cancellable) {
            $this->startCancellation($scheduler, $task, $state);
            if ($state->isSettled()) {
                return;
            }
        }

        try {
            $waiterId = $this->future->subscribe($finishFuture);
        } catch (Throwable $error) {
            $this->settle($state);
            $scheduler->retireSuspension($state);

            throw $error;
        }
        $state->setHandle($waiterId);
        if ($waiterId === null) {
            $finishFuture();
        }
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     */
    private function resumeFromFuture(FiberScheduler $scheduler, Task $task, ?Throwable $cleanup = null): void
    {
        $ignoreCancellation = !$this->cancellable || $this->ignoreCancellationOnCompletion;

        try {
            $value = $this->future->result();
            if ($cleanup !== null && !$ignoreCancellation) {
                throw $cleanup;
            }
            $scheduler->resume($task, $value, $ignoreCancellation);
        } catch (Throwable $error) {
            $scheduler->resumeException($task, $error, $ignoreCancellation);
        }
    }

    private function settle(SuspensionState $state): bool
    {
        if (!$state->beginSettlement()) {
            return false;
        }
        $waiterId = $state->takeHandle();
        if ($waiterId !== null) {
            $this->future->unsubscribe($waiterId);
        }

        return true;
    }

    /**
     * Register cancellation and retire partial observation on admission failure.
     * @throws \Throwable
     */
    private function startCancellation(FiberScheduler $scheduler, Task $task, SuspensionState $state): void
    {
        $cancellation = new CancellationWait(
            $scheduler->loop(),
            $task->cancellation(),
            function (Throwable $error) use ($state, $scheduler, $task): void {
                if (!$this->settle($state)) {
                    return;
                }
                $scheduler->retireSuspension($state);
                $scheduler->resumeException($task, $error);
            },
        );
        $state->setCancellation($cancellation);

        try {
            $cancellation->start();
        } catch (Throwable $error) {
            $this->settle($state);
            $scheduler->retireSuspension($state);

            throw $error;
        }
    }
}
