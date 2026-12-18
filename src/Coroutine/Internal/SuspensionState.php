<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Internal;

use Closure;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;

/** @internal */
final class SuspensionState
{
    private bool $arming = true;

    private ?CancellationWait $cancellation = null;

    private ?int $handle = null;

    /** @var list<int> */
    private array $loopHandles = [];

    private bool $settled = false;

    private ?Throwable $signalError = null;

    private bool $signalled = false;

    /** @var Closure(?Throwable): void|null */
    private ?Closure $wake = null;

    /** Deliver a synchronous registration signal only after all handles are owned. */
    public function activate(): void
    {
        $this->arming = false;
        if ($this->signalled) {
            $error = $this->signalError;
            $this->signalError = null;
            $this->wake?->__invoke($error);
        }
    }

    /** Retain each successful native registration immediately. */
    public function addLoopHandle(int $handle): void
    {
        $this->loopHandles[] = $handle;
    }

    /** Revoke the wake consumer before attempting native retirement. */
    public function beginSettlement(): bool
    {
        if ($this->settled) {
            return false;
        }

        $this->settled = true;
        $this->wake = null;
        $this->signalError = null;

        return true;
    }

    /**
     * Close and release the attached cancellation observer.
     * @throws \Throwable
     */
    public function closeCancellation(): void
    {
        $this->cancellation?->close();
        $this->cancellation = null;
    }

    /** Return the current loop or waiter handle. */
    public function handle(): ?int
    {
        return $this->handle;
    }

    /** Determine whether this suspension has settled. */
    public function isSettled(): bool
    {
        return $this->settled;
    }

    /** Retire independent native registrations, preserving unresolved ownership. */
    public function retire(LoopInterface $loop): ?Throwable
    {
        $failure = ReadinessRegistration::cancel($loop, $this->loopHandles);

        try {
            $this->closeCancellation();
        } catch (Throwable $error) {
            $failure ??= $error;
        }

        return $failure;
    }

    /** Attach the cancellation observer for this suspension. */
    public function setCancellation(CancellationWait $cancellation): void
    {
        $this->cancellation = $cancellation;
    }

    /** Store the active future waiter handle. */
    public function setHandle(?int $handle): void
    {
        $this->handle = $handle;
    }

    /** @param Closure(?Throwable): void $wake */
    public function setWake(Closure $wake): void
    {
        $this->wake = $wake;
    }

    /** Record or deliver the first wake signal only. */
    public function signal(?Throwable $error = null): void
    {
        if ($this->settled || $this->signalled) {
            return;
        }

        $this->signalled = true;
        if ($this->arming) {
            $this->signalError = $error;

            return;
        }
        $this->wake?->__invoke($error);
    }

    /** Determine whether a registration-time wake has already been requested. */
    public function signalled(): bool
    {
        return $this->signalled;
    }

    /** Remove and return the active future waiter handle. */
    public function takeHandle(): ?int
    {
        $handle = $this->handle;
        $this->handle = null;

        return $handle;
    }
}
