<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Closure;
use DeflateContext;
use RuntimeException;
use Throwable;

/** @internal Owns one gzip compressor and its cumulative input and output limits. */
final class GzipEncoder implements ContentEncoder
{
    private ?DeflateContext $context;

    private int $inputBytes = 0;

    /** @var Closure(): void|null */
    private ?Closure $release;

    private int $wireBytes = 0;

    /**
     * @param Closure(): void|null $release
     * @throws \Throwable
     */
    public function __construct(
        private readonly int $maxInputBytes,
        private readonly int $maxWireBytes = PHP_INT_MAX,
        ?Closure $release = null,
    ) {
        try {
            $context = deflate_init(ZLIB_ENCODING_GZIP);
            if ($context === false) {
                throw new RuntimeException('Unable to initialize gzip encoding.');
            }
            $this->context = $context;
        } catch (Throwable $error) {
            $release?->__invoke();

            throw $error;
        }
        $this->release = $release;
    }

    /** Release a compressor abandoned by its transfer owner. */
    public function __destruct()
    {
        $this->close();
    }

    /** Free the native compressor on either completion or abandonment. */
    #[\Override]
    public function close(): void
    {
        $this->context = null;
        $release = $this->release;
        $this->release = null;
        $release?->__invoke();
    }

    /**
     * Encode a bounded slice and optionally commit the representation trailer.
     * @throws \RuntimeException
     */
    #[\Override]
    public function push(string $input, bool $final = false): string
    {
        $context = $this->context;
        $length = strlen($input);
        if ($context === null || $length > min(self::MAX_INPUT_SLICE, $this->maxInputBytes - $this->inputBytes)) {
            $this->close();

            throw new RuntimeException('Gzip input exceeds its byte budget or is no longer writable.');
        }
        $output = deflate_add($context, $input, $final ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
        if ($output === false || strlen($output) > $this->maxWireBytes - $this->wireBytes) {
            $this->close();

            throw new RuntimeException('Gzip output exceeds its byte budget or native encoding failed.');
        }
        $this->inputBytes += $length;
        $this->wireBytes += strlen($output);
        if ($final) {
            $this->close();
        }

        return $output;
    }
}
