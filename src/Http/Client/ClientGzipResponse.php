<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\Http\Headers;
use InflateContext;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Explicit gzip/identity response consumer; retains the original wire headers.
 * A bounded native input slice limits temporary inflate expansion independently
 * of the total decoded byte limit. No implicit Accept-Encoding negotiation.
 */
final class ClientGzipResponse
{
    private const int MAX_ENCODED_TURN_BYTES = 65_536;

    private const int NATIVE_INPUT_BYTES = 128;

    private readonly bool $headRequest;

    /** @var Closure(string):void */
    private readonly Closure $onBody;

    /** @var Closure(int,Headers):void */
    private readonly Closure $onHeaders;

    /** @var Closure(Headers):void */
    private readonly Closure $onTrailers;

    private ?InflateContext $context = null;

    private bool $decoding = false;

    private bool $finished = false;

    private bool $headersSeen = false;

    private int $received = 0;

    private bool $sawMember = false;

    /**
     * @param callable(int,Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(Headers):void $onTrailers
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        ClientRequest $request,
        callable $onHeaders,
        callable $onBody,
        callable $onTrailers,
        private readonly int $maxDecodedBytes = 16_777_216,
        private readonly int $maxDecodedTurnBytes = 1_048_576,
    ) {
        if ($maxDecodedBytes < 0 || $maxDecodedTurnBytes < 1) {
            throw new InvalidArgumentException('Gzip response byte and turn limits are invalid.');
        }
        if (!extension_loaded('zlib')) {
            throw new RuntimeException('Gzip response decoding requires the optional native zlib extension.');
        }
        $this->headRequest = strtoupper($request->method) === 'HEAD';
        $this->onHeaders = $onHeaders(...);
        $this->onBody = $onBody(...);
        $this->onTrailers = $onTrailers(...);
    }

    /**
     * Select exactly one supported representation before exposing its wire metadata.
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function headers(int $status, Headers $headers): void
    {
        if ($this->headersSeen || $this->finished) {
            throw new LogicException('Gzip response consumer is single-use.');
        }
        $this->headersSeen = true;
        if (!$this->headRequest && !in_array($status, [204, 304], true)) {
            $this->selectCoding($headers);
        }
        ($this->onHeaders)($status, $headers);
    }

    /** Supply this observer to any H1/H2 direct, pooled or policy client. */
    public function observer(): ClientResponseBodyObserver
    {
        return new ClientResponseBodyObserver($this->consume(...), $this->onTrailers, $this->finish(...));
    }

    /**
     * Bound each delivered wire turn before entering native zlib.
     * @throws \LogicException
     * @throws \RuntimeException
     */
    private function consume(string $bytes): void
    {
        if (!$this->headersSeen || $this->finished) {
            throw new LogicException('Gzip response body has no active headers.');
        }
        if (strlen($bytes) > self::MAX_ENCODED_TURN_BYTES) {
            throw new RuntimeException('Encoded response turn exceeds its byte budget.');
        }
        $turnRemaining = $this->maxDecodedTurnBytes;
        if (!$this->decoding) {
            $this->deliver($bytes, $turnRemaining);

            return;
        }

        $length = strlen($bytes);
        $offset = 0;
        while ($offset < $length) {
            $slice = substr($bytes, $offset, self::NATIVE_INPUT_BYTES);
            [$output, $consumed] = $this->inflate($slice);
            $offset += $consumed;
            $delivered = $this->deliver($output, $turnRemaining);
            if ($delivered === null) {
                return;
            }
            $turnRemaining -= $delivered;
        }
    }

    /** @throws \RuntimeException */
    private function deliver(string $bytes, int $turnRemaining): ?int
    {
        $length = strlen($bytes);
        if ($length > min($turnRemaining, $this->maxDecodedBytes - $this->received)) {
            throw new RuntimeException('Decoded response exceeds its total or per-turn byte budget.');
        }
        $this->received += $length;
        if ($length > 0) {
            ($this->onBody)($bytes);
        }

        return $this->finished ? null : $length;
    }

    /**
     * Validate end-of-member integrity before successful trailers or completion.
     * @throws \RuntimeException
     */
    private function finish(?Throwable $error): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $incomplete = !$this->headersSeen || ($this->decoding && (!$this->sawMember || $this->context !== null));
        $this->context = null;
        if ($error === null && $incomplete) {
            throw new RuntimeException('Truncated gzip response or missing valid member trailer.');
        }
    }

    /**
     * @return array{string,int}
     * @throws \RuntimeException
     */
    private function inflate(string $slice): array
    {
        $context = $this->context ?? $this->newContext();
        $before = inflate_get_read_len($context);
        // Only the native malformed-input warning is handled; application callbacks run outside this scope.
        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            $output = inflate_add($context, $slice, ZLIB_SYNC_FLUSH);
        } finally {
            restore_error_handler();
        }
        if ($output === false) {
            throw new RuntimeException('Invalid gzip response member.');
        }
        $consumed = inflate_get_read_len($context) - $before;
        if ($consumed < 1 || $consumed > strlen($slice)) {
            throw new RuntimeException('Gzip response decoder made invalid input progress.');
        }
        if (inflate_get_status($context) === ZLIB_STREAM_END) {
            $this->sawMember = true;
            $this->context = null;
        } elseif ($consumed !== strlen($slice)) {
            throw new RuntimeException('Gzip response decoder left unexpected input.');
        }

        return [$output, $consumed];
    }

    /** @throws \RuntimeException */
    private function newContext(): InflateContext
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            throw new RuntimeException('Unable to initialize gzip response decoding.');
        }

        return $this->context = $context;
    }

    /** @throws \RuntimeException */
    private function selectCoding(Headers $headers): void
    {
        $codings = $headers->all('content-encoding');
        if ($codings === []) {
            return;
        }
        if (count($codings) !== 1) {
            throw new RuntimeException('Ambiguous response content encoding.');
        }
        $coding = strtolower(trim($codings[0]));
        if ($coding === 'gzip') {
            $this->decoding = true;

            return;
        }
        if ($coding !== 'identity') {
            throw new RuntimeException('Unsupported response content encoding for gzip consumer.');
        }
    }
}
