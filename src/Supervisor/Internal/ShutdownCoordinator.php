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
     */
    public function begin(array $children, bool $force, callable $reap): void
    {
        if ($children === []) {
            $this->cancel();
            $this->loop->stop();

            return;
        }

        $grace = 0.0;
        if (!$force) {
            foreach ($children as $record) {
                $grace = max($grace, $record->group->shutdownTimeoutSeconds);
            }
        }
        $deadline = $this->loop->now() + $grace + 1.0;
        if ($this->deadline !== null && $this->deadline <= $deadline) {
            return;
        }
        $this->cancel();
        $this->timer = $this->loop->repeat(0.1, function (int $timer) use ($deadline, $reap): void {
            if ($this->timer !== $timer) {
                return;
            }

            $reap();
            if ($this->loop->now() >= $deadline) {
                $this->loop->stop();
            }
        });
        $this->deadline = $deadline;
    }

    /** Cancel the shutdown fallback and clear its deadline. */
    public function cancel(): void
    {
        if ($this->timer !== null) {
            $this->loop->cancel($this->timer);
            $this->timer = null;
        }
        $this->deadline = null;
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
}
