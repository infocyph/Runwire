<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Closure;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use RuntimeException;
use Throwable;

/** @internal Decodes Brotli and Zstandard with bounded native input, output, and lifetime. */
final class NativeContentDecoder
{
    private ?NativeContentCodec $codec = null;

    private int $decoded = 0;

    private bool $frameEnded = false;

    private int $frames = 0;

    /** @var Closure(): void|null */
    private ?Closure $release;

    private int $wireBytes = 0;

    /**
     * @param Closure(string): void $consumer
     * @throws \Throwable
     */
    public function __construct(
        private readonly ContentCoding $coding,
        private readonly HttpCompressionPolicy $policy,
        private readonly Closure $consumer,
    ) {
        $this->release = $policy->reserveContext($coding, false);

        try {
            $this->codec = new NativeContentCodec($coding, false);
        } catch (Throwable $error) {
            $this->retire();

            throw $error;
        }
    }

    /** Release a decoder abandoned by its owner. */
    public function __destruct()
    {
        $this->retire();
    }

    /**
     * Complete the representation only at a validated frame boundary.
     * @throws \RuntimeException
     */
    public function finish(?Throwable $error = null): void
    {
        if ($this->codec === null) {
            return;
        }
        $this->retire();
        if ($error === null && !$this->frameEnded) {
            throw new RuntimeException('HTTP compressed representation ended before a valid frame boundary.');
        }
    }

    /**
     * Decode one bounded input turn.
     * @throws \Throwable
     */
    public function push(string $bytes): void
    {
        $length = strlen($bytes);
        if ($length > min(ContentEncoder::MAX_INPUT_SLICE, $this->policy->maxWireBytes - $this->wireBytes)) {
            throw new RuntimeException('HTTP decoder input exceeds its wire budget.');
        }
        $offset = 0;
        $remaining = $this->policy->maxDecodedTurnBytes;
        do {
            $codec = $this->activeCodec();
            $capacity = min(NativeContentCodec::MAX_OUTPUT_SLICE, $remaining + 1, $this->policy->maxDecodedBytes - $this->decoded + 1);
            [$decoded, $consumed, $ended, $more] = $codec->step(substr($bytes, $offset), $capacity);
            $offset += $consumed;
            $this->wireBytes += $consumed;
            $this->frameEnded = $ended;
            $this->frames += (int) $ended;
            $remaining -= $this->deliver($decoded, $remaining);
            if ($consumed === 0 && $decoded === '' && ($more || $offset < $length)) {
                throw new RuntimeException('HTTP decoder made no input or output progress.');
            }
        } while ($more || $offset < $length);
    }

    /** @throws \RuntimeException */
    private function activeCodec(): NativeContentCodec
    {
        if ($this->codec === null || $this->frames >= 128 || ($this->frameEnded && $this->coding === ContentCoding::BROTLI)) {
            throw new RuntimeException('HTTP decoder is retired or encountered unexpected additional input.');
        }

        return $this->codec;
    }

    /** @throws \RuntimeException */
    private function deliver(string $bytes, int $turnRemaining): int
    {
        $length = strlen($bytes);
        $decodedLimit = min($this->policy->maxDecodedBytes, max(1024, $this->wireBytes * $this->policy->maxExpansionRatio));
        if ($length > min($turnRemaining, $decodedLimit - $this->decoded)) {
            throw new RuntimeException('HTTP decoder output exceeds its byte, expansion or per-turn budget.');
        }
        $this->decoded += $length;
        if ($length > 0) {
            ($this->consumer)($bytes);
        }

        return $length;
    }

    private function retire(): void
    {
        $this->codec?->close();
        $this->codec = null;
        $release = $this->release;
        $this->release = null;
        $release?->__invoke();
    }
}
