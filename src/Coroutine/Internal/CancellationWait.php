<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Internal;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Throwable;

/**
 * Coordinates cancellation and deadline wake-ups for a suspended coroutine.
 *
 * @internal
 */
final class CancellationWait
{
    /** @var (Closure(CancelledException): void)|null */
    private ?Closure $onCancelled;

    private bool $closed = false;

    private ?int $deadlineTimer = null;

    private bool $started = false;

    private ?CancellationSubscription $subscription = null;

    /** @param callable(CancelledException): void $onCancelled */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly CancellationToken $token,
        callable $onCancelled,
    ) {
        $this->onCancelled = Closure::fromCallable($onCancelled);
    }

    /**
     * Release the cancellation subscription and any pending deadline timer.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->onCancelled = null;
        $this->subscription?->unsubscribe();
        $this->subscription = null;
        if ($this->deadlineTimer !== null) {
            $this->loop->cancel($this->deadlineTimer);
            $this->deadlineTimer = null;
        }
    }

    /**
     * Begin observing cancellation and deadline expiry.
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function start(): void
    {
        if ($this->closed || $this->started) {
            return;
        }

        $this->started = true;

        try {
            $this->subscription = $this->token->onCancel(function (CancellationToken $token): void {
                if ($this->closed) {
                    return;
                }

                $reason = $token->reason() ?? CancellationReason::HOST_CANCELLED;
                $error = new CancelledException($reason);
                $callback = $this->onCancelled;
                $this->close();
                $callback?->__invoke($error);
            });
            if (!$this->isClosed() && !$this->token->isCancelled()) {
                $this->scheduleDeadline();
            }
        } catch (Throwable $error) {
            $this->close();

            throw $error;
        }
    }

    private function isClosed(): bool
    {
        return $this->closed;
    }

    private function scheduleDeadline(): void
    {
        $deadline = $this->token->deadline();
        if ($deadline->monotonicNanoseconds === null || $this->closed) {
            return;
        }

        $remaining = $deadline->remainingSeconds();
        if ($remaining === null) {
            return;
        }
        if ($remaining <= 0.0) {
            $this->token->isCancelled();

            return;
        }

        $this->deadlineTimer = $this->loop->delay($remaining, function (): void {
            $this->deadlineTimer = null;
            if ($this->closed) {
                return;
            }
            if (!$this->token->isCancelled()) {
                $this->scheduleDeadline();
            }
        });
    }
}
