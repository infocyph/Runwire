<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Runtime\ProcessTreeMemoryProbe;
use InvalidArgumentException;
use LogicException;

/** Owns opt-in supervisor resource policy and explicit process memory diagnostics. */
final class SupervisorResources
{
    /** @var array<string, int> */
    private array $rssRecycleLimits = [];

    /** Bind observations to the owning supervisor process. */
    public function __construct(private readonly int $masterPid) {}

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
}
