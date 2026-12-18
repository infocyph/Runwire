<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Closure;
use Infocyph\Runwire\Runtime\Internal\NativeDescriptorBudget;
use InvalidArgumentException;
use LogicException;
use OverflowException;

/** Optional shared, periodically refreshed outbound socket admission budget. */
final class OutboundDescriptorBudget
{
    private readonly int $ownerPid;

    /** @var Closure():?array{limit:int,open:int} */
    private readonly Closure $sample;

    /** @var array<int,true> */
    private array $active = [];

    private int $nextId = 1;

    private ?int $remaining = null;

    /**
     * Construct a budget without performing kernel I/O until refresh is explicitly called.
     * @param callable():?array{limit:int,open:int}|null $sample
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly int $maxSockets,
        private readonly int $reserve,
        ?callable $sample = null,
    ) {
        if ($maxSockets < 1 || $maxSockets > 65_536 || $reserve < 1) {
            throw new InvalidArgumentException('Outbound socket limit must be 1–65536 and reserve positive.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new \RuntimeException('Unable to establish descriptor budget process ownership.');
        }
        $this->ownerPid = $pid;
        $this->sample = $sample === null ? NativeDescriptorBudget::snapshot(...) : $sample(...);
    }

    /**
     * Reserve one socket before opening it; no kernel reads on this path.
     * @internal Used by Dialer.
     * @throws \LogicException
     * @throws \OverflowException
     */
    public function acquire(): int
    {
        $this->assertOwner();
        if ($this->remaining === null || $this->remaining < 1 || $this->nextId === PHP_INT_MAX) {
            throw new OverflowException('Outbound descriptor capacity exhausted or unavailable.');
        }
        $id = $this->nextId++;
        $this->active[$id] = true;
        --$this->remaining;

        return $id;
    }

    /** Return the number of pending and established owned sockets. */
    public function activeCount(): int
    {
        return count($this->active);
    }

    /** Return currently available sampled slots, or null when unavailable. */
    public function available(): ?int
    {
        return $this->remaining === null ? null : max(0, $this->remaining);
    }

    /**
     * Refresh from finite process soft limit and current descriptor count.
     * Unavailable or inconsistent samples revoke expansion until the next valid sample.
     * @throws \LogicException
     */
    public function refresh(): bool
    {
        $this->assertOwner();
        $this->remaining = null;
        $snapshot = ($this->sample)();
        if ($snapshot === null || $snapshot['limit'] < 1 || $snapshot['open'] < count($this->active)) {
            return false;
        }
        $headroom = $snapshot['limit'] - $snapshot['open'];
        $available = $headroom < PHP_INT_MIN + $this->reserve ? PHP_INT_MIN : $headroom - $this->reserve;
        $this->remaining = min($this->maxSockets - count($this->active), $available);

        return true;
    }

    /**
     * Return one owned reservation exactly once after socket closure.
     * @internal Used by Dialer and established connection close.
     * @throws \LogicException
     */
    public function release(int $id): void
    {
        $this->assertOwner();
        if (!isset($this->active[$id])) {
            return;
        }
        unset($this->active[$id]);
        if ($this->remaining !== null) {
            $this->remaining = min($this->maxSockets - count($this->active), $this->remaining + 1);
        }
    }

    /** @throws \LogicException */
    private function assertOwner(): void
    {
        if (getmypid() !== $this->ownerPid) {
            throw new LogicException('Descriptor budgets cannot cross a fork; create them in the worker.');
        }
    }
}
