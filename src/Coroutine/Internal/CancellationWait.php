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
    private bool $closed = false;

    private ?int $deadlineTimer = null;

    /** @var Closure(CancelledException): void|null */
    private ?Closure $onCancelled;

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
     * Release the cancellation subscription and retry any unresolved deadline timer.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->closed = true;
        $this->onCancelled = null;
        $this->subscription?->unsubscribe();
        $this->subscription = null;
        $this->retireDeadlineTimer();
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
            $subscription = $this->token->onCancel(function (CancellationToken $token): void {
                if ($this->closed) {
                    return;
                }

                $reason = $token->reason() ?? CancellationReason::HOST_CANCELLED;
                $error = new CancelledException($reason);
                $callback = $this->onCancelled;

                try {
                    $this->close();
                } finally {
                    $callback?->__invoke($error);
                }
            });
            if ($this->isClosed()) {
                $subscription->unsubscribe();

                return;
            }
            $this->subscription = $subscription;
            if (!$this->token->isCancelled()) {
                $this->scheduleDeadline();
            }
        } catch (Throwable $error) {
            try {
                $this->close();
            } finally {
                throw $error;
            }
        }
    }

    private function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Retry a rejected native cancellation once while retaining its handle on failure.
     * @throws \Throwable
     */
    private function retireDeadlineTimer(): void
    {
        $timer = $this->deadlineTimer;
        if ($timer === null) {
            return;
        }

        try {
            $this->loop->cancel($timer);
        } catch (Throwable $error) {
            try {
                $this->loop->cancel($timer);
            } catch (Throwable) {
                throw $error;
            }
        }
        $this->deadlineTimer = null;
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
