<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Throwable;

/**
 * Manages idle and lifetime timers for a network connection.
 */
final class ConnectionTimeouts
{
    /** @var Closure(CloseReason): void */
    private readonly Closure $onTimeout;

    private bool $cancelled = false;

    private ?int $idleTimer = null;

    private float $lastActivityAt;

    private ?int $lifetimeTimer = null;

    /** @param callable(CloseReason): void $onTimeout */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly ?float $idleTimeoutSeconds,
        ?float $lifetimeTimeoutSeconds,
        callable $onTimeout,
    ) {
        $timeoutClosure = Closure::fromCallable($onTimeout);
        $this->onTimeout = $timeoutClosure;
        $this->lastActivityAt = $loop->now();
        $this->armIdle($idleTimeoutSeconds);
        $this->armLifetime($lifetimeTimeoutSeconds);
    }

    /**
     * Cancels all active connection timeout timers.
     * @throws \Throwable
     */
    public function cancel(): void
    {
        $this->cancelled = true;
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            function (): void {
                if ($this->idleTimer !== null) {
                    $this->loop->cancel($this->idleTimer);
                    $this->idleTimer = null;
                }
            },
            function (): void {
                if ($this->lifetimeTimer !== null) {
                    $this->loop->cancel($this->lifetimeTimer);
                    $this->lifetimeTimer = null;
                }
            },
        );
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Records current loop time as the connection's latest activity.
     */
    public function touch(): void
    {
        $this->lastActivityAt = $this->loop->now();
    }

    private function armIdle(?float $delay): void
    {
        if ($delay === null) {
            return;
        }

        $this->idleTimer = $this->loop->delay($delay, function (): void {
            $this->idleTimer = null;
            if ($this->cancelled) {
                return;
            }
            $limit = $this->idleTimeoutSeconds;
            if ($limit === null) {
                return;
            }

            $remaining = $limit - ($this->loop->now() - $this->lastActivityAt);
            if ($remaining <= 0) {
                ($this->onTimeout)(CloseReason::IDLE_TIMEOUT);

                return;
            }

            $this->armIdle($remaining);
        });
    }

    private function armLifetime(?float $seconds): void
    {
        if ($seconds === null) {
            return;
        }

        $this->lifetimeTimer = $this->loop->delay($seconds, function (): void {
            $this->lifetimeTimer = null;
            if (!$this->cancelled) {
                ($this->onTimeout)(CloseReason::LIFETIME_TIMEOUT);
            }
        });
    }
}
