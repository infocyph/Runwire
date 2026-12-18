<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Infocyph\Runwire\Loop\LoopInterface;

/**
 * Tracks whether a native worker is stopping and coordinates loop termination.
 */
final class WorkerStopState
{
    private bool $graceCancelled = false;

    private ?int $graceTimer = null;

    private bool $stopping = false;

    /**
     * Creates a stop state with optional ownership of event-loop termination.
     */
    public function __construct(
        private readonly bool $stopLoopWhenDrained = true,
    ) {}

    /**
     * Revoke the grace callback before retiring its timer.
     * @throws \Throwable
     */
    public function cancelGrace(LoopInterface $loop): void
    {
        $this->graceCancelled = true;
        if ($this->graceTimer !== null) {
            $loop->cancel($this->graceTimer);
            $this->graceTimer = null;
        }
    }

    /**
     * Retire the grace deadline and stop an owned loop when the final session drains.
     * @throws \Throwable
     */
    public function finishDrain(LoopInterface $loop): void
    {
        if (!$this->stopping) {
            return;
        }

        try {
            $this->cancelGrace($loop);
        } finally {
            $this->stopLoopIfStopping($loop);
        }
    }

    /**
     * Reports whether worker shutdown has started.
     */
    public function isStopping(): bool
    {
        return $this->stopping;
    }

    /**
     * Own at most one grace deadline for an already-stopping attachment.
     * @param callable(): void $expire
     * @throws \Throwable
     */
    public function scheduleGrace(LoopInterface $loop, float $seconds, callable $expire): void
    {
        if ($this->graceCancelled || $this->graceTimer !== null || !$this->stopping) {
            return;
        }
        $this->graceTimer = $loop->delay($seconds, function (int $timer) use ($expire): void {
            if ($this->graceTimer !== $timer) {
                return;
            }
            $this->graceTimer = null;
            if (!$this->graceCancelled) {
                $expire();
            }
        });
    }

    /**
     * Marks the worker as stopping.
     */
    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * Stops the supplied loop when this worker owns it and shutdown is active.
     */
    public function stopLoopIfStopping(LoopInterface $loop): void
    {
        if ($this->stopping && $this->stopLoopWhenDrained) {
            $loop->stop();
        }
    }
}
