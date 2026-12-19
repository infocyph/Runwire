<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Enum\ContentCoding;
use ReflectionExtension;
use ReflectionFunction;
use RuntimeException;

/** @internal Bridges Runwire's bounded buffers to the optional native Brotli and Zstandard libraries. */
final class NativeContentCodec
{
    public const int MAX_OUTPUT_SLICE = 16_384;

    /** @var array<string,ReflectionFunction>|null */
    private static ?array $functions = null;

    private readonly ReflectionFunction $step;

    /** @var resource|null */
    private mixed $owner;

    /** @throws \Throwable */
    public function __construct(ContentCoding $coding, bool $encode)
    {
        $functions = self::functions();
        $open = $functions['runwire_native_codec_open'] ?? throw new RuntimeException('Native HTTP codec cannot be opened.');
        $this->step = $functions['runwire_native_codec_step'] ?? throw new RuntimeException('Native HTTP codec cannot be advanced.');
        $owner = $open->invoke($coding->value, $encode);
        if (!is_resource($owner)) {
            throw new RuntimeException('Native HTTP codec returned no context.');
        }
        $this->owner = $owner;
    }

    /**
     * Determine whether the native extension was built with the given codec.
     * @throws \Throwable
     */
    public static function available(ContentCoding $coding): bool
    {
        if (!extension_loaded('runwire_native') || !function_exists('runwire_native_codec_available')
            || !function_exists('runwire_native_codec_open') || !function_exists('runwire_native_codec_step')) {
            return false;
        }
        $functions = self::functions();

        return ($functions['runwire_native_codec_available'] ?? null)?->invoke($coding->value) === true;
    }

    /** Release the native handle once. */
    public function close(): void
    {
        $this->owner = null;
    }

    /**
     * Return output, consumed input bytes, end-of-frame indicator, and buffered-output indicator.
     * @return array{string, int, bool, bool}
     * @throws \Throwable
     */
    public function step(string $bytes, int $maxOutput, bool $final = false): array
    {
        $result = $this->step->invoke($this->owner, $bytes, $maxOutput, $final);
        if (!is_array($result) || !array_is_list($result) || count($result) !== 4
            || !is_string($result[0]) || !is_int($result[1]) || !is_bool($result[2]) || !is_bool($result[3])) {
            throw new RuntimeException('Invalid native HTTP codec result.');
        }

        return [$result[0], $result[1], $result[2], $result[3]];
    }

    /**
     * Bind the extension's fixed function table on first use in the current PHP execution.
     * @return array<string,ReflectionFunction>
     * @throws \ReflectionException
     */
    private static function functions(): array
    {
        return self::$functions ??= new ReflectionExtension('runwire_native')->getFunctions();
    }
}
