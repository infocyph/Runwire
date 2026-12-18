<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop\Internal;

use Closure;
use Infocyph\Runwire\Internal\MonotonicTime;
use InvalidArgumentException;
use OverflowException;

/**
 * Maintains one-shot and repeating loop timers in a deadline-ordered heap.
 */
final class TimerQueue
{
    private const int COMPACTION_FLOOR = 64;

    /** @var array<int, array{id: int, deadline: int}> */
    private array $heap = [];

    /** @var array<int, array{deadline: int, interval: int, callback: Closure}> */
    private array $timers = [];

    /**
     * Add a one-shot timer.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function addDelay(int $id, float $seconds, Closure $callback): void
    {
        $this->add($id, $this->secondsToNanoseconds($seconds, true), 0, $callback);
    }

    /**
     * Add a repeating timer.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function addRepeat(int $id, float $seconds, Closure $callback): void
    {
        $interval = $this->secondsToNanoseconds($seconds, false);
        $this->add($id, $interval, $interval, $callback);
    }

    /**
     * Cancel a timer by handle.
     */
    public function cancel(int $id): bool
    {
        if (!isset($this->timers[$id])) {
            return false;
        }

        unset($this->timers[$id]);
        $this->compactIfNeeded();

        return true;
    }

    /**
     * Remove a completed one-shot timer.
     */
    public function consumeOneShot(int $id): void
    {
        unset($this->timers[$id]);
        if ($this->timers === []) {
            $this->heap = [];
        }
    }

    /**
     * Return the active timer count.
     */
    public function count(): int
    {
        return count($this->timers);
    }

    /**
     * Determine whether any timers remain active.
     */
    public function hasTimers(): bool
    {
        return $this->timers !== [];
    }

    /**
     * Return the next valid monotonic deadline in nanoseconds.
     */
    public function nextDeadline(): ?int
    {
        while (($entry = $this->peek()) !== null) {
            $timer = $this->timers[$entry['id']] ?? null;
            if ($timer !== null && $timer['deadline'] === $entry['deadline']) {
                return $entry['deadline'];
            }

            $this->pop();
        }

        return null;
    }

    /**
     * Advance a repeating timer to its next future deadline.
     * @throws \OverflowException
     */
    public function rescheduleRepeat(int $id): void
    {
        $timer = $this->timers[$id] ?? null;
        if ($timer === null || $timer['interval'] === 0) {
            return;
        }

        try {
            $deadline = $this->nextRepeatDeadline(
                previousDeadline: $timer['deadline'],
                interval: $timer['interval'],
                now: MonotonicTime::nowNanoseconds(),
            );
        } catch (OverflowException $error) {
            $this->cancel($id);

            throw $error;
        }
        $this->timers[$id]['deadline'] = $deadline;
        $this->push($id, $deadline);
    }

    /**
     * Remove and return the next timer due for execution.
     */
    public function takeNextDue(): ?int
    {
        $now = MonotonicTime::nowNanoseconds();

        while (($next = $this->peek()) !== null && $next['deadline'] <= $now) {
            $entry = $this->pop();
            if ($entry === null) {
                return null;
            }

            $timer = $this->timers[$entry['id']] ?? null;
            if ($timer !== null && $timer['deadline'] === $entry['deadline']) {
                return $entry['id'];
            }
        }

        return null;
    }

