<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;
use WeakMap;

/** @internal Coalesces bounded retry of detached native ownership on each driven loop. */
final class DetachedProcessReaper
{
    private static ?int $ownerPid = null;

    /** @var WeakMap<LoopInterface, int>|null */
    private static ?WeakMap $scheduled = null;

    /**
     * Best-effort scheduling must never replace a primary invocation failure.
     */
    public static function schedule(LoopInterface $loop): void
    {
        try {
            $pid = getmypid();
            if (!is_int($pid) || ProcessHandle::detachedCount() === 0) {
                return;
            }
            if (self::$ownerPid !== $pid || self::$scheduled === null) {
                self::$ownerPid = $pid;
                self::$scheduled = new WeakMap();
            }
            if (isset(self::$scheduled[$loop])) {
                return;
            }
            $deadline = MonotonicTime::deadlineAfterSeconds(MonotonicTime::nowNanoseconds(), 1.0);
            self::$scheduled[$loop] = $deadline;
            self::arm($loop, $pid, $deadline);
        } catch (Throwable) {
            // The bounded registry still owns the children; future launches retry.
        }
    }

    private static function arm(LoopInterface $loop, int $pid, int $deadline): void
    {
        try {
            $loop->delay(0.01, static fn() => self::poll($loop, $pid, $deadline));
        } catch (Throwable) {
            self::forget($loop, $pid);
        }
    }

    private static function forget(LoopInterface $loop, int $pid): void
    {
        if (self::$ownerPid === $pid && self::$scheduled !== null) {
            unset(self::$scheduled[$loop]);
        }
    }

    private static function poll(LoopInterface $loop, int $pid, int $deadline): void
    {
        if (getmypid() !== $pid) {
            return;
        }

        try {
            ProcessHandle::reapDetached();
            if (ProcessHandle::detachedCount() > 0 && MonotonicTime::nowNanoseconds() < $deadline) {
                self::arm($loop, $pid, $deadline);

                return;
            }
        } catch (Throwable) {
            // Retain unresolved registry ownership rather than blocking the reactor.
        }
        self::forget($loop, $pid);
    }
}
