<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Internal\FramePayload;
use Infocyph\Runwire\Http\Internal\ContentLengthParser;
use Infocyph\Runwire\Http\Internal\RequestHeaderValidator;
use Infocyph\Runwire\Http\Internal\ResponseSemantics;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * @internal One bounded HTTP/2 response stream for an explicit odd client stream ID; transport and flow credit
 * remain the caller's responsibility. Server push is not supported.
 */
final class Http2ClientResponseParser
{
    private readonly Decoder $decoder;

    private bool $awaitingContinuation = false;

    private int $bodyBytes = 0;

    private bool $done = false;

    private bool $duplex = false;

    private bool $endStreamOnHeaders = false;

    private ?int $expectedBodyBytes = null;

    private string $headerBlock = '';

    private bool $headersSeen = false;

    private int $informationalCount = 0;

    private ?Headers $trailers = null;

    /**
     * Create an independently bounded response-stream decoder and callback gate.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly int $maxHeaderBlockBytes = 65_536,
        private readonly int $maxBodyBytes = 1_048_576,
        private readonly int $streamId = 1,
        ?Decoder $sharedDecoder = null,
        private readonly bool $headRequest = false,
    ) {
        if ($maxHeaderBlockBytes < 1 || $maxHeaderBlockBytes > 1_048_576
            || $maxBodyBytes < 0 || $maxBodyBytes > 16_777_216
            || $streamId < 1 || $streamId > 0x7FFF_FFFF || $streamId % 2 === 0) {
            throw new InvalidArgumentException('HTTP/2 client response memory limits are invalid.');
        }

        $this->decoder = $sharedDecoder ?? new Decoder(maxHeaderListBytes: $maxHeaderBlockBytes);
    }

    /**
     * Decode in-flight header blocks after a local reset without publishing a response.
     * HPACK state remains connection-owned even after stream callbacks are released.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function discardHeaders(Frame $frame): bool
    {
        if ($this->done || $frame->streamId !== $this->streamId) {
            throw new RuntimeException('Unexpected terminal or foreign retired HTTP/2 stream.');
        }
        match ($frame->knownType()) {
            FrameType::HEADERS => $this->headers($frame, null),
            FrameType::CONTINUATION => $this->continuation($frame, null),
            default => throw new RuntimeException('Expected a retired HTTP/2 header frame.'),
        };

        return $this->done;
    }

    /** Response ownership terminates only after validated END_STREAM. */
    public function done(): bool
    {
        return $this->done;
    }

    /**
     * Decode one validated response-stream frame; no incomplete header block escapes.
     *
     * @param callable(int,Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @throws \RuntimeException
     */
    public function push(Frame $frame, callable $onHeaders, callable $onBody): void
    {
        $terminalControl = $this->duplex && in_array($frame->knownType(), [FrameType::RST_STREAM, FrameType::WINDOW_UPDATE], true);
        if (($this->done && !$terminalControl) || $frame->streamId !== $this->streamId) {
            throw new RuntimeException('Unexpected terminal or foreign HTTP/2 response stream.');
        }
        if ($this->awaitingContinuation && $frame->knownType() !== FrameType::CONTINUATION) {
            throw new RuntimeException('HTTP/2 frame interleaved with an incomplete header block.');
        }

        match ($frame->knownType()) {
            FrameType::HEADERS => $this->headers($frame, $onHeaders),
            FrameType::CONTINUATION => $this->continuation($frame, $onHeaders),
            FrameType::DATA => $this->data($frame, $onBody),
            FrameType::RST_STREAM => $this->reset($frame),
            FrameType::WINDOW_UPDATE => $this->windowUpdate($frame),
            FrameType::PRIORITY => $this->priority($frame),
            null => null, // Unknown bounded H2 extension stream frames are ignored.
            default => throw new RuntimeException('Unsupported HTTP/2 response stream frame.'),
        };
    }

    /** Validated trailing field section, available only after END_STREAM. */
    public function trailers(): ?Headers
    {
        return $this->trailers;
    }

    /** Successful extended CONNECT switches from HTTP content to flow-controlled tunnel bytes. */
    public function useDuplexBody(): void
    {
        $this->duplex = true;
    }

    /**
     * @throws \RuntimeException
     */
    private function appendHeader(string $fragment): void
    {
        if (strlen($fragment) > $this->maxHeaderBlockBytes - strlen($this->headerBlock)) {
            throw new RuntimeException('HTTP/2 response header block exceeds configured memory limit.');
        }
        $this->headerBlock .= $fragment;
    }