    /** @return array{deadline: int, interval: int, callback: Closure}|null */
    public function timer(int $id): ?array
    {
        return $this->timers[$id] ?? null;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    private function add(int $id, int $delay, int $interval, Closure $callback): void
    {
        $deadline = MonotonicTime::addNanoseconds(MonotonicTime::nowNanoseconds(), $delay);
        $this->timers[$id] = [
            'deadline' => $deadline,
            'interval' => $interval,
            'callback' => $callback,
        ];
        $this->push($id, $deadline);
    }

    private function compactIfNeeded(): void
    {
        if ($this->timers === []) {
            $this->heap = [];

            return;
        }
        $heapSize = count($this->heap);
        // A popped, executing timer remains in the live map until settlement.
        // The difference is therefore conservative, never a phantom tombstone.
        $stale = $heapSize - count($this->timers);
        if ($stale < self::COMPACTION_FLOOR || $stale < intdiv($heapSize, 2)) {
            return;
        }

        $live = [];
        foreach ($this->heap as $entry) {
            $timer = $this->timers[$entry['id']] ?? null;
            if ($timer !== null && $timer['deadline'] === $entry['deadline']) {
                $live[] = $entry;
            }
        }
        $this->heap = $live;
        unset($live);
        // Bottom-up heapify is linear; do not reinsert every retained entry.
        for ($index = intdiv(count($this->heap), 2) - 1; $index >= 0; --$index) {
            $this->siftDown($this->heap[$index], $index);
        }
    }

    /**
     * @param array{id: int, deadline: int} $left
     * @param array{id: int, deadline: int} $right
     */
    private function less(array $left, array $right): bool
    {
        return $left['deadline'] < $right['deadline']
            || ($left['deadline'] === $right['deadline'] && $left['id'] < $right['id']);
    }

    /**
     * @throws \OverflowException
     */
    private function nextRepeatDeadline(int $previousDeadline, int $interval, int $now): int
    {
        if ($previousDeadline > PHP_INT_MAX - $interval) {
            throw new OverflowException('Repeating timer deadline exceeds the platform integer range.');
        }

        $next = $previousDeadline + $interval;
        if ($next > $now) {
            return $next;
        }

        $missed = intdiv($now - $previousDeadline, $interval) + 1;
        if ($missed > intdiv(PHP_INT_MAX - $previousDeadline, $interval)) {
            throw new OverflowException('Repeating timer deadline exceeds the platform integer range.');
        }

        return $previousDeadline + ($missed * $interval);
    }

    /** @return array{id: int, deadline: int}|null */
    private function peek(): ?array
    {
        return $this->heap[0] ?? null;
    }

    /** @return array{id: int, deadline: int}|null */
    private function pop(): ?array
    {
        if ($this->heap === []) {
            return null;
        }

        $root = $this->heap[0];
        $last = array_pop($this->heap);
        if ($this->heap === []) {
            return $root;
        }

        $this->siftDown($last);

        return $root;
    }

    private function push(int $id, int $deadline): void
    {
        $entry = ['id' => $id, 'deadline' => $deadline];
        $index = count($this->heap);

        while ($index > 0) {
            $parent = intdiv($index - 1, 2);
            if (!$this->less($entry, $this->heap[$parent])) {
                break;
            }

            $this->heap[$index] = $this->heap[$parent];
            $index = $parent;
        }

        $this->heap[$index] = $entry;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    private function secondsToNanoseconds(float $seconds, bool $allowZero): int
    {
        if (!is_finite($seconds) || $seconds < 0 || (!$allowZero && $seconds <= 0)) {
            throw new InvalidArgumentException(
                $allowZero
                    ? 'Timer delay must be a finite non-negative number.'
                    : 'Repeating timer interval must be a finite positive number.',
            );
        }

        $nanoseconds = MonotonicTime::secondsToNanoseconds($seconds);
        if (!$allowZero && $nanoseconds === 0) {
            throw new InvalidArgumentException('Repeating timer interval is below timer resolution.');
        }

        return $nanoseconds;
    }

    /** @param array{id: int, deadline: int} $entry */
    private function siftDown(array $entry, int $index = 0): void
    {
        $size = count($this->heap);

        while (true) {
            $left = ($index * 2) + 1;
            if ($left >= $size) {
                break;
            }

            $right = $left + 1;
            $child = $left;
            if ($right < $size && $this->less($this->heap[$right], $this->heap[$left])) {
                $child = $right;
            }

            if (!$this->less($this->heap[$child], $entry)) {
                break;
            }

            $this->heap[$index] = $this->heap[$child];
            $index = $child;
        }

        $this->heap[$index] = $entry;
    }
}
