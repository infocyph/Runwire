<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\Http\Headers;

/** The explicit, single-use 4.2 gzip upload entry point. */
final class ClientGzipUpload implements ClientBodyReadyInterface
{
    private readonly ClientCompressedUpload $upload;

    private bool $closed = false;

    /** @throws \Throwable */
    public function __construct(
        private readonly ClientBodySourceInterface $source,
        private readonly int $maxInputBytes = 16_777_216,
    ) {
        $this->upload = $this->openUpload();
    }

    /** Discard encoder state without replaying the source. */
    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->upload->close();
        }
    }

    /** Report whether all encoded bytes have been consumed. */
    #[\Override]
    public function eof(): bool
    {
        return $this->upload->eof();
    }

    /**
     * Read at most the requested gzip bytes, without blocking on producer readiness.
     * @throws \Throwable
     */
    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        return $this->upload->read($maxBytes);
    }

    /**
     * Forward readiness and release encoder state on unsubscription.
     * @param callable(): void $ready
     * @return Closure(): void
     * @throws \Throwable
     */
    #[\Override]
    public function subscribeReadable(callable $ready): Closure
    {
        return $this->upload->subscribeReadable($ready);
    }

    /** Return the source trailers after the gzip representation ends. */
    #[\Override]
    public function trailers(): ?Headers
    {
        return $this->upload->trailers();
    }

    /** @throws \Throwable */
    private function openUpload(): ClientCompressedUpload
    {
        return ClientCompressedUpload::legacyGzip($this->source, $this->maxInputBytes);
    }
}
