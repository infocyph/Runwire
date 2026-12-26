<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Closure;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use ReflectionExtension;
use ReflectionFunction;
use RuntimeException;
use Throwable;

/** @internal One bounded encoder with an explicit policy reservation. */
final class ExtensionContentEncoder implements ContentEncoder
{
    private readonly ReflectionFunction $add;

    private readonly bool|int $finish;

    private readonly bool|int $flush;

    /** @var object|resource|null */
    private mixed $context = null;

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
            $zstd = $coding === ContentCoding::ZSTD;
            $name = $zstd ? 'zstd' : 'brotli';
            $this->flush = $zstd ? false : self::brotliMode('BROTLI_FLUSH');
            $this->finish = $zstd ? true : self::brotliMode('BROTLI_FINISH');
            $functions = new ReflectionExtension($name)->getFunctions();
            $init = $functions[$name . '_compress_init'] ?? throw new RuntimeException('Optional PHP HTTP encoder cannot be initialized.');
            $this->add = $functions[$name . '_compress_add'] ?? throw new RuntimeException('Optional PHP HTTP encoder cannot be advanced.');
            // Low, fixed levels bound context usage. The encoder accepts no custom dictionary.
            $context = $init->invoke($zstd ? 1 : 4);
            if (!is_object($context) && !is_resource($context)) {
                throw new RuntimeException('Cannot initialize optional PHP HTTP encoder.');
            }
            $this->context = $context;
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

    /** Detect the incremental APIs in the loaded Brotli and Zstandard extensions. */
    public static function available(ContentCoding $coding): bool
    {
        return match ($coding) {
            ContentCoding::ZSTD => extension_loaded('zstd') && function_exists('zstd_compress_init') && function_exists('zstd_compress_add'),
            ContentCoding::BROTLI => extension_loaded('brotli') && function_exists('brotli_compress_init')
                && function_exists('brotli_compress_add') && defined('BROTLI_FLUSH') && defined('BROTLI_FINISH'),
            default => false,
        };
    }

    /** Release native state before releasing codec admission. */
    #[\Override]
    public function close(): void
    {
        $this->context = null;
        $release = $this->release;
        $this->release = null;
        $release?->__invoke();
    }

    /** @throws \Throwable */
    #[\Override]
    public function push(string $input, bool $final = false): string
    {
        $bytes = strlen($input);
        if ($this->context === null || $bytes > min(self::MAX_INPUT_SLICE, $this->remainingDecoded)) {
            $this->close();

            throw new RuntimeException('HTTP encoder input exceeds its budget or has already ended.');
        }

        try {
            $encoded = $this->add->invoke($this->context, $input, $final ? $this->finish : $this->flush);
            if (!is_string($encoded)) {
                throw new RuntimeException('Optional PHP HTTP encoder failed.');
            }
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

    /** @throws \RuntimeException */
    private static function brotliMode(string $name): int
    {
        $value = constant($name);
        if (!is_int($value)) {
            throw new RuntimeException('Optional Brotli operation is unavailable.');
        }

        return $value;
    }
}
