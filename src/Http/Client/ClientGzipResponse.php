<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Internal\GzipDecoder;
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
    private readonly bool $headRequest;

    /** @var Closure(string):void */
    private readonly Closure $onBody;

    /** @var Closure(int,Headers):void */
    private readonly Closure $onHeaders;

    /** @var Closure(Headers):void */
    private readonly Closure $onTrailers;

    private ?GzipDecoder $decoder = null;

    private bool $finished = false;

    private bool $headersSeen = false;

    private int $received = 0;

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
        if ($this->decoder !== null) {
            $this->decoder->push($bytes);

            return;
        }
        $length = strlen($bytes);
        if ($length > GzipDecoder::MAX_WIRE_TURN_BYTES
            || $length > min($this->maxDecodedTurnBytes, $this->maxDecodedBytes - $this->received)) {
            throw new RuntimeException('Decoded response exceeds its total or per-turn byte budget.');
        }
        $this->received += $length;
        if ($length > 0) {
            ($this->onBody)($bytes);
        }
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
        $decoder = $this->decoder;
        $this->decoder = null;
        if ($error === null && !$this->headersSeen) {
            throw new RuntimeException('Gzip response completed before its headers.');
        }
        $decoder?->finish($error);
    }

    /** @throws \RuntimeException */
    private function selectCoding(Headers $headers): void
    {
        $coding = ContentCoding::fromHeaders($headers);
        if ($coding === ContentCoding::GZIP) {
            $this->decoder = new GzipDecoder($this->onBody, $this->maxDecodedBytes, $this->maxDecodedTurnBytes);
        } elseif ($coding !== ContentCoding::IDENTITY) {
            throw new RuntimeException('Unsupported response content encoding for gzip consumer.');
        }
    }
}
