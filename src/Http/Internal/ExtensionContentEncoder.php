<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Closure;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use RuntimeException;
use Throwable;

/** @internal One bounded encoder with an explicit policy reservation. */
final class ExtensionContentEncoder implements ContentEncoder
{
    private ?NativeContentCodec $native = null;

    private ?PhpContentEncoder $php = null;

    /** @var Closure(): void|null */
    private ?Closure $release;

    private int $remainingDecoded;

    private int $remainingWire;

    /** @throws \Throwable */
    public function __construct(ContentCoding $coding, HttpCompressionPolicy $policy)
    {
        $this->remainingDecoded = $policy->maxDecodedBytes;
        $this->remainingWire = $policy->maxWireBytes;
        $this->release = $policy->reserveContext($coding, true);

        try {
            if (NativeContentCodec::available($coding)) {
                $this->native = new NativeContentCodec($coding, true);
            } else {
                $this->php = new PhpContentEncoder($coding);
            }
        } catch (Throwable $error) {
            $this->close();

            throw $error;
        }
    }

    /** Refund reservations when the transfer owner is abandoned. */
    public function __destruct()
    {
        $this->close();
    }

    /** Release native state before releasing codec admission. */
    #[\Override]
    public function close(): void
    {
        $this->native?->close();
        $this->native = null;
        $this->php?->close();
        $this->php = null;
        $release = $this->release;
        $this->release = null;
        $release?->__invoke();
    }

    /** @throws \Throwable */
    #[\Override]
    public function push(string $input, bool $final = false): string
    {
        $bytes = strlen($input);
        if ($this->release === null || $bytes > min(self::MAX_INPUT_SLICE, $this->remainingDecoded)) {
            $this->close();

            throw new RuntimeException('HTTP encoder input exceeds its budget or has already ended.');
        }

        try {
            $encoded = $this->php?->push($input, $final) ?? $this->nativeSlice($input, $final);
            if ($bytes > 0 && $encoded === '') {
                throw new RuntimeException('HTTP encoder did not flush its bounded input slice.');
            }
            $this->remainingDecoded -= $bytes;
            $this->remainingWire -= strlen($encoded);
            if ($this->remainingWire < 0) {
                throw new RuntimeException('HTTP encoder output exceeds its wire byte budget.');
            }
        } catch (Throwable $error) {
            $this->close();

            throw $error;
        }
        if ($final) {
            $this->close();
        }

        return $encoded;
    }

    /** @throws \Throwable */
    private function nativeSlice(string $input, bool $final): string
    {
        $native = $this->native ?? throw new RuntimeException('HTTP encoder has no native context.');
        [$encoded, $consumed, $ended, $more] = $native->step($input, NativeContentCodec::MAX_OUTPUT_SLICE, $final);
        if ($more || $ended !== $final || $consumed !== strlen($input)) {
            throw new RuntimeException('Native HTTP encoder did not complete its bounded input slice.');
        }

        return $encoded;
    }
}
