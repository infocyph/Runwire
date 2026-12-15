<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use LogicException;
use OverflowException;

/** @internal Shared physical capacity with oldest eligible partition admission. */
final class HttpPoolCapacity
{
    /** @var array<string,int> */
    private array $origins = [];

    /** @var array<string,HttpPoolPartition> */
    private array $partitions = [];

    /** @var array<string,HttpPoolPartition> */
    private array $pending = [];

    /** @var array<string,int> */
    private array $tenants = [];

    private int $used = 0;

    /** Initialize bounded physical quota dimensions. */
    public function __construct(
        private readonly int $maximum,
        private readonly int $perTenant,
        private readonly int $perOrigin,
    ) {}

    /** @throws \Throwable */
    public function acquire(HttpPoolPartition $partition): bool
    {
        $this->assertPartition($partition);
        $fresh = !isset($this->pending[$partition->key]);
        $this->pending[$partition->key] = $partition;
        foreach ($this->pending as $candidate) {
            if (!$this->fits($candidate->tenant, $candidate->origin, 1)) {
                continue;
            }
            if ($candidate !== $partition) {
                break;
            }
            $this->wakeOthers($partition);
            unset($this->pending[$partition->key]);
            ++$partition->connections;
            $this->charge($partition->tenant, $partition->origin, 1);

            return true;
        }
        if ($fresh) {
            $this->wakeOthers($partition);
        }

        return false;
    }

    /** @throws \Throwable */
    public function cancel(HttpPoolPartition $partition): void
    {
        if (isset($this->pending[$partition->key])) {
            unset($this->pending[$partition->key]);
            $this->wakeOthers($partition);
        }
    }

    /** @throws \LogicException */
    public function register(HttpPoolPartition $partition): void
    {
        if (isset($this->partitions[$partition->key])) {
            throw new LogicException('Dynamic HTTP partition is already registered.');
        }
        $this->partitions[$partition->key] = $partition;
    }

    /** @throws \Throwable */
    public function release(HttpPoolPartition $partition): void
    {
        $this->assertPartition($partition);
        if ($partition->connections === 0) {
            throw new LogicException('Dynamic HTTP permit released without ownership.');
        }
        --$partition->connections;
        $this->charge($partition->tenant, $partition->origin, -1);
        $this->wakeOthers($partition);
    }

    /** @throws \OverflowException */
    public function reserveFixed(string $tenant, string $origin, int $count): void
    {
        if (!$this->fits($tenant, $origin, $count)) {
            throw new OverflowException('HTTP session reservation quota exceeded.');
        }
        $this->charge($tenant, $origin, $count);
    }

    /** Idle slots yield only when another partition needs their capacity. */
    public function shouldYield(HttpPoolPartition $holder): bool
    {
        return array_any($this->pending, fn(HttpPoolPartition $candidate): bool => $candidate !== $holder && $this->blockedBy($candidate, $holder));
    }

    /** Return fixed reservations plus currently held dynamic physical permits. */
    public function used(): int
    {
        return $this->used;
    }

    /** @throws \LogicException */
    private function assertPartition(HttpPoolPartition $partition): void
    {
        if (($this->partitions[$partition->key] ?? null) !== $partition) {
            throw new LogicException('Unknown dynamic HTTP partition.');
        }
    }

    private function blockedBy(HttpPoolPartition $candidate, HttpPoolPartition $holder): bool
    {
        if ($this->fits($candidate->tenant, $candidate->origin, 1)) {
            return false;
        }
        $tenantFull = ($this->tenants[$candidate->tenant] ?? 0) === $this->perTenant;
        $originFull = ($this->origins[$candidate->origin] ?? 0) === $this->perOrigin;

        return (!$tenantFull && !$originFull)
            || ($tenantFull && $candidate->tenant === $holder->tenant)
            || ($originFull && $candidate->origin === $holder->origin);
    }

    private function charge(string $tenant, string $origin, int $delta): void
    {
        $this->used += $delta;
        $this->tenants[$tenant] = ($this->tenants[$tenant] ?? 0) + $delta;
        $this->origins[$origin] = ($this->origins[$origin] ?? 0) + $delta;
        if ($this->tenants[$tenant] === 0) {
            unset($this->tenants[$tenant]);
        }
        if ($this->origins[$origin] === 0) {
            unset($this->origins[$origin]);
        }
    }

    private function fits(string $tenant, string $origin, int $count): bool
    {
        return $count <= $this->maximum - $this->used
            && $count <= $this->perTenant - ($this->tenants[$tenant] ?? 0)
            && $count <= $this->perOrigin - ($this->origins[$origin] ?? 0);
    }

    /** @throws \Throwable */
    private function wakeOthers(HttpPoolPartition $source): void
    {
        if ($this->pending === []) {
            return;
        }
        $failure = null;
        foreach ($this->partitions as $partition) {
            if ($partition !== $source && ($partition->connections > 0 || isset($this->pending[$partition->key]))) {
                $failure = ConnectionCallbackDispatcher::retire($failure, $partition->wake(...));
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
