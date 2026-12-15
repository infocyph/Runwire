<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime;

use Closure;
use Infocyph\Runwire\Runtime\Internal\CgroupHierarchy;
use Infocyph\Runwire\Runtime\Internal\KernelResourceReader;

/** Optional Linux cgroup v2 memory headroom sampler for periodic capacity decisions. */
final readonly class CgroupMemoryPressureProbe
{
    /** @var Closure(string): ?string */
    private Closure $reader;

    /**
     * Use native bounded reads or an injected resource reader.
     * @param callable(string): ?string|null $reader
     */
    public function __construct(?callable $reader = null)
    {
        $this->reader = $reader === null ? KernelResourceReader::read(...) : $reader(...);
    }

    /**
     * Return the minimum finite ancestor headroom, or null when not measurable.
     * This is charged cgroup memory, not PHP heap, RSS or guaranteed free memory.
     */
    public function headroomBytes(): ?int
    {
        return $this->sampleHeadroom(false);
    }

    /**
     * Return headroom before either a finite memory.high or memory.max boundary.
     * A high boundary is a reclaim/throttling threshold, not a hard memory limit.
     */
    public function pressureHeadroomBytes(): ?int
    {
        return $this->sampleHeadroom(true);
    }

    private static function parseBytes(?string $value): ?int
    {
        if ($value === null || $value === '' || strspn($value, '0123456789') !== strlen($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return is_int($number) ? $number : null;
    }

    /** @return int|string|null */
    private static function tightestLimit(?string $maximum, ?string $high): int|string|null
    {
        $hard = $maximum === 'max' ? PHP_INT_MAX : self::parseBytes($maximum);
        $soft = $high === 'max' ? PHP_INT_MAX : self::parseBytes($high);
        if ($hard === null || $soft === null) {
            return null;
        }

        return $maximum === 'max' && $high === 'max' ? 'max' : min($hard, $soft);
    }

    private function read(string $path): ?string
    {
        $value = ($this->reader)($path);

        return is_string($value) ? trim($value) : null;
    }

    private function sampleHeadroom(bool $includeHigh): ?int
    {
        $directories = CgroupHierarchy::verifiedDirectories($this->read(...));
        if ($directories === null) {
            return null;
        }
        $headroom = null;
        foreach ($directories as $directory) {
            $maximum = $this->read($directory . '/memory.max');
            $high = $includeHigh ? $this->read($directory . '/memory.high') : 'max';
            $limit = self::tightestLimit($maximum, $high);
            if ($limit === null) {
                return null;
            }
            if ($limit === 'max') {
                continue;
            }

            $current = self::parseBytes($this->read($directory . '/memory.current'));
            if ($current === null) {
                return null;
            }
            $available = max(0, $limit - $current);
            $headroom = $headroom === null ? $available : min($headroom, $available);
        }

        return $headroom;
    }
}
