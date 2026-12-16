<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Client\Http2MultiplexConnection;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;

/** @internal One physical H2 reservation, including the dial and peer SETTINGS phase. */
final class Http2PoolSlot
{
    public bool $admitted = false;

    public ?Connection $connection = null;

    public ?int $dial = null;

    public bool $h1Busy = false;

    public ?float $idleExpires = null;

    public ?Http2MultiplexConnection $mux = null;

    public bool $ready = false;

    public bool $retiring = false;

    public bool $retiringNow = false;

    public ?int $timer = null;

    /** @throws \Throwable */
    public function clearTimer(LoopInterface $loop): void
    {
        if ($this->timer !== null) {
            $loop->cancel($this->timer);
            $this->timer = null;
        }
        $this->idleExpires = null;
    }

    /** Whether an established empty slot needs its idle timer. */
    public function idle(): bool
    {
        return $this->timer === null && $this->isIdle();
    }

    /** Whether the ready slot is safe to retire without interrupting a live request. */
    public function isIdle(): bool
    {
        if (!$this->ready || $this->retiring) {
            return false;
        }

        return $this->mux !== null
            ? !$this->mux->closed() && $this->mux->activeCount() === 0
            : !$this->h1Busy && $this->connection?->isPoolIdleSafe() === true;
    }

    /** Start the monotonic idle interval on the final exchange completion. */
    public function markIdle(LoopInterface $loop, float $seconds): void
    {
        if ($this->isIdle()) {
            $this->idleExpires ??= $loop->now() + $seconds;
        }
    }

    /** @throws \Throwable */
    public function retire(LoopInterface $loop, HappyEyeballsDialer $dialer): void
    {
        $this->retiring = true;
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            function () use ($loop): void {
                $this->clearTimer($loop);
            },
            function () use ($dialer): void {
                if ($this->dial !== null) {
                    $dialer->cancel($this->dial);
                    $this->dial = null;
                }
            },
            function (): void {
                $this->mux?->close();
            },
            function (): void {
                $this->connection?->abort();
            },
        );
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Whether the slot must finish retirement before releasing capacity. */
    public function retired(LoopInterface $loop): bool
    {
        return $this->retiring || $this->mux?->closed() === true
            || ($this->idleExpires !== null && $this->idleExpires <= $loop->now())
            || ($this->ready && $this->mux === null && !$this->h1Busy
                && $this->connection?->isPoolIdleSafe() !== true);
    }
}
