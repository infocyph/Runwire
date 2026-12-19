<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Closure;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Internal\AcceptEncoding;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use InvalidArgumentException;
use RuntimeException;

/** Explicit bounded gzip policy for use at an authorized HTTP representation boundary. */
final readonly class HttpGzipPolicy
{
    private const int CODEC_RESERVATION_BYTES = 524_288;

    private ByteBudget $contexts;

    private bool $gzipAvailable;

    /** @throws \InvalidArgumentException */
    public function __construct(
        public int $minimumDecodedBytes = 1024,
        public int $maxWireBytes = 16_777_216,
        public int $maxDecodedBytes = 16_777_216,
        public int $maxDecodedTurnBytes = 1_048_576,
        public int $maxExpansionRatio = 64,
        public int $maxConcurrentContexts = 16,
    ) {
        if ($minimumDecodedBytes < 0 || $minimumDecodedBytes > $maxDecodedBytes
            || $maxWireBytes < 1 || $maxWireBytes > 1_073_741_824
            || $maxDecodedBytes < 1 || $maxDecodedBytes > 1_073_741_824
            || $maxDecodedTurnBytes < 1 || $maxDecodedTurnBytes > $maxDecodedBytes
            || $maxExpansionRatio < 1 || $maxExpansionRatio > 1024
            || $maxConcurrentContexts < 1 || $maxConcurrentContexts > 128) {
            throw new InvalidArgumentException('HTTP gzip policy limits are invalid.');
        }
        $this->gzipAvailable = extension_loaded('zlib') && function_exists('deflate_init') && function_exists('deflate_add')
            && function_exists('inflate_init') && function_exists('inflate_add')
            && function_exists('inflate_get_read_len') && function_exists('inflate_get_status');
        $this->contexts = new ByteBudget($maxConcurrentContexts * self::CODEC_RESERVATION_BYTES);
    }

    /**
     * Reject an explicitly selected gzip operation if the native codec is unavailable.
     * @throws \RuntimeException
     */
    public function requireGzip(): void
    {
        if (!$this->gzipAvailable) {
            throw new RuntimeException('HTTP gzip requires the optional native zlib capability.');
        }
    }

    /**
     * Reserve native state before creating a codec owned by this policy.
     * @internal
     * @return Closure(): void
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function reserveContext(): Closure
    {
        $this->requireGzip();
        if (!$this->contexts->reserve(self::CODEC_RESERVATION_BYTES)) {
            throw new RuntimeException('HTTP gzip policy has no free codec capacity.');
        }

        $active = true;

        return function () use (&$active): void {
            if ($active) {
                $active = false;
                $this->contexts->release(self::CODEC_RESERVATION_BYTES);
            }
        };
    }

    /**
     * Negotiate only when the application has classified the response as safe to compress.
     * A null result means the peer rejected all safe representations.
     * @throws \InvalidArgumentException
     */
    public function selectResponse(Headers $requestHeaders, bool $eligible, ?int $decodedLength = null): ?ContentCoding
    {
        if ($decodedLength !== null && $decodedLength < 0) {
            throw new InvalidArgumentException('HTTP response representation length cannot be negative.');
        }

        $gzipEligible = $eligible && $this->gzipAvailable
            && ($decodedLength ?? 0) >= $this->minimumDecodedBytes
            && ($decodedLength ?? 0) <= $this->maxDecodedBytes;

        return AcceptEncoding::select($requestHeaders, $gzipEligible);
    }

    /** Report whether a verified codec is installed for an opted-in representation. */
    public function supportsGzip(): bool
    {
        return $this->gzipAvailable;
    }
}
