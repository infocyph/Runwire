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
        return $this->collect($rootPid, $includePss, false)['total'] ?? null;
    }

    /**
     * Observe the whole tree and each direct child subtree in one bounded traversal.
     * @return array{total:array{processCount:int,rssBytes:int,pssBytes:int|null},children:array<int,array{processCount:int,rssBytes:int,pssBytes:int|null}>}|null
     * @throws \InvalidArgumentException
     */
    public function sampleBreakdown(int $rootPid, bool $includePss = false): ?array
    {
        return $this->collect($rootPid, $includePss, true);
    }

    /**
     * @param array{processCount:int,rssBytes:int,pssBytes:int|null} $total
     * @param array{pid:int,parent:int|null,rss:int,pss:int|null} $memory
     * @return array{processCount:int,rssBytes:int,pssBytes:int|null}|null
     */
    private static function accumulate(array $total, array $memory): ?array
    {
        if ($memory['rss'] > PHP_INT_MAX - $total['rssBytes']) {
            return null;
        }

        return [
            'processCount' => $total['processCount'] + 1,
            'rssBytes' => $total['rssBytes'] + $memory['rss'],
            'pssBytes' => self::addPss($total['pssBytes'], $memory['pss']),
        ];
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
     * @return array{total:array{processCount:int,rssBytes:int,pssBytes:int|null},children:array<int,array{processCount:int,rssBytes:int,pssBytes:int|null}>}|null
     * @throws \InvalidArgumentException
     */
    private function collect(int $rootPid, bool $includePss, bool $breakdown): ?array
    {
        if ($rootPid < 1) {
            throw new InvalidArgumentException('Process tree root PID must be positive.');
        }
        $empty = ['processCount' => 0, 'rssBytes' => 0, 'pssBytes' => $includePss ? 0 : null];
        $total = $empty;
        $children = [];
        $owners = [];
        foreach ($this->walk([$rootPid => null], $includePss) as $memory) {
            if ($memory === null) {
                return null;
            }
            $next = self::accumulate($total, $memory);
            if ($next === null) {
                return null;
            }
            $total = $next;
            if ($breakdown && $memory['parent'] !== null
                && !self::attribute($rootPid, $memory['parent'], $memory, $empty, $owners, $children)) {
                return null;
            }
        }

        return ['total' => $total, 'children' => $children];
    }

    /**
     * Attribute a process to its direct child subtree after its parent was visited.
     * @param array{pid:int,parent:int|null,rss:int,pss:int|null} $memory
     * @param array{processCount:int,rssBytes:int,pssBytes:int|null} $empty
     * @param array<int,int> $owners
     * @param array<int,array{processCount:int,rssBytes:int,pssBytes:int|null}> $children
     */
    private static function attribute(
        int $rootPid,
        int $parent,
        array $memory,
        array $empty,
        array &$owners,
        array &$children,
    ): bool {
        $owner = $parent === $rootPid ? $memory['pid'] : ($owners[$parent] ?? null);
        if ($owner === null) {
            return false;
        }
        $subtotal = self::accumulate($children[$owner] ?? $empty, $memory);
        if ($subtotal === null) {
            return false;
        }
        $owners[$memory['pid']] = $owner;
        $children[$owner] = $subtotal;

        return true;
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
     * @return \Generator<int, array{pid:int,parent:int|null,rss:int,pss:int|null}|null>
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
            yield ['pid' => $pid, 'parent' => $parent, 'rss' => $memory['rss'], 'pss' => $memory['pss']];
        }
        foreach ($identities as $pid => $identity) {
            if (ProcMemoryFields::identity(($this->reader)('/proc/' . $pid . '/stat'), $pid) !== $identity) {
                yield null;

                return;
            }
        }
    }
}
