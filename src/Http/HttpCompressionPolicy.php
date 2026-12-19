<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Closure;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Internal\AcceptEncoding;
use Infocyph\Runwire\Http\Internal\NativeContentCodec;
use Infocyph\Runwire\Http\Internal\PhpContentEncoder;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use InvalidArgumentException;
use RuntimeException;

/** Explicit streaming content policy with separate encoder and decoder capability. */
final readonly class HttpCompressionPolicy
{
    private ByteBudget $contexts;

    /** @var list<ContentCoding> */
    private array $decodable;

    /** @var list<ContentCoding> */
    private array $encodable;

    private ByteBudget $memory;

    /**
     * $codings sets the server preference for equally weighted peer codings.
     * @param list<ContentCoding> $codings
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function __construct(
        public int $minimumDecodedBytes = 1024,
        public int $maxWireBytes = 16_777_216,
        public int $maxDecodedBytes = 16_777_216,
        public int $maxDecodedTurnBytes = 1_048_576,
        public int $maxExpansionRatio = 64,
        public int $maxConcurrentContexts = 16,
        public array $codings = [ContentCoding::ZSTD, ContentCoding::BROTLI, ContentCoding::GZIP],
        public int $maxNativeContextBytes = 67_108_864,
    ) {
        self::assertByteLimits($minimumDecodedBytes, $maxWireBytes, $maxDecodedBytes, $maxDecodedTurnBytes);
        if ($maxExpansionRatio < 1 || $maxExpansionRatio > 1024
            || $maxConcurrentContexts < 1 || $maxConcurrentContexts > 128
            || $maxNativeContextBytes < 1 || $maxNativeContextBytes > 1_073_741_824) {
            throw new InvalidArgumentException('HTTP compression admission limits are invalid.');
        }
        $this->contexts = new ByteBudget($this->maxConcurrentContexts);
        $this->memory = new ByteBudget($this->maxNativeContextBytes);
        [$this->encodable, $this->decodable] = self::availableCodings($this->codings, $this->maxNativeContextBytes);
    }

    /** Report whether this policy has a bounded decoder for the coding. */
    public function canDecode(ContentCoding $coding): bool
    {
        return $coding === ContentCoding::IDENTITY || in_array($coding, $this->decodable, true);
    }

    /** Report whether this policy has an encoder for the coding. */
    public function canEncode(ContentCoding $coding): bool
    {
        return $coding === ContentCoding::IDENTITY || in_array($coding, $this->encodable, true);
    }

    /**
     * Return the configured and installed codings this client can safely decode.
     * @return list<ContentCoding>
     */
    public function decodedCodings(): array
    {
        return $this->decodable;
    }

    /**
     * Reserve a codec before its native allocation. Share this policy across the relevant worker or route.
     * @internal
     * @return Closure(): void
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function reserveContext(ContentCoding $coding, bool $encoding): Closure
    {
        if ($coding === ContentCoding::IDENTITY || !($encoding ? $this->canEncode($coding) : $this->canDecode($coding))) {
            throw new RuntimeException('Requested HTTP content codec is unavailable.');
        }
        $bytes = self::contextBytes($coding);
        if (!$this->contexts->reserve(1)) {
            throw new RuntimeException('HTTP content policy has no free codec capacity.');
        }
        if (!$this->memory->reserve($bytes)) {
            $this->contexts->release(1);

            throw new RuntimeException('HTTP content policy has no free native memory capacity.');
        }

        $active = true;

        return function () use (&$active, $bytes): void {
            if ($active) {
                $active = false;
                $this->memory->release($bytes);
                $this->contexts->release(1);
            }
        };
    }

    /**
     * Negotiate a safe available coding. A null result means the peer rejected every permitted representation.
     * @throws \InvalidArgumentException
     */
    public function selectResponse(Headers $requestHeaders, bool $eligible, ?int $decodedLength = null): ?ContentCoding
    {
        if ($decodedLength !== null && $decodedLength < 0) {
            throw new InvalidArgumentException('HTTP response representation length cannot be negative.');
        }

        $canEncode = $eligible && ($decodedLength ?? 0) >= $this->minimumDecodedBytes
            && ($decodedLength ?? 0) <= $this->maxDecodedBytes;

        return AcceptEncoding::select($requestHeaders, $canEncode ? $this->encodable : []);
    }

    /** @throws \InvalidArgumentException */
    private static function assertByteLimits(int $minimum, int $wire, int $decoded, int $turn): void
    {
        if ($minimum < 0 || $minimum > $decoded || $wire < 1 || $wire > 1_073_741_824
            || $decoded < 1 || $decoded > 1_073_741_824 || $turn < 1 || $turn > $decoded) {
            throw new InvalidArgumentException('HTTP compression byte limits are invalid.');
        }
    }

    /**
     * @param list<ContentCoding> $codings
     * @return array{list<ContentCoding>, list<ContentCoding>}
     * @throws \Throwable
     */
    private static function availableCodings(array $codings, int $memory): array
    {
        $seen = [];
        $encoders = [];
        $decoders = [];
        foreach ($codings as $coding) {
            if ($coding === ContentCoding::IDENTITY || isset($seen[$coding->value])) {
                throw new InvalidArgumentException('HTTP compression preference must contain unique compressed codings.');
            }
            $seen[$coding->value] = true;
            if (self::contextBytes($coding) > $memory) {
                continue;
            }
            [$encode, $decode] = self::capability($coding);
            if ($encode) {
                $encoders[] = $coding;
            }
            if ($decode) {
                $decoders[] = $coding;
            }
        }

        return [$encoders, $decoders];
    }

    /**
     * @return array{bool, bool}
     * @throws \Throwable
     */
    private static function capability(ContentCoding $coding): array
    {
        if ($coding === ContentCoding::GZIP) {
            return [
                extension_loaded('zlib') && function_exists('deflate_init') && function_exists('deflate_add'),
                extension_loaded('zlib') && function_exists('inflate_init') && function_exists('inflate_add')
                    && function_exists('inflate_get_read_len') && function_exists('inflate_get_status'),
            ];
        }
        $available = NativeContentCodec::available($coding);

        return [$available || PhpContentEncoder::available($coding), $available];
    }

    private static function contextBytes(ContentCoding $coding): int
    {
        return $coding === ContentCoding::GZIP ? 524_288 : 25_165_824;
    }
}
