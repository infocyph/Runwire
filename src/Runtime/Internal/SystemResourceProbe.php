<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Closure;
use Infocyph\Runwire\Runtime\SystemResources;
use InvalidArgumentException;

/**
 * Detects effective CPU and memory limits from the host and cgroup environment.
 */
final readonly class SystemResourceProbe
{
    /** @var Closure(string): ?string */
    private Closure $reader;

    /**
     * @param callable(string): ?string|null $reader
     * @throws \InvalidArgumentException
     */
    public function __construct(
        ?callable $reader = null,
        private ?int $hostCpuCount = null,
        private ?int $hostMemoryBytes = null,
    ) {
        $this->assertConfiguredLimits();
        $this->reader = $reader === null ? self::readFile(...) : $reader(...);
    }

    /**
     * Reject invalid host overrides even when the probe was deserialized without its validating constructor.
     * @throws \InvalidArgumentException
     */
    public function assertConfiguredLimits(): void
    {
        if ($this->hostCpuCount !== null && $this->hostCpuCount < 1) {
            throw new InvalidArgumentException('Host CPU count override must be positive.');
        }
        if ($this->hostMemoryBytes !== null && $this->hostMemoryBytes < 1) {
            throw new InvalidArgumentException('Host memory override must be positive.');
        }
    }

    /**
     * Probes and returns effective CPU and memory resources.
     * @throws \InvalidArgumentException
     */
    public function probe(): SystemResources
    {
        $directories = $this->unifiedCgroupDirectories();
        $hostCpu = $this->hostCpuCount ?? $this->detectHostCpuCount();
        $cpuCandidates = [$hostCpu];
        $quotaCpu = $this->quotaCpuCount($directories);
        if ($quotaCpu !== null) {
            $cpuCandidates[] = $quotaCpu;
        }
        $cpusetCpu = $this->cpusetCpuCount($directories);
        if ($cpusetCpu !== null) {
            $cpuCandidates[] = $cpusetCpu;
        }

        $hostMemory = $this->hostMemoryBytes ?? $this->detectHostMemoryBytes();
        $cgroupMemory = $this->cgroupMemoryBytes($directories);
        $effectiveMemory = match (true) {
            $hostMemory !== null && $cgroupMemory !== null => min($hostMemory, $cgroupMemory),
            $hostMemory !== null => $hostMemory,
            default => $cgroupMemory,
        };

        return new SystemResources(
            effectiveCpuCount: max(1, min($cpuCandidates)),
            effectiveMemoryBytes: $effectiveMemory,
        );
    }

    private static function isDecimal(string $value): bool
    {
        return $value !== '' && strspn($value, '0123456789') === strlen($value);
    }

    private static function parseCpuSet(string $value): ?int
    {
        $count = 0;
        $previousEnd = -1;

        foreach (explode(',', trim($value)) as $segment) {
            if (preg_match('/^(\d+)(?:-(\d+))?$/D', trim($segment), $match) !== 1) {
                return null;
            }

            $first = filter_var($match[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $last = filter_var($match[2] ?? $match[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($first === false || $last === false || $first <= $previousEnd || $last < $first) {
                return null;
            }

            $span = $last - $first;
            if ($span >= 1_000_000 - $count) {
                return null;
            }
            $count += $span + 1;
            $previousEnd = $last;
        }

        return $count > 0 ? $count : null;
    }

    private static function quotaToCpuCount(int $quota, int $period): ?int
    {
        if ($quota <= 0 || $period <= 0) {
            return null;
        }

        return max(1, intdiv($quota, $period));
    }

    private static function readFile(string $path): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $value = file_get_contents($path);

        return is_string($value) ? $value : null;
    }

    private static function reasonableMemoryLimit(int $bytes): ?int
    {
        if ($bytes <= 0 || $bytes >= 1_152_921_504_606_846_976) {
            return null;
        }

        return $bytes;
    }

    /** @param list<string> $directories */
    private function cgroupMemoryBytes(array $directories): ?int
    {
        $limit = null;
        foreach ($directories as $directory) {
            $value = $this->read($directory . '/memory.max');
            if ($value === null || !self::isDecimal($value)) {
                continue;
            }
            $bytes = self::reasonableMemoryLimit((int) $value);
            if ($bytes !== null) {
                $limit = $limit === null ? $bytes : min($limit, $bytes);
            }
        }
        if ($limit !== null) {
            return $limit;
        }

        $v1 = $this->read('/sys/fs/cgroup/memory/memory.limit_in_bytes');
        if ($v1 !== null && self::isDecimal($v1)) {
            return self::reasonableMemoryLimit((int) $v1);
        }

        return null;
    }

    /** @param list<string> $directories */
    private function cpusetCpuCount(array $directories): ?int
    {
        $limit = null;
        foreach ($directories as $directory) {
            $value = $this->read($directory . '/cpuset.cpus.effective')
                ?? $this->read($directory . '/cpuset.cpus');
            if ($value === null) {
                continue;
            }
            $count = self::parseCpuSet($value);
            if ($count === null) {
                return 1;
            }
            $limit = $limit === null ? $count : min($limit, $count);
        }
        if ($limit !== null) {
            return $limit;
        }
        $legacy = $this->read('/sys/fs/cgroup/cpuset/cpuset.cpus');

        return $legacy === null ? null : (self::parseCpuSet($legacy) ?? 1);
    }

    private function detectHostCpuCount(): int
    {
        $cpuInfo = $this->read('/proc/cpuinfo');
        if ($cpuInfo !== null) {
            $matches = preg_match_all('/^processor\s*:/m', $cpuInfo);
            if (is_int($matches) && $matches > 0) {
                return $matches;
            }
        }

        $windows = getenv('NUMBER_OF_PROCESSORS');
        if (is_string($windows) && self::isDecimal($windows) && (int) $windows > 0) {
            return (int) $windows;
        }

        return 1;
    }

    private function detectHostMemoryBytes(): ?int
    {
        $memInfo = $this->read('/proc/meminfo');
        if ($memInfo === null || preg_match('/^MemTotal:\s+(\d+)\s+kB/im', $memInfo, $match) !== 1) {
            return null;
        }

        $kilobytes = (int) $match[1];
        if ($kilobytes <= 0 || $kilobytes > intdiv(PHP_INT_MAX, 1_024)) {
            return null;
        }

        return $kilobytes * 1_024;
    }

    /** @param list<string> $directories */
    private function quotaCpuCount(array $directories): ?int
    {
        $limit = null;
        foreach ($directories as $directory) {
            $v2 = $this->read($directory . '/cpu.max');
            if ($v2 === null) {
                continue;
            }
            $parts = preg_split('/\s+/', trim($v2));
            if (!is_array($parts) || count($parts) !== 2) {
                return 1;
            }
            $period = filter_var($parts[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($period === false) {
                return 1;
            }
            if ($parts[0] !== 'max') {
                $quota = filter_var($parts[0], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

                if ($quota === false) {
                    return 1;
                }
                $count = self::quotaToCpuCount($quota, $period) ?? 1;
                $limit = $limit === null ? $count : min($limit, $count);
            }
        }
        if ($limit !== null) {
            return $limit;
        }

        $quota = $this->read('/sys/fs/cgroup/cpu/cpu.cfs_quota_us');
        $period = $this->read('/sys/fs/cgroup/cpu/cpu.cfs_period_us');
        if ($quota !== null || $period !== null) {
            if ($quota === null || $period === null) {
                return 1;
            }
            $quotaValue = filter_var($quota, FILTER_VALIDATE_INT, ['options' => ['min_range' => -1]]);
            $periodValue = filter_var($period, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($quotaValue === false || $quotaValue === 0 || $periodValue === false) {
                return 1;
            }

            return self::quotaToCpuCount($quotaValue, $periodValue);
        }

        return null;
    }

    private function read(string $path): ?string
    {
        $value = ($this->reader)($path);
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Resolve a bounded hierarchy only when procfs confirms the conventional
     * unified mount exposes its root. Other layouts retain root probing.
     *
     * @return list<string>
     */
    private function unifiedCgroupDirectories(): array
    {
        $root = '/sys/fs/cgroup';
        $membership = $this->read('/proc/self/cgroup');
        if ($membership === null || preg_match('/^0::(\/[^\r\n]*)$/m', $membership, $match) !== 1) {
            return [$root];
        }
        $path = $match[1];
        if ($path === '/' || strlen($path) > 4096 || str_contains($path, "\0")) {
            return [$root];
        }
        $mountInfo = $this->read('/proc/self/mountinfo');
        if ($mountInfo === null) {
            return [$root];
        }

        $mounted = false;
        foreach (explode("\n", $mountInfo) as $line) {
            $parts = explode(' - ', $line, 2);
            if (count($parts) !== 2 || !str_starts_with($parts[1], 'cgroup2 ')) {
                continue;
            }
            $fields = explode(' ', $parts[0]);
            if (($fields[3] ?? null) === '/' && ($fields[4] ?? null) === $root) {
                $mounted = true;

                break;
            }
        }
        if (!$mounted) {
            return [$root];
        }

        $segments = explode('/', substr($path, 1));
        if (count($segments) > 64 || array_intersect($segments, ['', '.', '..']) !== []) {
            return [$root];
        }
        $directories = [$root];
        foreach ($segments as $segment) {
            $root .= '/' . $segment;
            $directories[] = $root;
        }

        return $directories;
    }
}
