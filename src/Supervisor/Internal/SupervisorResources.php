<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Runtime\CgroupMemoryPressureProbe;
use Infocyph\Runwire\Runtime\ProcessTreeMemoryProbe;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** Owns opt-in supervisor resource policy and explicit process memory diagnostics. */
final class SupervisorResources
{
    private ?LifecycleLog $lifecycleLog = null;

    private int $observerFailures = 0;

    private ?PeriodicTaskRegistry $periodic = null;

    /** @var array<string, int> */
    private array $rssRecycleLimits = [];

    private ?WorkerWatchdog $watchdog = null;

    /** Bind observations to the owning supervisor process. */
    public function __construct(private readonly int $masterPid) {}

    /**
     * Configure the optional lifecycle log before startup.
     * @param resource $stream
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function configureLifecycleLog(mixed $stream, LoopInterface $loop, string $runtimeId, bool $started): void
    {
        if ($started || $this->lifecycleLog !== null) {
            throw new LogicException('Lifecycle logging must be configured once before supervisor startup.');
        }

        $this->lifecycleLog = new LifecycleLog($stream, $loop, $runtimeId);
    }

    /**
     * Configure exactly one optional observer before startup, using the existing bounded periodic owner.
     * @param callable(?array{total:array{processCount:int,rssBytes:int,pssBytes:int|null},workers:array<int,array{processCount:int,rssBytes:int,pssBytes:int|null}>}):void $observer
     * @param callable():?array{total:array{processCount:int,rssBytes:int,pssBytes:int|null},workers:array<int,array{processCount:int,rssBytes:int,pssBytes:int|null}>} $sample
     * @throws \Throwable
     */
    public function configureMemoryObserver(callable $observer, float $intervalSeconds, callable $sample, bool $started): void
    {
        if ($started || $this->periodic !== null) {
            throw new LogicException('Process memory observation must be configured once before supervisor startup.');
        }
        $periodic = new PeriodicTaskRegistry();
        $periodic->register('runwire:process-memory', $intervalSeconds, function () use ($observer, $sample): void {
            try {
                $observer($sample());
            } catch (Throwable) {
                $this->observerFailures += (int) ($this->observerFailures < PHP_INT_MAX);
            }
        });
        $this->periodic = $periodic;
    }

    /**
     * Configure a registered group's process-local RSS policy before topology startup.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function configureRssRecycle(string $group, int $maxRssBytes, bool $started, bool $registered): void
    {
        if ($started) {
            throw new LogicException('Cannot modify RSS recycle configuration after supervisor startup.');
        }
        if (!$registered) {
            throw new InvalidArgumentException('RSS recycling requires an already registered worker group.');
        }
        if ($maxRssBytes < 0 || ($maxRssBytes > 0 && PHP_OS_FAMILY !== 'Linux')) {
            throw new InvalidArgumentException('Native RSS recycling requires a nonnegative limit and Linux when enabled.');
        }
        if ($maxRssBytes === 0) {
            unset($this->rssRecycleLimits[$group]);
        } else {
            $this->rssRecycleLimits[$group] = $maxRssBytes;
        }
    }

    /**
     * @param callable():array<int,ChildRecord> $children
     * @param callable(ChildRecord):void $expire
     * @throws \Throwable
     */
    public function configureWatchdog(
        string $group,
        float $interval,
        float $timeout,
        bool $started,
        bool $registered,
        callable $children,
        callable $expire,
    ): void {
        if ($started || !$registered) {
            throw new LogicException('Watchdog requires a registered group before startup.');
        }
        ($this->watchdog ??= new WorkerWatchdog())->configure($group, $interval, $timeout, $children, $expire);
    }

    /** Retire the optional log drain after the last supervisor lifecycle event. */
    public function finishLifecycleLog(): void
    {
        $this->lifecycleLog?->finish();
    }

    /** Return zero for groups without an enabled reactor watchdog. */
    public function heartbeatInterval(string $group): float
    {
        return $this->watchdog?->interval($group) ?? 0.0;
    }

    /** Return the number of dropped log records when a sink has been configured. */
    public function lifecycleLogDroppedEvents(): ?int
    {
        return $this->lifecycleLog?->dropped();
    }

    /** Return the saturating count of observation or export failures. */
    public function observerFailures(): int
    {
        return $this->observerFailures;
    }

