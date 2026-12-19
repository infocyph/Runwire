<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Closure;
use InflateContext;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use RuntimeException;
use Throwable;

/** @internal Owns the native state of one gzip representation and publishes bounded slices. */
final class GzipDecoder
{
    public const int MAX_WIRE_TURN_BYTES = 65_536;

    private const int NATIVE_INPUT_BYTES = 128;

    private ?InflateContext $context = null;

    private bool $finished = false;

    private int $members = 0;

    private int $received = 0;

    /** @var Closure(): void|null */
    private ?Closure $release;

    private int $wireBytes = 0;

    /**
     * @param Closure(string): void $consumer
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly Closure $consumer,
        private readonly int $maxDecodedBytes,
        private readonly int $maxDecodedTurnBytes,
        private readonly ?HttpCompressionPolicy $policy = null,
    ) {
        $this->release = $policy?->reserveContext(ContentCoding::GZIP, false);
    }

    /** Release a decoder abandoned before terminal verification. */
    public function __destruct()
    {
        $this->retire();
    }

    /** @throws \RuntimeException */
    public function finish(?Throwable $error = null): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $incomplete = $this->members === 0 || $this->context !== null;
        $this->retire();
        if ($error === null && $incomplete) {
            throw new RuntimeException('Truncated gzip representation or missing valid member trailer.');
        }
    }

    /** @throws \RuntimeException */
    public function push(string $bytes): void
    {
        $wireLength = strlen($bytes);
        if ($this->isFinished() || $wireLength > min(self::MAX_WIRE_TURN_BYTES, ($this->policy->maxWireBytes ?? PHP_INT_MAX) - $this->wireBytes)) {
            throw new RuntimeException('Gzip input exceeds its wire budget or has already ended.');
        }
        $before = $this->wireBytes;
        $this->wireBytes += $wireLength;
        $turnRemaining = $this->maxDecodedTurnBytes;

        for ($offset = 0; $offset < $wireLength && !$this->isFinished();) {
            [$output, $consumed] = $this->inflate(substr($bytes, $offset, self::NATIVE_INPUT_BYTES));
            $offset += $consumed;
            $turnRemaining -= $this->deliver($output, $turnRemaining, $before + $offset);
        }
    }

    /** @throws \RuntimeException */
    private function deliver(string $bytes, int $turnRemaining, int $wireConsumed): int
    {
        $length = strlen($bytes);
        $maxTotal = $this->policy === null
            ? $this->maxDecodedBytes
            : min($this->maxDecodedBytes, max(1024, $wireConsumed * $this->policy->maxExpansionRatio));
        if ($length > min($turnRemaining, $maxTotal - $this->received)) {
            throw new RuntimeException('Gzip output exceeds its size, expansion or per-turn budget.');
        }
        $this->received += $length;
        if ($length > 0) {
            ($this->consumer)($bytes);
        }

        return $length;
    }

    /**
     * @return array{string, int}
     * @throws \RuntimeException
     */
    private function inflate(string $slice): array
    {
        $context = $this->context ?? $this->newContext();
        $before = inflate_get_read_len($context);
        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            $decoded = inflate_add($context, $slice, ZLIB_SYNC_FLUSH);
        } finally {
            restore_error_handler();
        }
        if ($decoded === false) {
            throw new RuntimeException('Invalid gzip member.');
        }
        $consumed = inflate_get_read_len($context) - $before;
        if ($consumed < 1 || $consumed > strlen($slice)) {
            throw new RuntimeException('Gzip decoder made invalid input progress.');
        }
        if (inflate_get_status($context) === ZLIB_STREAM_END) {
            ++$this->members;
            $this->context = null;
        } elseif ($consumed !== strlen($slice)) {
            throw new RuntimeException('Gzip decoder left unexpected input.');
        }

        return [$decoded, $consumed];
    }

    private function isFinished(): bool
    {
        return $this->finished;
    }

    /** @throws \RuntimeException */
    private function newContext(): InflateContext
    {
        if ($this->policy !== null && $this->members >= 128) {
            throw new RuntimeException('Gzip representation exceeded its member budget.');
        }
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            throw new RuntimeException('Unable to initialize gzip decoding.');
        }

        return $this->context = $context;
    }

    private function retire(): void
    {
        $this->context = null;
        $release = $this->release;
        $this->release = null;
        $release?->__invoke();
    }
}
