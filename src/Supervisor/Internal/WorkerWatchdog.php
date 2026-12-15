<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\LoopInterface;
use InvalidArgumentException;
use LogicException;

/** Owns opt-in master-loop watchdog checks for native reactor-driven groups. */
final class WorkerWatchdog
{
    private readonly PeriodicTaskRegistry $periodic;

    /** @var array<string,float> */
    private array $intervals = [];

    /** @var array<string,int> */
    private array $lastChecks = [];

    private int $timeouts = 0;

    /** Create the periodic owner only when a watchdog is configured. */
    public function __construct()
    {
        $this->periodic = new PeriodicTaskRegistry();
    }

    /** @throws \Throwable */
    public function close(): void
    {
        $this->periodic->close();
    }

    /**
     * @param callable():array<int,ChildRecord> $children
     * @param callable(ChildRecord):void $expire
     * @throws \Throwable
     */
    public function configure(string $group, float $interval, float $timeout, callable $children, callable $expire): void
    {
        if (!is_finite($interval) || $interval < 0.001 || $interval > 60.0
            || !is_finite($timeout) || $timeout < $interval * 3.0 || $timeout > 86_400.0) {
            throw new InvalidArgumentException('Watchdog interval must be 0.001–60 seconds and timeout at least three intervals, at most one day.');
        }
        if (isset($this->intervals[$group])) {
            throw new LogicException('Worker group watchdog is already configured.');
        }
        $limit = MonotonicTime::secondsToNanoseconds($timeout);
        $this->periodic->register('runwire:watchdog:' . count($this->intervals), $interval, function () use ($group, $limit, $children, $expire): void {
            $now = MonotonicTime::nowNanoseconds();
            $previous = $this->lastChecks[$group] ?? null;
            $this->lastChecks[$group] = $now;
            // Give queued heartbeats a poll opportunity after a stalled master tick.
            if ($previous !== null && $now - $previous >= $limit) {
                return;
            }

            $this->inspect($children(), $group, $now, $limit, $expire);
        });
        $this->intervals[$group] = $interval;
    }

    /** Return zero for an unconfigured group. */
    public function interval(string $group): float
    {
        return $this->intervals[$group] ?? 0.0;
    }

    /** @throws \Throwable */
    public function start(LoopInterface $loop): void
    {
        $this->periodic->attach($loop);
    }

    /** Return the saturating watchdog expiry count. */
    public function timeouts(): int
    {
        return $this->timeouts;
    }

    /**
     * @param array<int,ChildRecord> $children
     * @param callable(ChildRecord):void $expire
     */
    private function inspect(array $children, string $group, int $now, int $limit, callable $expire): void
    {
        foreach ($children as $record) {
            if ($record->group->name !== $group || $record->expectedStop || !$record->state->serving()) {
                continue;
            }
            $last = $record->lastHeartbeatNs;
            if ($last !== null && $now - $last >= $limit) {
                $this->timeouts += (int) ($this->timeouts < PHP_INT_MAX);
                $expire($record);
            }
        }
    }
}
