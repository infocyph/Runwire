<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

/** @internal Adaptive syscall chunk ceiling; does not own buffers or tick budgets. */
final class AdaptiveIoWindow
{
    private readonly int $minimum;

    private int $current;

    private function __construct(private readonly int $maximum)
    {
        $this->minimum = min(4_096, $maximum);
        $this->current = $this->minimum;
    }

    /** Allocate state only for explicitly enabled connections. */
    public static function create(bool $enabled, int $maximum): ?self
    {
        return $enabled ? new self($maximum) : null;
    }

    /** Return the current bounded syscall chunk size. */
    public function bytes(): int
    {
        return $this->current;
    }

    /** Learn only from full-window attempts, not from smaller external limits. */
    public function observe(int $attempted, int $completed): void
    {
        if ($attempted !== $this->current) {
            return;
        }
        if ($completed === $attempted) {
            $this->current += min($this->current, $this->maximum - $this->current);
        } elseif ($completed < intdiv($attempted, 2)) {
            $this->current = max($this->minimum, intdiv($this->current, 2));
        }
    }
}
