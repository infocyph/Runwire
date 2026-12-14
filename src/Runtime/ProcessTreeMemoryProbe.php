<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime;

use Closure;
use Infocyph\Runwire\Runtime\Internal\KernelResourceReader;
use Infocyph\Runwire\Runtime\Internal\ProcMemoryFields;
use InvalidArgumentException;

/** Optional bounded Linux process-tree memory observation, independent of allocator metrics. */
final readonly class ProcessTreeMemoryProbe
{
    /** @var Closure(string): ?string */
    private Closure $reader;

    /**
     * Configure a bounded number of processes per observation.
     * @param callable(string): ?string|null $reader
     * @throws \InvalidArgumentException
     */
    public function __construct(?callable $reader = null, private int $maxProcesses = 256)
    {
        if ($maxProcesses < 1 || $maxProcesses > 4_096) {
            throw new InvalidArgumentException('Process tree sample limit must be between 1 and 4096.');
        }
        $this->reader = $reader === null ? KernelResourceReader::read(...) : $reader(...);
    }

    /**
     * Sample a root and visible leader-thread descendants. Null means unavailable or incomplete.
     * RSS sums shared pages repeatedly; PSS is null when disabled or any process lacks a valid PSS reading.
     * @return array{processCount:int,rssBytes:int,pssBytes:int|null}|null
     * @throws \InvalidArgumentException
     */
    public function sample(int $rootPid, bool $includePss = true): ?array
    {
        if ($rootPid < 1) {
            throw new InvalidArgumentException('Process tree root PID must be positive.');
        }
        $pending = [$rootPid => null];
        $rss = 0;
        $pss = $includePss ? 0 : null;
        $count = 0;
        foreach ($this->walk($pending, $includePss) as $memory) {
            if ($memory === null || $memory['rss'] > PHP_INT_MAX - $rss) {
                return null;
            }
            ++$count;
            $rss += $memory['rss'];
            $pss = self::addPss($pss, $memory['pss']);
        }

        return ['processCount' => $count, 'rssBytes' => $rss, 'pssBytes' => $pss];
    }

    private static function addPss(?int $total, ?int $value): ?int
    {
        return $total === null || $value === null || $value > PHP_INT_MAX - $total ? null : $total + $value;
    }

    /** @return list<int>|null */
    private function children(int $pid): ?array
    {
        $raw = ($this->reader)(sprintf('/proc/%d/task/%d/children', $pid, $pid));
        if ($raw === null) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $children = [];
        foreach (preg_split('/\s+/', $raw, $this->maxProcesses + 1) ?: [] as $value) {
            $child = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($child) || count($children) >= $this->maxProcesses) {
                return null;
            }
            $children[] = $child;
        }

        return $children;
    }

    /**
     * @param list<int> $children
     * @param array<int, true> $seen
     * @param array<int, int|null> $pending
     */
    private function enqueue(int $pid, array $children, array $seen, array &$pending): bool
    {
        foreach ($children as $child) {
            if (isset($seen[$child]) || array_key_exists($child, $pending)
                || count($seen) + count($pending) >= $this->maxProcesses) {
                return false;
            }
            $pending[$child] = $pid;
        }

        return true;
    }

    /** @return array{identity:array{parent:int,start:string},rss:int,pss:int|null,children:list<int>}|null */
    private function process(int $pid, ?int $parent, bool $includePss): ?array
    {
        $prefix = '/proc/' . $pid;
        $identity = ProcMemoryFields::identity(($this->reader)($prefix . '/stat'), $pid);
        if ($identity === null || ($parent !== null && $identity['parent'] !== $parent)) {
            return null;
        }
        $rss = ProcMemoryFields::kilobytes(($this->reader)($prefix . '/status'), 'VmRSS');
        $pss = $includePss ? ProcMemoryFields::kilobytes(($this->reader)($prefix . '/smaps_rollup'), 'Pss') : null;
        $children = $this->children($pid);
        if ($rss === null || $children === null
            || ProcMemoryFields::identity(($this->reader)($prefix . '/stat'), $pid) !== $identity) {
            return null;
        }

        return ['identity' => $identity, 'rss' => $rss, 'pss' => $pss, 'children' => $children];
    }

    /**
     * @param array<int, int|null> $pending
     * @return \Generator<int, array{rss:int,pss:int|null}|null>
     */
    private function walk(array $pending, bool $includePss): \Generator
    {
        $seen = [];
        $identities = [];
        while ($pending !== []) {
            $pid = array_key_first($pending);
            $parent = $pending[$pid];
            unset($pending[$pid]);
            $seen[$pid] = true;
            $memory = $this->process($pid, $parent, $includePss);
            if ($memory === null || !$this->enqueue($pid, $memory['children'], $seen, $pending)) {
                yield null;

                return;
            }
            $identities[$pid] = $memory['identity'];
            yield ['rss' => $memory['rss'], 'pss' => $memory['pss']];
        }
        foreach ($identities as $pid => $identity) {
            if (ProcMemoryFields::identity(($this->reader)('/proc/' . $pid . '/stat'), $pid) !== $identity) {
                yield null;

                return;
            }
        }
    }
}
