<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Http\Http2\Internal\FramePayload;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * @internal Connection-scoped H2 request/response stream state, without socket ownership.
 *
 * The transport must verify TLS/ALPN, feed frames in wire order and own its
 * deadlines, write budget and connection shutdown.
 */
final class Http2ClientMultiplexSession
{
    private readonly Decoder $decoder;

    private readonly Http2ClientHandshake $handshake;

    private readonly Http2ClientUploadFlow $uploads;

    private ?string $authority = null;

    private bool $closed = false;

    private ?int $continuationStreamId = null;

    private int $lastStreamId = -1;

    /** @var array<int, Http2ClientResponseParser> */
    private array $retired = [];

    private bool $started = false;

    /**
     * @var array<int, array{
     *   response:Http2ClientResponseParser,
     *   consumer:Http2ResponseConsumer, headers:Closure, body:Closure, complete:Closure
     * }>
     */
    private array $streams = [];

    /**
     * Construct a bounded protocol-only session with no implicit socket ownership.
     * @throws \InvalidArgumentException
     */
    public function __construct(private readonly int $maxStreams = 16)
    {
        if ($maxStreams < 1 || $maxStreams > 32) {
            throw new InvalidArgumentException('H2 multiplex protocol stream capacity must be 1–32.');
        }
        $this->decoder = new Decoder();
        $this->handshake = new Http2ClientHandshake();
        $this->uploads = new Http2ClientUploadFlow();
    }

    /** Number of independently live responses, not a TCP connection count. */
    public function activeCount(): int
    {
        return count($this->streams);
    }

    /** Return currently admissible stream slots without mutating HPACK or stream state. */
    public function availableStreamSlots(): int
    {
        if (!$this->ready() || $this->lastStreamId > 0x7FFF_FFFD) {
            return 0;
        }

        return max(0, min($this->maxStreams, $this->handshake->peerMaxConcurrentStreams() ?? $this->maxStreams) - count($this->streams));
    }