    /**
     * @throws \RuntimeException
     */
    private function assertCompleteBody(): void
    {
        if ($this->expectedBodyBytes !== null && $this->bodyBytes !== $this->expectedBodyBytes) {
            throw new RuntimeException('HTTP/2 response Content-Length mismatch.');
        }
    }

    /** @throws \RuntimeException */
    private function assertDataLength(int $bytes): void
    {
        if ($this->headRequest && $bytes > 0) {
            throw new RuntimeException('HTTP/2 HEAD response must not contain body bytes.');
        }
        if ($bytes > $this->maxBodyBytes - $this->bodyBytes) {
            throw new RuntimeException('HTTP/2 response body exceeds configured memory limit.');
        }
        if ($this->expectedBodyBytes !== null && $bytes > $this->expectedBodyBytes - $this->bodyBytes) {
            throw new RuntimeException('HTTP/2 response content exceeds its declared or permitted length.');
        }
    }

    /**
     * @param (callable(int,Headers):void)|null $onHeaders
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function completeHeaders(?callable $onHeaders): void
    {
        $pairs = $this->decoder->decode($this->headerBlock);
        $this->headerBlock = '';
        if ($onHeaders === null) {
            $this->done = $this->endStreamOnHeaders;

            return;
        }
        if ($this->headersSeen) {
            $this->completeTrailers($pairs);

            return;
        }
        $this->completeResponseHead($pairs, $onHeaders);
    }

    /**
     * @param list<array{0:string,1:string}> $pairs
     * @param callable(int,Headers):void $onHeaders
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function completeResponseHead(array $pairs, callable $onHeaders): void
    {
        $status = null;
        $normal = [];
        $regularSeen = false;
        foreach ($pairs as [$name, $value]) {
            if ($name === ':status' && !$regularSeen && $status === null
                && preg_match('/^[1-5][0-9]{2}$/D', $value) === 1) {
                $status = (int) $value;

                continue;
            }
            if (str_starts_with($name, ':') || $name !== strtolower($name) || $value !== trim($value, " \t")
                || in_array($name, ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'], true)) {
                throw new RuntimeException('HTTP/2 response contains invalid pseudo or connection headers.');
            }
            $regularSeen = true;
            $normal[] = new HeaderField($name, $value);
        }
        if ($status === null) {
            throw new RuntimeException('HTTP/2 response requires a :status pseudo-header.');
        }

        $headers = new Headers($normal);
        if ($status < 200) {
            ResponseSemantics::assertInformational($status, $headers, $this->endStreamOnHeaders, ++$this->informationalCount);

            return;
        }
        $this->expectedBodyBytes = $this->contentLength($headers, $status);
        if ($this->endStreamOnHeaders) {
            $this->assertCompleteBody();
            $this->done = true;
        }
        $this->headersSeen = true;
        ($onHeaders)($status, $headers);
    }

    /**
     * @param list<array{0:string,1:string}> $pairs
     * @throws \RuntimeException
     */
    private function completeTrailers(array $pairs): void
    {
        if ($this->duplex) {
            throw new \Infocyph\Runwire\Http\Http2\Internal\StreamError($this->streamId, ErrorCode::PROTOCOL_ERROR, 'HTTP/2 WebSocket streams do not carry HTTP trailers.');
        }
        $this->assertCompleteBody();
        $this->trailers = new RequestHeaderValidator('HTTP/2')->trailers($pairs);
        $this->done = true;
    }

    /**
     * @throws \RuntimeException
     */
    private function contentLength(Headers $headers, int $status): ?int
    {
        $lengths = $headers->all('content-length');
        if (count($lengths) > 1) {
            throw new RuntimeException('Ambiguous HTTP/2 response Content-Length.');
        }

        try {
            $length = isset($lengths[0]) ? ContentLengthParser::parse($lengths[0]) : null;
            ResponseSemantics::assertContentLength($status, $length);
        } catch (Throwable $error) {
            throw new RuntimeException('Invalid HTTP/2 response Content-Length.', 0, $error);
        }
        if (ResponseSemantics::suppressesBody($this->headRequest, $status)) {
            return 0;
        }
        if ($length !== null && $length > $this->maxBodyBytes) {
            throw new RuntimeException('HTTP/2 response Content-Length exceeds configured memory limit.');
        }

        return $length;
    }

