<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use InvalidArgumentException;
use RuntimeException;

/** Explicit bounded gzip policy for use at an authorized HTTP representation boundary. */
final readonly class HttpGzipPolicy
{
    private bool $gzipAvailable;

    /** @throws \InvalidArgumentException */
    public function __construct(
        public int $minimumDecodedBytes = 1024,
        public int $maxWireBytes = 16_777_216,
        public int $maxDecodedBytes = 16_777_216,
        public int $maxDecodedTurnBytes = 1_048_576,
        public int $maxExpansionRatio = 64,
    ) {
        if ($minimumDecodedBytes < 0 || $minimumDecodedBytes > $maxDecodedBytes
            || $maxWireBytes < 1 || $maxWireBytes > 1_073_741_824
            || $maxDecodedBytes < 1 || $maxDecodedBytes > 1_073_741_824
            || $maxDecodedTurnBytes < 1 || $maxDecodedTurnBytes > $maxDecodedBytes
            || $maxExpansionRatio < 1 || $maxExpansionRatio > 1024) {
            throw new InvalidArgumentException('HTTP gzip policy limits are invalid.');
        }
        $this->gzipAvailable = extension_loaded('zlib') && function_exists('deflate_init') && function_exists('deflate_add')
            && function_exists('inflate_init') && function_exists('inflate_add')
            && function_exists('inflate_get_read_len') && function_exists('inflate_get_status');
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

    /** Report whether a verified codec is installed for an opted-in representation. */
    public function supportsGzip(): bool
    {
        return $this->gzipAvailable;
    }
}
