<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Closure;

/** Shares estimated in-flight expansion costs across memory-aware worker groups. */
final class AutoscaleMemoryAdmission
{
    /** @var array<string, array<int, int>> */
    private array $reservations = [];

    /** @var Closure(string, int): bool|null */
    private ?Closure $settled = null;

    /**
     * Bind the existing supervisor's authoritative slot lifecycle query.
     * @param callable(string, int): bool $settled
     */
    public function bind(callable $settled): void
    {
        $this->settled = Closure::fromCallable($settled);
    }

    /**
     * Compute affordable capacity using the shared outstanding reservations.
     * @param array<mixed> $metrics
     * @return array{limit:int,workerBytes:int}|null
     */
    public function capacity(array $metrics, int $current, bool $memoryAware): ?array
    {
        if (!$memoryAware) {
            return ['limit' => 1_024, 'workerBytes' => 0];
        }
        $headroom = $metrics['memoryHeadroomBytes'] ?? null;
        $workerBytes = $metrics['workerMemoryBytes'] ?? null;
        if (!is_int($headroom) || $headroom < 0 || !is_int($workerBytes) || $workerBytes < 1) {
            return null;
        }
        $available = $this->unreserved($headroom);

        return ['limit' => $current + min(1_024 - $current, intdiv($available, $workerBytes)), 'workerBytes' => $workerBytes];
    }

    /** Release only lifecycle-settled reservations before reading fresh headroom. */
    public function reconcile(): void
    {
        $settled = $this->settled;
        if ($settled === null) {
            return;
        }
        foreach ($this->reservations as $group => $slots) {
            foreach (array_keys($slots) as $slot) {
                if ($settled($group, $slot)) {
                    unset($this->reservations[$group][$slot]);
                }
            }
            if ($this->reservations[$group] === []) {
                unset($this->reservations[$group]);
            }
        }
    }

    /** Reserve estimated costs before publishing an expanded desired topology. */
    public function reserve(string $group, int $current, int $target, int $workerBytes): void
    {
        if ($workerBytes === 0 || $this->settled === null) {
            return;
        }
        for ($slot = $current; $slot < $target; ++$slot) {
            $this->reservations[$group][$slot] = max($workerBytes, $this->reservations[$group][$slot] ?? 0);
        }
    }

    private function unreserved(int $headroom): int
    {
        foreach ($this->reservations as $slots) {
            foreach ($slots as $bytes) {
                if ($bytes >= $headroom) {
                    return 0;
                }
                $headroom -= $bytes;
            }
        }

        return $headroom;
    }
}
