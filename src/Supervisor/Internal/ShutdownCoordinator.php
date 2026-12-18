<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;

/**
 * Owns the bounded shutdown reap fallback and independent supervisor cleanup.
 */
final class ShutdownCoordinator
{
    private ?float $deadline = null;

    /** @var array<int, ChildRecord> */
    private array $retiring = [];

    private ?int $timer = null;

    /** Attach the shutdown coordinator to its owning event loop. */
    public function __construct(private readonly LoopInterface $loop) {}

    /**
     * Retire independent resources while retaining the first failure.
     *
     * @param callable(): void ...$steps
     */
    public static function cleanup(?Throwable $failure, callable ...$steps): ?Throwable
    {
        foreach ($steps as $step) {
            try {
                $step();
            } catch (Throwable $error) {
                if ($failure === null) {
                    $failure = $error;
                } else {
                    error_log('Runwire supervisor secondary cleanup failure: ' . explode("\0", $error::class, 2)[0]);
                }
            }
        }

        return $failure;
    }

    /**
     * Reap during graceful shutdown even if SIGCHLD is lost, then leave the
     * loop for bounded forced cleanup if the kernel has not retired the children.
     *
     * @param array<int, ChildRecord> $children
     * @param callable(): void $reap
     * @throws \Throwable
     */
    public function begin(array $children, bool $force, callable $reap): void
    {
        if ($children === []) {
            $failure = self::cleanup(null, $this->cancel(...), $this->loop->stop(...));
            if ($failure !== null) {
                throw $failure;
            }

            return;
        }

        $deadline = $this->loop->now() + ($force ? 0.0 : self::gracePeriod($children)) + 1.0;
        if ($this->deadline !== null && $this->deadline <= $deadline) {
            return;
        }
        $this->cancel();
        $this->timer = $this->loop->repeat(0.1, function (int $timer) use ($deadline, $reap): void {
            if ($this->timer !== $timer || $this->deadline !== $deadline) {
                return;
            }

            $reap();
            if ($this->deadline === $deadline && $this->loop->now() >= $deadline) {
                $this->loop->stop();
            }
        });
        $this->deadline = $deadline;
    }

    /** Revoke the shutdown fallback before attempting retryable native cancellation. */
    public function cancel(): void
    {
        $this->deadline = null;
        if ($this->timer !== null) {
            $this->loop->cancel($this->timer);
            $this->timer = null;
        }
    }

    /**
     * Retire an exited child's channel and escalation timer independently.
     * Retain failed ownership by object identity, never by reusable PID.
     */
    public function retireChild(ChildRecord $record): ?Throwable
    {
        $key = spl_object_id($record);
        $failure = self::cleanup(
            null,
            function () use ($record): void {
                ReadinessChannel::close($this->loop, $record);
            },
            function () use ($record): void {
                if ($record->killTimerId !== null) {
                    $this->loop->cancel($record->killTimerId);
                    $record->killTimerId = null;
                }
            },
        );
        if ($failure === null) {
            unset($this->retiring[$key]);
        } else {
            $this->retiring[$key] = $record;
        }

        return $failure;
    }

    /** Retry retained child handles without signaling their former PIDs. */
    public function retryRetired(?Throwable $failure): ?Throwable
    {
        foreach ($this->retiring as $record) {
            $error = $this->retireChild($record);
            $failure ??= $error;
        }

        return $failure;
    }

    /**
     * Signal every owned child and preserve failure while establishing the reap fallback.
     * @param array<int, ChildRecord> $children
     * @param callable(ChildRecord): void $stop
     * @param callable(): void $reap
     */
    public function stopChildren(array $children, bool $force, callable $stop, callable $reap, ?Throwable $failure): ?Throwable
    {
        foreach ($children as $record) {
            $failure = self::cleanup($failure, static function () use ($stop, $record): void {
                $stop($record);
            });
        }

        try {
            $this->begin($children, $force, $reap);
        } catch (Throwable $error) {
            return self::cleanup($failure ?? $error, $this->loop->stop(...));
        }

        return $failure;
    }

    /**
     * Compute the longest owned child's graceful shutdown allowance.
     * @param array<int, ChildRecord> $children
     */
    private static function gracePeriod(array $children): float
    {
        $grace = 0.0;
        foreach ($children as $record) {
            $grace = max($grace, $record->group->shutdownTimeoutSeconds);
        }

        return $grace;
    }
}
