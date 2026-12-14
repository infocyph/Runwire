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
        $directories = CgroupHierarchy::directories($this->read(...));
        $hostCpu = $this->hostCpuCount ?? $this->detectHostCpuCount();
        $cpuCandidates = [$hostCpu];
        $affinityCpu = $this->affinityCpuCount();
        if ($affinityCpu !== null) {
            $cpuCandidates[] = $affinityCpu;
        }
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

    private static function parseUnifiedQuota(string $value): ?int
    {
        $parts = preg_split('/\s+/', $value);
        if (!is_array($parts) || count($parts) !== 2) {
            return 1;
        }
        $period = filter_var($parts[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($period === false) {
            return 1;
        }
        if ($parts[0] === 'max') {
            return null;
        }
        $quota = filter_var($parts[0], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $quota === false ? 1 : self::quotaToCpuCount($quota, $period);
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

    private function affinityCpuCount(): ?int
    {
        $status = $this->read('/proc/self/status');
        if ($status === null || preg_match('/^Cpus_allowed_list:[ \t]*([^\r\n]*)/m', $status, $match) !== 1) {
            return null;
        }

        return self::parseCpuSet($match[1]) ?? 1;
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

    private function legacyQuotaCpuCount(): ?int
    {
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

    /** @param list<string> $directories */
    private function quotaCpuCount(array $directories): ?int
    {
        $limit = null;
        foreach ($directories as $directory) {
            $v2 = $this->read($directory . '/cpu.max');
            if ($v2 === null) {
                continue;
            }
            $count = self::parseUnifiedQuota($v2);
            if ($count !== null) {
                $limit = $limit === null ? $count : min($limit, $count);
            }
        }

        return $limit ?? $this->legacyQuotaCpuCount();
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
}
