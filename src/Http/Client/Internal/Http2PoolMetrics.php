<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Network\Internal\PoolWaitMetrics;

/** @internal Optional bounded H2 pool admission and reuse accounting. */
final class Http2PoolMetrics
{
    private readonly PoolWaitMetrics $waits;

    private int $admissions = 0;

    private int $freshDialSlots = 0;

    private int $freshStreams = 0;

    private int $rejected = 0;

    private int $reuseHits = 0;

    private int $waiterOverflow = 0;

    /** Allocate the collector only for enabled pool instrumentation. */
    public function __construct()
    {
        $this->waits = new PoolWaitMetrics();
    }

    /** @return array<string,int|bool> */
    public static function disabled(): array
    {
        return [
            'enabled' => false, 'admissions' => 0, 'reuse_hits' => 0,
            'fresh_streams' => 0, 'fresh_dial_slots' => 0, 'rejected' => 0,
            'waiter_overflow' => 0, 'wait_samples' => 0, 'wait_total_ns' => 0, 'wait_max_ns' => 0,
        ];
    }

    /** Count a confirmed stream admission, distinguishing the first on a physical connection. */
    public function admit(Http2PoolSlot $slot): void
    {
        $this->admissions += min(1, PHP_INT_MAX - $this->admissions);
        if ($slot->admitted) {
            $this->reuseHits += min(1, PHP_INT_MAX - $this->reuseHits);
        } else {
            $this->freshStreams += min(1, PHP_INT_MAX - $this->freshStreams);
            $slot->admitted = true;
        }
    }

    /** Count a reserved physical dial slot, not a successful connection. */
    public function dial(): void
    {
        $this->freshDialSlots += min(1, PHP_INT_MAX - $this->freshDialSlots);
    }

    /** Record one terminal queue wait. */
    public function observe(?int $started): void
    {
        $this->waits->observe($started);
    }

    /** Count a queued request rejection or failed stream admission. */
    public function reject(): void
    {
        $this->rejected += min(1, PHP_INT_MAX - $this->rejected);
    }

    /**
     * Export only fixed counters and duration totals, never request or tenant identifiers.
     * @return array<string,int|bool>
     */
    public function snapshot(): array
    {
        return [
            'enabled' => true, 'admissions' => $this->admissions, 'reuse_hits' => $this->reuseHits,
            'fresh_streams' => $this->freshStreams, 'fresh_dial_slots' => $this->freshDialSlots,
            'rejected' => $this->rejected, 'waiter_overflow' => $this->waiterOverflow,
            ...$this->waits->snapshot(),
        ];
    }

    /** Capture the queue start only when metrics are enabled. */
    public function start(): int
    {
        return $this->waits->start();
    }

    /** Count refusal before queue admission. */
    public function waiterOverflow(): void
    {
        $this->waiterOverflow += min(1, PHP_INT_MAX - $this->waiterOverflow);
    }
}
