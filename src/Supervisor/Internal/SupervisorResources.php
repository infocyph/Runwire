<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Runtime\ProcessTreeMemoryProbe;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** Owns opt-in supervisor resource policy and explicit process memory diagnostics. */
final class SupervisorResources
{
    private int $observerFailures = 0;

    private ?PeriodicTaskRegistry $periodic = null;

    /** @var array<string, int> */
    private array $rssRecycleLimits = [];

    /** Bind observations to the owning supervisor process. */
    public function __construct(private readonly int $masterPid) {}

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
     * Start the optional observer on the owning supervisor loop.
     * @throws \Throwable
     */
    public function startMemoryObserver(LoopInterface $loop): void
    {
        $this->periodic?->attach($loop);
    }

    /**
     * Cancel observation before child teardown; no further sampling after drain.
     * @throws \Throwable
     */
    public function stopMemoryObserver(): void
    {
        $this->periodic?->close();
    }
}
