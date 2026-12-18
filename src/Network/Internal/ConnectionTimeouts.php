<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Throwable;
use WeakMap;

/**
 * Manages idle and lifetime timers for a network connection.
 */
final class ConnectionTimeouts
{
    /** @var WeakMap<LoopInterface, list<int>>|null */
    private static ?WeakMap $failedAdmissions = null;

    private bool $cancelled = false;

    private ?int $idleTimer = null;

    private float $lastActivityAt;

    private ?int $lifetimeTimer = null;

    /** @var (Closure(CloseReason): void)|null */
    private ?Closure $onTimeout;

    /**
     * @param callable(CloseReason): void $onTimeout
     * @throws \Throwable
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly ?float $idleTimeoutSeconds,
        ?float $lifetimeTimeoutSeconds,
        callable $onTimeout,
    ) {
        self::recoverFailedAdmissions($loop);
        $timeoutClosure = Closure::fromCallable($onTimeout);
        $this->onTimeout = $timeoutClosure;
        $this->lastActivityAt = $loop->now();

        try {
            $this->armIdle($idleTimeoutSeconds);
            $this->armLifetime($lifetimeTimeoutSeconds);
        } catch (Throwable $error) {
            $this->retireFailedAdmission();

            throw $error;
        }
    }

    /**
     * Recover failed construction handles without retaining a failed connection.
     * @throws \Throwable
     */
    public static function recoverFailedAdmissions(LoopInterface $loop): void
    {
        $retirements = self::$failedAdmissions;
        if ($retirements === null) {
            return;
        }
        $pending = $retirements[$loop] ?? [];
        if ($pending === []) {
            return;
        }
        $failure = ReadinessRegistration::cancel($loop, $pending);
        if ($pending === []) {
            unset($retirements[$loop]);
        } else {
            $retirements[$loop] = $pending;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Cancels all active connection timeout timers.
     * @throws \Throwable
     */
    public function cancel(): void
    {
        $this->cancelled = true;
        $this->onTimeout = null;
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
     * Transfer only rejected handles to the loop-scoped failed-admission owner.
     * New connection admission is fenced until recovery, preventing growth.
     */
    public function retireFailedAdmission(): void
    {
        $this->cancelled = true;
        $this->onTimeout = null;
        $pending = [];
        if ($this->idleTimer !== null) {
            $pending[] = $this->idleTimer;
        }
        if ($this->lifetimeTimer !== null) {
            $pending[] = $this->lifetimeTimer;
        }
        $this->idleTimer = $this->lifetimeTimer = null;
        ReadinessRegistration::cancel($this->loop, $pending);
        if ($pending !== []) {
            ReadinessRegistration::cancel($this->loop, $pending);
        }
        if ($pending !== []) {
            self::$failedAdmissions ??= new WeakMap();
            self::$failedAdmissions[$this->loop] = $pending;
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
                $this->onTimeout?->__invoke(CloseReason::IDLE_TIMEOUT);

                return;
            }

            try {
                $this->armIdle($remaining);
            } catch (Throwable $error) {
                $this->failRearm($error);
            }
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
                $this->onTimeout?->__invoke(CloseReason::LIFETIME_TIMEOUT);
            }
        });
    }

    /** @throws \Throwable */
    private function failRearm(Throwable $error): never
    {
        $notify = $this->onTimeout;
        $this->onTimeout = null;
        $this->cancelled = true;
        ConnectionCallbackDispatcher::retire($error, static function () use ($notify): void {
            $notify?->__invoke(CloseReason::LOCAL_ABORT);
        });

        throw $error;
    }
}
