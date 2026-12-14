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
        $directories = CgroupHierarchy::verifiedDirectories($this->read(...));
        if ($directories === null) {
            return null;
        }
        $headroom = null;
        foreach ($directories as $directory) {
            $limit = $this->read($directory . '/memory.max');
            if ($limit === 'max') {
                continue;
            }
            $maximum = self::parseBytes($limit);
            $current = self::parseBytes($this->read($directory . '/memory.current'));
            if ($maximum === null || $current === null) {
                return null;
            }
            $available = max(0, $maximum - $current);
            $headroom = $headroom === null ? $available : min($headroom, $available);
        }

        return $headroom;
    }

    private static function parseBytes(?string $value): ?int
    {
        if ($value === null || $value === '' || strspn($value, '0123456789') !== strlen($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return is_int($number) ? $number : null;
    }

    private function read(string $path): ?string
    {
        $value = ($this->reader)($path);

        return is_string($value) ? trim($value) : null;
    }
}
