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
        $hostCpu = $this->hostCpuCount ?? $this->detectHostCpuCount();
        $cpuCandidates = [$hostCpu];
        $quotaCpu = $this->quotaCpuCount();
        if ($quotaCpu !== null) {
            $cpuCandidates[] = $quotaCpu;
        }
        $cpusetCpu = $this->cpusetCpuCount();
        if ($cpusetCpu !== null) {
            $cpuCandidates[] = $cpusetCpu;
        }

        $hostMemory = $this->hostMemoryBytes ?? $this->detectHostMemoryBytes();
        $cgroupMemory = $this->cgroupMemoryBytes();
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

    private function cgroupMemoryBytes(): ?int
    {
        $v2 = $this->read('/sys/fs/cgroup/memory.max');
        if ($v2 !== null && self::isDecimal($v2)) {
            return self::reasonableMemoryLimit((int) $v2);
        }

        $v1 = $this->read('/sys/fs/cgroup/memory/memory.limit_in_bytes');
        if ($v1 !== null && self::isDecimal($v1)) {
            return self::reasonableMemoryLimit((int) $v1);
        }

        return null;
    }

    private function cpusetCpuCount(): ?int
    {
        $malformed = false;
        foreach ([
            '/sys/fs/cgroup/cpuset.cpus.effective',
            '/sys/fs/cgroup/cpuset.cpus',
            '/sys/fs/cgroup/cpuset/cpuset.cpus',
        ] as $path) {
            $value = $this->read($path);
            if ($value === null) {
                continue;
            }

            $count = self::parseCpuSet($value);
            if ($count !== null) {
                return $count;
            }
            $malformed = true;
        }

        // A malformed effective cpuset must not silently grant every host CPU.
        return $malformed ? 1 : null;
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

    private function quotaCpuCount(): ?int
    {
        $v2 = $this->read('/sys/fs/cgroup/cpu.max');
        if ($v2 !== null) {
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

                return $quota === false ? 1 : self::quotaToCpuCount($quota, $period);
            }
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
}