    /**
     * @param (callable(int,Headers):void)|null $onHeaders
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function continuation(Frame $frame, ?callable $onHeaders): void
    {
        if (!$this->awaitingContinuation || ($frame->flags & ~0x4) !== 0) {
            throw new RuntimeException('HTTP/2 orphan CONTINUATION or invalid flags.');
        }
        $this->appendHeader($frame->payload);
        if ($frame->hasFlag(0x4)) {
            $this->awaitingContinuation = false;
            $this->completeHeaders($onHeaders);
        }
    }

    /**
     * @param callable(string):void $onBody
     * @throws \RuntimeException
     */
    private function data(Frame $frame, callable $onBody): void
    {
        if (!$this->headersSeen || ($frame->flags & ~0x9) !== 0) {
            throw new RuntimeException('HTTP/2 DATA requires complete headers and supported flags.');
        }
        $data = $frame->hasFlag(0x8) ? FramePayload::paddedData($frame)[0] : $frame->payload;
        $bytes = strlen($data);
        if (!$this->duplex) {
            $this->assertDataLength($bytes);
            $this->bodyBytes += $bytes;
        }
        if ($frame->hasFlag(0x1)) {
            $this->assertCompleteBody();
        }
        if ($bytes > 0) {
            ($onBody)($data);
        }
        if ($frame->hasFlag(0x1)) {
            $this->done = true;
        }
    }

    /**
     * @param (callable(int,Headers):void)|null $onHeaders
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function headers(Frame $frame, ?callable $onHeaders): void
    {
        if ($this->awaitingContinuation || ($frame->flags & ~0x2D) !== 0) {
            throw new RuntimeException('HTTP/2 duplicate HEADERS or unsupported flags.');
        }
        if ($onHeaders !== null && $this->headersSeen && !$frame->hasFlag(0x1)) {
            throw new RuntimeException('HTTP/2 response trailers must end the stream.');
        }
        $this->endStreamOnHeaders = $frame->hasFlag(0x1);
        $this->appendHeader(FramePayload::headersFragment($frame));
        $this->awaitingContinuation = !$frame->hasFlag(0x4);
        if (!$this->awaitingContinuation) {
            $this->completeHeaders($onHeaders);
        }
    }

    /**
     * Validate legacy PRIORITY frame shape without scheduling it as response data.
     * @throws \RuntimeException
     */
    private function priority(Frame $frame): void
    {
        if ($frame->flags !== 0 || strlen($frame->payload) !== 5) {
            throw new RuntimeException('HTTP/2 PRIORITY requires exactly five payload bytes.');
        }
        $dependency = unpack('Nstream', substr($frame->payload, 0, 4));
        $id = $dependency['stream'] ?? null;
        if (!is_int($id) || ($id & 0x7FFF_FFFF) === $frame->streamId) {
            throw new RuntimeException('HTTP/2 PRIORITY cannot depend on its own stream.');
        }
    }

    /**
     * Terminate this stream on a valid peer reset; sibling streams are unaffected.
     * @throws \RuntimeException
     */
    private function reset(Frame $frame): void
    {
        if ($frame->flags !== 0 || strlen($frame->payload) !== 4) {
            throw new RuntimeException('HTTP/2 RST_STREAM must have four error-code bytes and no flags.');
        }
        $decoded = unpack('Nerror', $frame->payload);
        $error = $decoded['error'] ?? null;
        if (!is_int($error)) {
            throw new RuntimeException('HTTP/2 RST_STREAM has an invalid error code.');
        }
        $this->done = true;

        throw new RuntimeException('HTTP/2 peer RST_STREAM reset with code ' . $error . '.');
    }

    /**
     * GET/HEAD has no request body; validate but do not consume peer write credit.
     * @throws \RuntimeException
     */
    private function windowUpdate(Frame $frame): void
    {
        if ($frame->flags !== 0 || strlen($frame->payload) !== 4) {
            throw new RuntimeException('HTTP/2 stream WINDOW_UPDATE requires four bytes without flags.');
        }
        $decoded = unpack('Ncredit', $frame->payload);
        $credit = $decoded['credit'] ?? null;
        if (!is_int($credit) || ($credit & 0x7FFF_FFFF) === 0) {
            throw new RuntimeException('HTTP/2 stream WINDOW_UPDATE increment must be nonzero.');
        }
    }
}