    /** Return the configured process-local RSS limit, zero when disabled. */
    public function rssRecycleLimit(string $group): int
    {
        return $this->rssRecycleLimits[$group] ?? 0;
    }

    /**
     * Observe all currently owned workers, including draining/replacement generations.
     * @param array<int, ChildRecord> $children
     * @return array{total:array{processCount:int,rssBytes:int,pssBytes:int|null},workers:array<int,array{processCount:int,rssBytes:int,pssBytes:int|null}>}|null
     * @throws \LogicException
     * @throws \InvalidArgumentException
     */
    public function sample(array $children, ?ProcessTreeMemoryProbe $probe, bool $includePss): ?array
    {
        if (posix_getpid() !== $this->masterPid) {
            throw new LogicException('Process memory must be sampled by the owning supervisor.');
        }
        $sample = ($probe ?? new ProcessTreeMemoryProbe())->sampleBreakdown($this->masterPid, $includePss);
        if ($sample === null) {
            return null;
        }
        $workers = array_intersect_key($sample['children'], $children);
        if (count($workers) !== count($children)) {
            return null;
        }

        return ['total' => $sample['total'], 'workers' => $workers];
    }

    /**
     * Estimate one additional worker using the largest visible group subtree RSS and an operator floor.
     * @param array<int, ChildRecord> $children
     * @return array{memoryHeadroomBytes:int|null,workerMemoryBytes:int|null}
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function sampleAutoscaleMemory(
        array $children,
        string $group,
        int $minimumWorkerBytes,
        int $reserveBytes,
        ?ProcessTreeMemoryProbe $tree,
        ?CgroupMemoryPressureProbe $cgroup,
    ): array {
        if ($minimumWorkerBytes < 1 || $reserveBytes < 0) {
            throw new InvalidArgumentException('Autoscale memory floor must be positive and reserve nonnegative.');
        }

        $unknown = ['memoryHeadroomBytes' => null, 'workerMemoryBytes' => null];
        $sample = $this->sample($children, $tree, false);
        if ($sample === null) {
            return $unknown;
        }
        $cost = self::groupMemoryCost($children, $sample['workers'], $group, $minimumWorkerBytes);
        if ($cost === null) {
            return $unknown;
        }
        $headroom = ($cgroup ?? new CgroupMemoryPressureProbe())->pressureHeadroomBytes();
        if ($headroom === null) {
            return $unknown;
        }

        return ['memoryHeadroomBytes' => max(0, $headroom - $reserveBytes), 'workerMemoryBytes' => $cost];
    }

    /** Attach the optional logger before the first supervisor lifecycle event. */
    public function startLifecycleLog(LifecycleEmitter $emitter): void
    {
        $this->lifecycleLog?->start($emitter);
    }

    /**
     * Start the optional observer on the owning supervisor loop.
     * @throws \Throwable
     */
    public function startMemoryObserver(LoopInterface $loop): void
    {
        $this->periodic?->attach($loop);
    }

    /** @throws \Throwable */
    public function startWatchdog(LoopInterface $loop): void
    {
        $this->watchdog?->start($loop);
    }

    /**
     * Cancel observation before child teardown; no further sampling after drain.
     * @throws \Throwable
     */
    public function stopMemoryObserver(): void
    {
        $this->periodic?->close();
    }

    /** @throws \Throwable */
    public function stopWatchdog(): void
    {
        $this->watchdog?->close();
    }

    /** Return watchdog timeouts, zero when not enabled. */
    public function watchdogTimeouts(): int
    {
        return $this->watchdog?->timeouts() ?? 0;
    }

    /**
     * @param array<int, ChildRecord> $children
     * @param array<int, array{processCount:int,rssBytes:int,pssBytes:int|null}> $workers
     */
    private static function groupMemoryCost(array $children, array $workers, string $group, int $floor): ?int
    {
        $cost = $floor;
        $serving = false;
        foreach ($children as $pid => $record) {
            if ($record->group->name !== $group) {
                continue;
            }
            $memory = $workers[$pid] ?? null;
            if ($memory === null) {
                return null;
            }
            $cost = max($cost, $memory['rssBytes']);
            $serving = $serving || ($record->state->serving() && !$record->expectedStop);
        }

        return $serving ? $cost : null;
    }
}
