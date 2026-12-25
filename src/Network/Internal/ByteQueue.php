<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use InvalidArgumentException;
use OverflowException;

/**
 * Stores byte chunks with efficient front reads, discards, and compaction.
 */
final class ByteQueue
{
    private const int COMPACT_HEAD = 64;

    private int $bytes = 0;

    /** @var array<int, string> */
    private array $chunks = [];

    private int $crlfScanIndex = 0;

    private int $crlfScannedBytes = 0;

    private int $head = 0;

    private int $headOffset = 0;

    /**
     * Create a queue optionally metered by a shared byte budget.
     */
    public function __construct(private readonly ?ByteBudget $budget = null) {}

    /**
     * Release any queued bytes still charged to the shared budget.
     */
    public function __destruct()
    {
        $this->budget?->release($this->bytes);
        $this->bytes = 0;
    }

    /**
     * Append non-empty bytes to the queue.
     * @throws \OverflowException
     */
    public function append(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }
        $length = strlen($bytes);
        if ($this->budget !== null && !$this->budget->reserve($length)) {
            throw new OverflowException('Shared queued-byte budget is exhausted.');
        }
        $this->chunks[] = $bytes;
        $this->bytes += $length;
    }

    /**
     * Return remaining shared budget capacity, or PHP_INT_MAX when unmetered.
     */
    public function budgetAvailable(): int
    {
        return $this->budget?->available() ?? PHP_INT_MAX;
    }

    /**
     * Return the total queued byte count.
     */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * Remove all queued bytes.
     */
    public function clear(): void
    {
        $this->budget?->release($this->bytes);
        $this->chunks = [];
        $this->crlfScanIndex = 0;
        $this->head = 0;
        $this->headOffset = 0;
        $this->bytes = 0;
    }

    /**
     * Discard an exact number of bytes from the front.
     * @throws \InvalidArgumentException
     */
    public function discard(int $bytes): void
    {
        if ($bytes < 0 || $bytes > $this->bytes) {
            throw new InvalidArgumentException('Discard length exceeds queued bytes.');
        }
        if ($bytes === 0) {
            return;
        }
        if ($bytes === $this->bytes) {
            $this->clear();

            return;
        }
        $available = strlen($this->chunks[$this->head]) - $this->headOffset;
        if ($bytes <= $available) {
            $this->consumeHead($bytes, $available);

            return;
        }

        $this->crlfScanIndex = 0;
        $remaining = $bytes;
        while ($remaining > 0 && isset($this->chunks[$this->head])) {
            $available = strlen($this->chunks[$this->head]) - $this->headOffset;
            if ($remaining < $available) {
                $this->headOffset += $remaining;
                $remaining = 0;

                break;
            }
            $remaining -= $available;
            unset($this->chunks[$this->head]);
            ++$this->head;
            $this->headOffset = 0;
        }
        $discarded = $bytes - $remaining;
        $this->bytes -= $discarded;
        $this->budget?->release($discarded);
        $this->compact();
    }

    /**
     * Find the first CRLF without joining chunks or consuming their budget.
     * Offsets are relative to the logical queue head, including a split CRLF.
     * An unsuccessful search resumes at newly appended chunks until consumption.
     */
    public function firstCrlfOffset(): ?int
    {
        $index = max($this->head, $this->crlfScanIndex);
        $resuming = $index > $this->head;
        $total = $resuming ? $this->crlfScannedBytes : 0;
        $offset = $resuming ? 0 : $this->headOffset;
        $previousCr = $resuming && str_ends_with($this->chunks[$index - 1], "\r");
        while (isset($this->chunks[$index])) {
            $chunk = $this->chunks[$index];
            if ($previousCr && $chunk[$offset] === "\n") {
                return $total - 1;
            }
            $position = strpos($chunk, "\r\n", $offset);
            if ($position !== false) {
                return $total + $position - $offset;
            }
            $total += strlen($chunk) - $offset;
            $previousCr = str_ends_with($chunk, "\r");
            $offset = 0;
            ++$index;
        }
        $this->crlfScanIndex = $index;
        $this->crlfScannedBytes = $total;

        return null;
    }

    /**
     * Return up to the requested bytes from the front without consuming them.
     */
    public function front(int $maxBytes): string
    {
        if ($maxBytes <= 0 || $this->bytes === 0 || !isset($this->chunks[$this->head])) {
            return '';
        }
        $chunk = $this->chunks[$this->head];
        $available = strlen($chunk) - $this->headOffset;
        $length = min($maxBytes, $available);

        return $this->headOffset === 0 && $length === $available
            ? $chunk
            : substr($chunk, $this->headOffset, $length);
    }

    /**
     * Coalesce only a short head with bounded adjacent chunks for a single queued write.
     * Never consumes or reserves queue bytes; retain the no-copy path for large heads.
     */
    public function frontBatch(int $maxBytes): string
    {
        $front = $this->front($maxBytes);
        $length = strlen($front);
        $limit = min($maxBytes, $this->bytes, 16_384);
        if ($length === 0 || $length >= 1_024 || $length >= $limit) {
            return $front;
        }

        $end = $this->head + 16;
        for ($index = $this->head + 1; $length < $limit && $index < $end && isset($this->chunks[$index]); ++$index) {
            $chunk = $this->chunks[$index];
            $remaining = $limit - $length;
            $take = min($remaining, strlen($chunk));
            $front .= $take === strlen($chunk) ? $chunk : substr($chunk, 0, $take);
            $length += $take;
        }

        return $front;
    }

    /**
     * Determine whether the queue contains no bytes.
     */
    public function isEmpty(): bool
    {
        return $this->bytes === 0;
    }

    /**
     * Return up to the requested queued bytes without consuming them.
     * @throws \InvalidArgumentException
     */
    public function peek(int $maxBytes = PHP_INT_MAX): string
    {
        if ($maxBytes < 0) {
            throw new InvalidArgumentException('Maximum peek bytes cannot be negative.');
        }
        if ($maxBytes === 0 || $this->bytes === 0) {
            return '';
        }

        $remaining = min($maxBytes, $this->bytes);
        // Most reads inspect a single buffered chunk: skip a temporary parts array.
        if ($remaining <= strlen($this->chunks[$this->head]) - $this->headOffset) {
            return $this->front($remaining);
        }

        if ($remaining === $this->bytes && $this->headOffset === 0) {
            return implode('', $this->chunks);
        }

        $parts = [];
        $index = $this->head;
        $offset = $this->headOffset;
        while ($remaining > 0 && isset($this->chunks[$index])) {
            $chunk = $this->chunks[$index];
            $available = strlen($chunk) - $offset;
            $take = min($remaining, $available);
            $parts[] = $offset === 0 && $take === $available
                ? $chunk
                : substr($chunk, $offset, $take);
            $remaining -= $take;
            ++$index;
            $offset = 0;
        }

        return implode('', $parts);
    }

    /**
     * Consume and return up to the requested number of bytes.
     * @throws \InvalidArgumentException
     */
    public function read(int $maxBytes): string
    {
        if ($maxBytes < 0) {
            throw new InvalidArgumentException('Maximum read bytes cannot be negative.');
        }
        if ($maxBytes === 0 || $this->bytes === 0) {
            return '';
        }

        $remaining = min($maxBytes, $this->bytes);
        $chunk = $this->chunks[$this->head];
        $available = strlen($chunk) - $this->headOffset;
        if ($remaining <= $available) {
            $result = substr($chunk, $this->headOffset, $remaining);
            $this->consumeHead($remaining, $available);

            return $result;
        }

        if ($remaining === $this->bytes && $this->headOffset === 0) {
            $result = implode('', $this->chunks);
            $this->clear();

            return $result;
        }

        return $this->readChunks($remaining);
    }

    private function compact(): void
    {
        if ($this->bytes === 0) {
            $this->clear();

            return;
        }
        if ($this->head < self::COMPACT_HEAD || $this->head * 2 < $this->head + count($this->chunks)) {
            return;
        }
        $this->chunks = array_values($this->chunks);
        $this->head = 0;
    }

    /** Advance within the current chunk or retire it after an exact-length consumption. */
    private function consumeHead(int $bytes, int $available): void
    {
        if ($bytes === $this->bytes) {
            $this->clear();

            return;
        }

        $this->crlfScanIndex = 0;
        $this->bytes -= $bytes;
        $this->budget?->release($bytes);
        if ($bytes < $available) {
            $this->headOffset += $bytes;

            return;
        }

        unset($this->chunks[$this->head]);
        ++$this->head;
        $this->headOffset = 0;
        $this->compact();
    }

    /** Consume a partial or offset chunk sequence with aggregate accounting. */
    private function readChunks(int $remaining): string
    {
        $this->crlfScanIndex = 0;
        $requested = $remaining;
        $parts = [];
        while ($remaining > 0 && isset($this->chunks[$this->head])) {
            $chunk = $this->chunks[$this->head];
            $available = strlen($chunk) - $this->headOffset;
            $take = min($remaining, $available);
            $parts[] = $this->headOffset === 0 && $take === $available
                ? $chunk
                : substr($chunk, $this->headOffset, $take);

            $this->headOffset += $take;
            $this->bytes -= $take;
            if ($this->headOffset === strlen($chunk)) {
                unset($this->chunks[$this->head]);
                ++$this->head;
                $this->headOffset = 0;
            }
            $remaining -= $take;
        }

        // Account the aggregate read only once and defer compaction until the
        // end of the batch rather than re-scanning on each consumed chunk.
        $this->budget?->release($requested - $remaining);
        $this->compact();

        return implode('', $parts);
    }
}
