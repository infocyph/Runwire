<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use DeflateContext;
use Infocyph\Runwire\Http\Headers;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Single-use gzip upload with bounded native input and explicit producer readiness. */
final class ClientGzipUpload implements ClientBodyReadyInterface
{
    private bool $closed = false;

    private ?DeflateContext $context;

    private bool $finished = false;

    private string $pending = '';

    private int $received = 0;

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly ClientBodySourceInterface $source,
        private readonly int $maxInputBytes = 16_777_216,
    ) {
        if ($maxInputBytes < 0) {
            throw new InvalidArgumentException('Gzip upload input limit cannot be negative.');
        }
        if (!extension_loaded('zlib')) {
            throw new RuntimeException('Gzip upload requires the optional native zlib extension.');
        }
        $context = deflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            throw new RuntimeException('Unable to initialize gzip upload.');
        }
        $this->context = $context;
    }

    /** Discard encoder state on terminal transport retirement, without replaying the source. */
    public function close(): void
    {
        $this->finished = $this->eof();
        $this->closed = true;
        $this->context = null;
        $this->pending = '';
    }

    /** Report whether all encoded bytes have been consumed. */
    #[\Override]
    public function eof(): bool
    {
        return $this->finished && $this->pending === '';
    }

    /**
     * Produce at most the requested bytes; a starved source remains nonblocking.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        if ($maxBytes < 0) {
            throw new InvalidArgumentException('Maximum gzip read length cannot be negative.');
        }
        if ($this->closed && !$this->finished) {
            throw new RuntimeException('Gzip upload has been retired.');
        }
        if ($maxBytes === 0 || $this->eof()) {
            return '';
        }

        try {
            if ($this->pending === '') {
                $this->encode();
            }
            $bytes = substr($this->pending, 0, $maxBytes);
            $this->pending = substr($this->pending, strlen($bytes));

            return $bytes;
        } catch (Throwable $error) {
            $this->close();

            throw $error;
        }
    }

    /**
     * Forward readiness from an opted-in producer and release the compressor on unsubscribe.
     * @param callable():void $ready
     * @return Closure():void
     * @throws \Throwable
     */
    #[\Override]
    public function subscribeReadable(callable $ready): Closure
    {
        try {
            $unsubscribe = $this->source instanceof ClientBodyReadyInterface
                ? $this->source->subscribeReadable($ready)
                : null;
        } catch (Throwable $error) {
            $this->close();

            throw $error;
        }

        return function () use (&$unsubscribe): void {
            $release = $unsubscribe;
            $unsubscribe = null;
            $this->close();
            $release?->__invoke();
        };
    }

    /** Return source trailers only after the gzip representation ends. */
    #[\Override]
    public function trailers(): ?Headers
    {
        return $this->eof() ? $this->source->trailers() : null;
    }

    /** @throws \RuntimeException */
    private function encode(): void
    {
        $context = $this->context;
        if ($context === null) {
            throw new RuntimeException('Gzip upload is no longer writable.');
        }
        $remaining = $this->maxInputBytes - $this->received;
        $allowance = min(4_096, max(1, $remaining));
        $input = $this->source->eof() ? '' : $this->source->read($allowance);
        if ($this->closed) {
            throw new RuntimeException('Gzip upload was retired during producer read.');
        }
        $length = strlen($input);
        if ($length > min($remaining, $allowance)) {
            throw new RuntimeException('Gzip upload exceeds its input or producer-read bound.');
        }
        $this->received += $length;
        $final = $this->source->eof();
        if ($input === '' && !$final) {
            return;
        }
        $output = deflate_add($context, $input, $final ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
        if ($output === false) {
            throw new RuntimeException('Native gzip encoding failed.');
        }
        $this->pending = $output;
        if ($final) {
            $this->context = null;
            $this->finished = true;
        }
    }
}
