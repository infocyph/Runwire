<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use InvalidArgumentException;
use RuntimeException;

/**
 * @internal One-request HTTP/2 protocol session on a separately verified TLS
 * connection. This is not an HTTP/2 dialer, connection pool or multiplexer.
 */
final class Http2ClientSession
{
    private readonly Closure $bodyCallback;

    private readonly Http2ClientHandshake $handshake;

    private readonly Closure $headersCallback;

    private readonly ?ClientReceiveFlow $receiveFlow;

    private readonly Http2ClientResponseParser $response;

    private readonly ?Http2ClientUploadFlow $uploads;

    private bool $dispatched = false;

    private bool $started = false;

    /**
     * @param callable(int,Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly ClientRequest $request,
        callable $onHeaders,
        callable $onBody,
    ) {
        $parts = parse_url($request->uriForSend());
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || ($request->body === null && !in_array($request->method, ['GET', 'HEAD'], true))
            || $request->method === 'CONNECT'
            || $request->protocol->negotiate('h2', true) !== ProtocolVersion::HTTP_2) {
            throw new InvalidArgumentException('HTTP/2 client session requires verified HTTPS, permitted H2, and a bodyless GET/HEAD.');
        }
        $this->headersCallback = Closure::fromCallable($onHeaders);
        $this->bodyCallback = Closure::fromCallable($onBody);
        $this->receiveFlow = $onBody instanceof ClientResponseBodyObserver ? $onBody->receiveFlow() : null;
        $this->handshake = new Http2ClientHandshake();
        $this->uploads = $request->body === null ? null : new Http2ClientUploadFlow();
        $this->response = new Http2ClientResponseParser(headRequest: $request->method === 'HEAD');
    }

    /** Release unfinished upload production on terminal transport shutdown. */
    public function abortUpload(): void
    {
        $this->uploads?->remove(1);
    }

    /** Observe complete response ownership after validated END_STREAM. */
    public function done(): bool
    {
        return $this->response->done();
    }

    /** Observe whether upload production remains active. */
    public function hasUploads(): bool
    {
        return $this->uploads?->pending() ?? false;
    }

    /**
     * Produce one bounded upload frame or stop without busy retry.
     * @throws \Throwable
     */
    public function nextUpload(): string
    {
        $next = $this->uploads?->next($this->handshake);
        if ($next === null) {
            return '';
        }
        if ($next['error'] !== null) {
            throw $next['error'];
        }

        return $next['wire'];
    }

    /**
     * Deliver a fully parsed H2 frame and return bounded control/flow-credit bytes.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function receive(Frame $frame): string
    {
        if (!$this->started || $this->response->done()) {
            throw new RuntimeException('HTTP/2 session is not accepting frames.');
        }
        if ($frame->streamId === 0 || $frame->knownType() === FrameType::SETTINGS) {
            return $this->control($frame);
        }
        if (!$this->dispatched || $frame->streamId !== 1) {
            throw new RuntimeException('HTTP/2 response arrived on an unexpected stream.');
        }
        if ($frame->knownType() === FrameType::WINDOW_UPDATE) {
            $this->uploads?->credit($frame);
        }
        $flow = $frame->knownType() === FrameType::DATA ? $this->receiveFlow : null;
        $flow?->beginFrame($frame);
        $this->response->push($frame, $this->headersCallback, $this->bodyCallback);
        if ($this->response->done()) {
            $this->uploads?->remove(1);
        }

        $streamCredit = $flow?->finishFrame(!$this->response->done()) ?? strlen($frame->payload);
        if ($this->response->done() || $frame->knownType() !== FrameType::DATA || $frame->payload === '') {
            return '';
        }

        return FrameWriter::encode(FrameWriter::windowUpdate(0, strlen($frame->payload)))
            . ($streamCredit > 0 ? FrameWriter::encode(FrameWriter::windowUpdate(1, $streamCredit)) : '');
    }

    /** Reenable one temporarily starved producer. */
    public function resumeUpload(): void
    {
        $this->uploads?->resume(1);
    }

    /**
     * Emit the one-shot H2 client connection preface and SETTINGS.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function start(): string
    {
        if ($this->started) {
            throw new RuntimeException('HTTP/2 client session has already started.');
        }
        $this->started = true;

        return $this->handshake->start();
    }

    /** Validated terminal response trailers. */
    public function trailers(): ?Headers
    {
        return $this->response->trailers();
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function control(Frame $frame): string
    {
        $wire = $this->handshake->receive($frame);
        $this->updateUploadCredit($frame);
        if (!$this->handshake->ready() && !$this->response->done()
            && (!$this->dispatched || ($this->handshake->peerGoAwayLastStreamId() ?? 0) < 1
                || $this->handshake->peerGoAwayErrorCode() !== ErrorCode::NO_ERROR->value)) {
            throw new RuntimeException('HTTP/2 peer closed or rejected the session before END_STREAM.');
        }
        if ($this->dispatched || $this->handshake->peerMaxConcurrentStreams() === 0) {
            return $wire;
        }

        $parts = parse_url($this->request->uri);
        if (!is_array($parts) || !isset($parts['host'])) {
            throw new RuntimeException('HTTP/2 request origin disappeared.');
        }
        $authority = $parts['host'];
        if (isset($parts['port']) && $parts['port'] !== 443) {
            $authority .= ':' . $parts['port'];
        }
        $path = ($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }
        $requestWire = $this->requestHead($authority, $path);
        $this->dispatched = true;

        return $wire . $requestWire;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function requestHead(string $authority, string $path): string
    {
        $body = $this->request->body;
        if ($body === null) {
            return $this->handshake->firstRequest($this->request->method, 'https', $authority, $path, $this->request->headers);
        }
        $wire = $this->handshake->uploadRequestOnStream(1, $this->request->method, 'https', $authority, $path, $this->request->headers);
        $this->uploads?->add(1, $body);

        return $wire;
    }

    /** @throws \Throwable */
    private function updateUploadCredit(Frame $frame): void
    {
        if ($frame->knownType() === FrameType::SETTINGS) {
            $this->uploads?->initialWindow($this->handshake->peerInitialWindow());
        } elseif ($frame->knownType() === FrameType::WINDOW_UPDATE) {
            $this->uploads?->credit($frame);
        }
    }
}
