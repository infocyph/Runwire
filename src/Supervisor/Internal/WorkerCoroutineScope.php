<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Closure;
use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Coroutine\CoroutineDiagnosticsSnapshot;
use Infocyph\Runwire\Coroutine\CoroutinePolicy;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Internal\FiberScheduler;
use Infocyph\Runwire\Coroutine\Task;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Owns background worker coroutines and coordinates their graceful shutdown.
 */
final class WorkerCoroutineScope
{
    /** @var Closure(): void */
    private readonly Closure $onFailure;

    private readonly FiberScheduler $scheduler;

    private readonly CoroutineScope $scope;

    private readonly CancellationSource $source;

    private int $activeTasks = 0;

    private bool $closed = false;

    private bool $drainExpired = false;

    private bool $draining = false;

    private ?int $graceTimer = null;

    /**
     * Create a background coroutine scope for one worker loop.
     *
     * @param callable(): void $onFailure
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly float $shutdownGraceSeconds,
        callable $onFailure,
        ?CoroutinePolicy $policy = null,
    ) {
        if (!is_finite($shutdownGraceSeconds) || $shutdownGraceSeconds <= 0.0) {
            throw new InvalidArgumentException('Worker coroutine shutdown grace must be finite and positive.');
        }

        $failure = Closure::fromCallable($onFailure);
        $this->onFailure = static function () use ($failure): void {
            $failure();
        };
        $this->scheduler = new FiberScheduler($loop, $policy ?? new CoroutinePolicy());
        $this->source = new CancellationSource();
        $this->scope = new CoroutineScope($this->scheduler, $this->source);
    }

    /**
     * Return the number of active background tasks.
     */
    public function activeTaskCount(): int
    {
        return $this->activeTasks;
    }

    /**
     * Cancel and close the background coroutine scope immediately.
     * @throws \Throwable
     */
    public function close(): void
    {
        if ($this->closed && $this->graceTimer === null) {
            return;
        }

        $this->closed = true;
        $this->draining = true;
        $failure = ShutdownCoordinator::cleanup(
            null,
            $this->cancelGraceTimer(...),
            function (): void {
                $this->source->cancel(CancellationReason::WORKER_SHUTDOWN);
            },
            $this->scope->close(...),
        );
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Return scheduler diagnostics for background coroutine work.
     */
    public function diagnostics(): CoroutineDiagnosticsSnapshot
    {
        return $this->scheduler->diagnostics(
            backgroundScopesActive: $this->closed ? 0 : 1,
            backgroundTasksActive: $this->activeTasks,
        );
    }

    /**
     * Begin graceful background-task draining and enforce the shutdown grace period.
     * @throws \Throwable
     */
    public function drain(): void
    {
        if ($this->closed || $this->draining) {
            return;
        }

        $this->draining = true;
        $this->source->cancel(CancellationReason::WORKER_SHUTDOWN);
        if ($this->activeTasks === 0) {
            $this->loop->stop();

            return;
        }

        try {
            $this->graceTimer = $this->loop->delay(
                $this->shutdownGraceSeconds,
                function (int $timer): void {
                    if ($this->graceTimer !== $timer) {
                        return;
                    }

                    $this->graceTimer = null;
                    $this->drainExpired = $this->activeTasks > 0;
                    $this->loop->stop();
                },
            );
        } catch (Throwable $error) {
            $this->drainExpired = $this->activeTasks > 0;
            ShutdownCoordinator::cleanup($error, $this->loop->stop(...));

            throw $error;
        }
    }

    /**
     * Determine whether the graceful background-task drain timed out.
     */
    public function drainExpired(): bool
    {
        return $this->drainExpired;
    }

    /**
     * Determine whether this scope is attached to the supplied event loop.
     */
    public function ownsLoop(LoopInterface $loop): bool
    {
        return $this->loop === $loop;
    }

    /**
     * @param callable(CoroutineScope): mixed $callback
     * @throws \LogicException
     * @throws \Throwable
     */
    public function spawn(callable $callback): Task
    {
        if ($this->closed) {
            throw new LogicException('Worker coroutine scope is already closed.');
        }
        if ($this->draining) {
            throw new LogicException('Worker is draining and cannot spawn background coroutine work.');
        }

        $closure = Closure::fromCallable($callback);
        ++$this->activeTasks;

        try {
            return $this->scope->spawn(function () use ($closure): mixed {
                try {
                    return $closure($this->scope);
                } catch (CancelledException $error) {
                    throw $error;
                } catch (Throwable $error) {
                    ($this->onFailure)();

                    throw $error;
                } finally {
                    $this->taskFinished();
                }
            });
        } catch (Throwable $error) {
            --$this->activeTasks;

            throw $error;
        }
    }

    private function cancelGraceTimer(): void
    {
        if ($this->graceTimer === null) {
            return;
        }

        $this->loop->cancel($this->graceTimer);
        $this->graceTimer = null;
    }

    /** @throws \Throwable */
    private function taskFinished(): void
    {
        if ($this->activeTasks > 0) {
            --$this->activeTasks;
        }
        if (!$this->draining || $this->activeTasks !== 0) {
            return;
        }

        $failure = ShutdownCoordinator::cleanup(null, $this->cancelGraceTimer(...), $this->loop->stop(...));
        if ($failure !== null) {
            throw $failure;
        }
    }
}