    /**
     * Retire one stream without aborting a live sibling; transport must send returned RST.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function cancel(int $streamId, ?Throwable $error = null): string
    {
        if (!isset($this->streams[$streamId])) {
            throw new InvalidArgumentException('Cannot cancel an unknown H2 client stream.');
        }
        if (count($this->retired) >= $this->maxStreams * 4) {
            throw new RuntimeException('H2 canceled-stream tombstone budget exhausted; rotate the connection.');
        }

        $this->retired[$streamId] = $this->streams[$streamId]['response'];
        $this->finish($streamId, $error ?? new RuntimeException('HTTP/2 client stream canceled.'));

        return FrameWriter::encode(FrameWriter::rstStream($streamId, ErrorCode::CANCEL));
    }

    /**
     * Settle each unfinished response once on connection terminal failure.
     * @throws \Throwable
     */
    public function close(?Throwable $error = null): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->retired = [];
        $this->finishAbove(0, 'HTTP/2 client connection closed.', $error);
    }

    /** Observe whether upload production remains active. */
    public function hasUploads(): bool
    {
        return $this->uploads->pending();
    }

    /**
     * Produce one bounded upload frame or reset only the failing producer's stream.
     * @throws \Throwable
     */
    public function nextUpload(): string
    {
        $next = $this->uploads->next($this->handshake);
        if ($next === null) {
            return '';
        }

        return $next['error'] === null ? $next['wire'] : $this->cancel($next['stream'], $next['error']);
    }

    /** Validated peer SETTINGS allow new requests on this verified socket. */
    public function ready(): bool
    {
        return $this->started && !$this->closed && $this->handshake->ready();
    }

    /**
     * Consume one frame in wire order, returning bounded connection/stream credit.
     * @throws \Throwable
     */
    public function receive(Frame $frame): string
    {
        if (!$this->started || $this->closed) {
            throw new RuntimeException('H2 multiplex protocol session is not active.');
        }
        if ($this->continuationStreamId !== null
            && ($frame->knownType() !== FrameType::CONTINUATION
                || $frame->streamId !== $this->continuationStreamId)) {
            throw new RuntimeException('HTTP/2 connection interleaved a frame during CONTINUATION.');
        }
        if ($frame->streamId === 0 || in_array($frame->knownType(), [null, FrameType::SETTINGS], true)) {
            return $this->control($frame);
        }
        // The peer may have queued stream credit before observing END_STREAM or RST_STREAM.
        if ($frame->knownType() === FrameType::WINDOW_UPDATE
            && $frame->streamId <= $this->lastStreamId && ($frame->streamId & 1) !== 0
            && !isset($this->streams[$frame->streamId])) {
            if (strlen($frame->payload) !== 4) {
                throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 stream WINDOW_UPDATE requires four bytes.');
            }

            return '';
        }
        if (isset($this->retired[$frame->streamId])) {
            return $this->retiredFrame($frame, $this->retired[$frame->streamId]);
        }

        return $this->streamFrame($frame);
    }

    /**
     * Admit an independent request after peer SETTINGS validation.
     *
     * @param callable(int,\Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Throwable):void $onComplete
     * @return array{stream:int,wire:string}
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function request(
        ClientRequest $request,
        callable $onHeaders,
        callable $onBody,
        callable $onComplete,
    ): array {
        if ($this->availableStreamSlots() === 0) {
            throw new RuntimeException('HTTP/2 multiplex request admission unavailable.');
        }
        $parts = parse_url($request->uriForSend());
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || !is_string($host)
            || ($request->body === null && !in_array($request->method, ['GET', 'HEAD'], true))
            || $request->method === 'CONNECT'
            || $request->protocol->negotiate('h2', true) !== ProtocolVersion::HTTP_2) {
            throw new InvalidArgumentException('HTTP/2 multiplex request requires a verified bodyless HTTPS origin.');
        }
        $authority = strtolower($host);
        if (isset($parts['port']) && $parts['port'] !== 443) {
            $authority .= ':' . $parts['port'];
        }
        if ($this->authority !== null && $this->authority !== $authority) {
            throw new InvalidArgumentException('HTTP/2 multiplex connection cannot change its verified origin.');
        }
        $path = $parts['path'] ?? '/';
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }
        $streamId = $this->lastStreamId + 2;
        $wire = $this->requestHead($streamId, $request, $authority, $path);
        $this->authority = $authority;
        $this->lastStreamId = $streamId;
        $consumer = new Http2ResponseConsumer($onHeaders, $onBody);
        $this->streams[$streamId] = [
            'response' => new Http2ClientResponseParser(
                streamId: $streamId,
                sharedDecoder: $this->decoder,
                headRequest: $request->method === 'HEAD',
            ),
            'consumer' => $consumer,
            'headers' => $consumer->headers(...),
            'body' => $consumer->body(...),
            'complete' => Closure::fromCallable($onComplete),
        ];

        return ['stream' => $streamId, 'wire' => $wire];
    }

    /** Reenable one or all temporarily starved producers. */
    public function resumeUpload(?int $stream = null): void
    {
        $this->uploads->resume($stream);
    }

    /** True once admission is permanently retired, including GOAWAY or unsent HPACK state. */
    public function retiring(): bool
    {
        return $this->closed || $this->handshake->retiring() || $this->lastStreamId > 0x7FFF_FFFD;
    }

    /**
     * Return client preface exactly once; caller owns actual transport writes.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function start(): string
    {
        if ($this->started || $this->closed) {
            throw new RuntimeException('HTTP/2 multiplex client preface already started.');
        }
        $this->started = true;

        return $this->handshake->start();
    }

    /**
     * Account for receive-window consumption without extending terminated streams.
     * @throws \InvalidArgumentException
     */
    private static function credit(Frame $frame, bool $streamOpen): string
    {
        $bytes = $frame->knownType() === FrameType::DATA ? strlen($frame->payload) : 0;
        if ($bytes === 0) {
            return '';
        }
        $wire = FrameWriter::encode(FrameWriter::windowUpdate(0, $bytes));
        if ($streamOpen && !$frame->hasFlag(0x1)) {
            $wire .= FrameWriter::encode(FrameWriter::windowUpdate($frame->streamId, $bytes));
        }

        return $wire;
    }

    /**
     * Enforce connection SETTINGS and reject GOAWAY streams above peer last ID.
     * @throws \Throwable
     */
    private function control(Frame $frame): string
    {
        $wire = $this->handshake->receive($frame);
        $this->updateUploadCredit($frame);
        if ($frame->knownType() !== FrameType::GOAWAY) {
            return $wire;
        }
        $lastAccepted = $this->handshake->peerGoAwayLastStreamId();
        if ($lastAccepted === null) {
            return $wire;
        }
        $this->finishAbove($lastAccepted, 'HTTP/2 peer GOAWAY refused this client stream.');

        return $wire;
    }

    private function finish(int $streamId, ?Throwable $error): void
    {
        $slot = $this->streams[$streamId] ?? null;
        if ($slot === null) {
            return;
        }
        unset($this->streams[$streamId]);
        $this->uploads->remove($streamId);
        $error = $slot['consumer']->terminal($slot['response']->trailers(), $error);
        ($slot['complete'])($error);
    }

    /** @throws \Throwable */
    private function finishAbove(int $lastAccepted, string $message, ?Throwable $error = null): void
    {
        $callbackError = null;
        foreach (array_keys($this->streams) as $streamId) {
            if ($streamId <= $lastAccepted) {
                continue;
            }

            try {
                $this->finish($streamId, $error ?? new RuntimeException($message));
            } catch (Throwable $failure) {
                $callbackError ??= $failure;
            }
        }
        if ($callbackError !== null) {
            throw $callbackError;
        }
    }

    /** @throws \Throwable */
    private function finishResponse(int $streamId, ?Throwable $error = null): string
    {
        unset($this->retired[$streamId]);
        $reset = $this->uploads->remove($streamId)
            ? FrameWriter::encode(FrameWriter::rstStream($streamId, ErrorCode::CANCEL))
            : '';
        $this->finish($streamId, $error);

        return $reset;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function requestHead(int $stream, ClientRequest $request, string $authority, string $path): string
    {
        if ($request->body === null) {
            return $this->handshake->requestOnStream($stream, $request->method, 'https', $authority, $path, $request->headers);
        }
        $wire = $this->handshake->uploadRequestOnStream($stream, $request->method, 'https', $authority, $path, $request->headers);
        $this->uploads->add($stream, $request->body);

        return $wire;
    }

    /**
     * Drain previously canceled response frames without publishing callbacks.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function retiredFrame(Frame $frame, Http2ClientResponseParser $response): string
    {
        if ($frame->knownType() === FrameType::RST_STREAM) {
            if ($frame->flags !== 0 || strlen($frame->payload) !== 4) {
                throw new RuntimeException('H2 retired stream RST_STREAM requires four bytes and no flags.');
            }
            unset($this->retired[$frame->streamId]);

            return '';
        }
        if ($frame->knownType() === FrameType::HEADERS || $frame->knownType() === FrameType::CONTINUATION) {
            $this->trackHeaderBlock($frame);
            if ($response->discardHeaders($frame)) {
                unset($this->retired[$frame->streamId]);
            }

            return '';
        }
        if ($frame->knownType() !== FrameType::DATA || ($frame->flags & ~0x9) !== 0) {
            throw new RuntimeException('H2 retired stream received an unsafe control/header frame.');
        }
        if ($frame->hasFlag(0x8)) {
            FramePayload::paddedData($frame);
        }
        if ($frame->hasFlag(0x1)) {
            unset($this->retired[$frame->streamId]);
        }

        return self::credit($frame, false);
    }

    /** @throws \Throwable */
    private function settleFrame(int $streamId, Http2ClientResponseParser $response, Http2ResponseConsumer $consumer): string
    {
        $failure = $consumer->failure();
        if ($response->done()) {
            return $this->finishResponse($streamId, $failure);
        }
        if ($failure !== null && isset($this->streams[$streamId])) {
            return $this->cancel($streamId, $failure);
        }

        return '';
    }

    /**
     * Validate and complete one response without closing sibling exchanges.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function streamFrame(Frame $frame): string
    {
        $slot = $this->streams[$frame->streamId] ?? null;
        if ($slot === null) {
            throw new RuntimeException('HTTP/2 peer used an unknown client response stream.');
        }
        $this->trackHeaderBlock($frame);
        if ($frame->knownType() === FrameType::WINDOW_UPDATE) {
            $this->uploads->credit($frame);
        }

        $flow = $frame->knownType() === FrameType::DATA ? $slot['consumer']->receiveFlow() : null;
        $flow?->beginFrame($frame);

        try {
            $slot['response']->push($frame, $slot['headers'], $slot['body']);
        } catch (RuntimeException $error) {
            if ($frame->knownType() !== FrameType::RST_STREAM || !$slot['response']->done()) {
                throw $error;
            }
            $this->finish($frame->streamId, $error);

            return '';
        }
        $reset = $this->settleFrame($frame->streamId, $slot['response'], $slot['consumer']);

        $streamOpen = isset($this->streams[$frame->streamId]);
        if ($flow === null) {
            return $reset . self::credit($frame, $streamOpen);
        }
        $streamCredit = $flow->finishFrame($streamOpen);

        return $reset . self::credit($frame, false)
            . ($streamCredit > 0 ? FrameWriter::encode(FrameWriter::windowUpdate($frame->streamId, $streamCredit)) : '');
    }

    /** Never allow sibling frames to interleave an incomplete header block. */
    private function trackHeaderBlock(Frame $frame): void
    {
        if ($frame->knownType() === FrameType::HEADERS && !$frame->hasFlag(0x4)) {
            $this->continuationStreamId = $frame->streamId;
        } elseif ($frame->knownType() === FrameType::CONTINUATION && $frame->hasFlag(0x4)) {
            $this->continuationStreamId = null;
        }
    }

    /** @throws \Throwable */
    private function updateUploadCredit(Frame $frame): void
    {
        if ($frame->knownType() === FrameType::SETTINGS) {
            $this->uploads->initialWindow($this->handshake->peerInitialWindow());
        } elseif ($frame->knownType() === FrameType::WINDOW_UPDATE) {
            $this->uploads->credit($frame);
        }
    }
}
