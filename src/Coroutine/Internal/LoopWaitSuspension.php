<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Internal;

use Closure;
use Infocyph\Runwire\Coroutine\Task;
use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;

/** @internal */
final readonly class LoopWaitSuspension implements Suspension
{
    /** @var Closure(Closure(): void): (int|list<int>) */
    private Closure $register;

    /** @param callable(Closure(): void): (int|list<int>) $register */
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
        return new self($loop, static function (Closure $wake) use ($loop, $read, $write, $seconds): array {
            $handles = [];

            try {
                foreach ($read as $stream) {
                    $handles[] = $loop->onReadable($stream, $wake);
                }
                foreach ($write as $stream) {
                    $handles[] = $loop->onWritable($stream, $wake);
                }
                $handles[] = $loop->delay($seconds, $wake);
            } catch (Throwable $error) {
                self::cancelHandles($loop, $handles);

                throw $error;
            }

            return $handles;
        });
    }

    /**
     * Arm the loop-backed suspension for the supplied task.
     * @throws \Throwable
     */
    #[\Override]
    public function arm(FiberScheduler $scheduler, Task $task): void
    {
        $state = new SuspensionState();
        /** @var list<int> $handles */
        $handles = [];
        $finish = function (?Throwable $error = null) use ($state, $scheduler, $task, &$handles): void {
            if (!$state->beginSettlement()) {
                return;
            }

            self::cancelHandles($this->loop, $handles);
            $state->closeCancellation();
            $error === null
                ? $scheduler->resume($task)
                : $scheduler->resumeException($task, $error);
        };

        $cancellation = new CancellationWait(
            $this->loop,
            $task->cancellation(),
            static fn(Throwable $error) => $finish($error),
        );
        $state->setCancellation($cancellation);
        $cancellation->start();
        if ($state->isSettled()) {
            return;
        }

        try {
            $this->registerHandles($state, $handles, static fn() => $finish());
        } catch (Throwable $error) {
            $state->closeCancellation();

            throw $error;
        }
    }

    /** @param list<int> $handles */
    private static function cancelHandles(LoopInterface $loop, array &$handles): void
    {
        foreach ($handles as $handle) {
            $loop->cancel($handle);
        }
        $handles = [];
    }

    /**
     * Retain registration results unless a custom loop settled during registration.
     * @param list<int> $handles
     * @param Closure(): void $wake
     * @throws \Throwable
     */
    private function registerHandles(SuspensionState $state, array &$handles, Closure $wake): void
    {
        $registered = ($this->register)($wake);
        $handles = is_int($registered) ? [$registered] : $registered;
        if ($state->isSettled()) {
            self::cancelHandles($this->loop, $handles);
        }
    }
}
