<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Internal;

use Closure;
use Infocyph\Runwire\Coroutine\Task;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;

/** @internal */
final readonly class LoopWaitSuspension implements Suspension
{
    /** @var Closure(Closure(): void, Closure(int): void): (int|list<int>) */
    private Closure $register;

    /** @param callable(Closure(): void, Closure(int): void): (int|list<int>) $register */
    public function __construct(
        private LoopInterface $loop,
        callable $register,
    ) {
        $this->register = $register(...);
    }

    /**
     * Register a bounded set of readiness watchers and a fallback deadline as one suspension.
     * @param list<resource> $read
     * @param list<resource> $write
     */
    public static function forStreams(LoopInterface $loop, array $read, array $write, float $seconds): self
    {
        return new self(
            $loop,
            static fn(Closure $wake, Closure $own): int => ReadinessRegistration::register($loop, $read, $write, $seconds, $wake, $own),
        );
    }

    /**
     * Arm the loop-backed suspension for the supplied task.
     * @throws \Throwable
     */
    #[\Override]
    public function arm(FiberScheduler $scheduler, Task $task): void
    {
        $scheduler->assertRetired();
        $state = new SuspensionState();
        $state->setWake(static function (?Throwable $error) use ($state, $scheduler, $task): void {
            if (!$state->beginSettlement()) {
                return;
            }

            $cleanup = $scheduler->retireSuspension($state);
            $failure = $error ?? $cleanup;
            $failure === null
                ? $scheduler->resume($task)
                : $scheduler->resumeException($task, $failure);
        });
        $cancellation = new CancellationWait($this->loop, $task->cancellation(), $state->signal(...));
        $state->setCancellation($cancellation);

        try {
            $cancellation->start();
            if (!$state->signalled()) {
                $registered = ($this->register)(static fn() => $state->signal(), $state->addLoopHandle(...));
                foreach (is_int($registered) ? [$registered] : $registered as $handle) {
                    $state->addLoopHandle($handle);
                }
            }
        } catch (Throwable $error) {
            $state->beginSettlement();
            $scheduler->retireSuspension($state);

            throw $error;
        }

        $state->activate();
    }
}
