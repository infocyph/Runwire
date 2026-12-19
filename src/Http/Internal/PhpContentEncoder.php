<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Enum\ContentCoding;
use ReflectionExtension;
use ReflectionFunction;
use RuntimeException;

/** @internal Incremental encoding through separately installed Brotli and Zstandard PHP extensions. */
final class PhpContentEncoder
{
    private readonly ReflectionFunction $add;

    private readonly int $finish;

    private readonly int $flush;

    private readonly bool $zstd;

    /** @var object|resource|null */
    private mixed $context;

    /** @throws \Throwable */
    public function __construct(ContentCoding $coding)
    {
        $this->zstd = $coding === ContentCoding::ZSTD;
        $name = $this->zstd ? 'zstd' : 'brotli';
        $this->flush = $this->zstd ? 0 : self::mode('BROTLI_FLUSH');
        $this->finish = $this->zstd ? 1 : self::mode('BROTLI_FINISH');
        // Choose low, bounded levels. Default dictionaries and user-supplied options are excluded.
        $functions = new ReflectionExtension($name)->getFunctions();
        $init = $functions[$name . '_compress_init'] ?? throw new RuntimeException('Optional PHP HTTP encoder cannot be initialized.');
        $this->add = $functions[$name . '_compress_add'] ?? throw new RuntimeException('Optional PHP HTTP encoder cannot be advanced.');
        $context = $init->invoke($this->zstd ? 1 : 4);
        if (!is_object($context) && !is_resource($context)) {
            throw new RuntimeException('Cannot initialize optional PHP HTTP encoder.');
        }
        $this->context = $context;
    }

    /** Detect only incremental compress APIs from the respective loaded extensions. */
    public static function available(ContentCoding $coding): bool
    {
        return match ($coding) {
            ContentCoding::ZSTD => extension_loaded('zstd') && function_exists('zstd_compress_init') && function_exists('zstd_compress_add'),
            ContentCoding::BROTLI => extension_loaded('brotli') && function_exists('brotli_compress_init')
                && function_exists('brotli_compress_add') && defined('BROTLI_FLUSH') && defined('BROTLI_FINISH'),
            default => false,
        };
    }

    /** Release the underlying PHP extension context. */
    public function close(): void
    {
        $this->context = null;
    }

    /**
     * Encode and flush a bounded input slice.
     * @throws \Throwable
     */
    public function push(string $bytes, bool $final): string
    {
        $operation = $this->zstd ? $final : ($final ? $this->finish : $this->flush);
        $encoded = $this->add->invoke($this->context, $bytes, $operation);
        if (!is_string($encoded)) {
            throw new RuntimeException('Optional PHP HTTP encoder failed.');
        }

        return $encoded;
    }

    /** @throws \RuntimeException */
    private static function mode(string $name): int
    {
        $value = constant($name);
        if (!is_int($value)) {
            throw new RuntimeException('Optional Brotli operation is unavailable.');
        }

        return $value;
    }
}
