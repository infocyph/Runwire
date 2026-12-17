<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2\Internal;

use Closure;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Hpack\HpackException;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\Http2\PeerSettings;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\HeaderValidationException;
use Infocyph\Runwire\Http\Internal\RequestExpectation;
use Infocyph\Runwire\Http\Internal\RequestHeaderValidator;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Http\Internal\ValidatedRequestHead;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Throwable;

/**
 * Owns inbound HTTP/2 request-stream parsing, validation, and dispatch.
 */
final class RequestStreamProcessor
{
    private readonly Closure $connectionFailure;

    private readonly Decoder $decoder;

    private readonly Closure $handler;

    private readonly Closure $rotationRequested;

    private readonly Closure $streamFailure;

    private readonly Closure $streamRemoved;

    private readonly RequestHeaderValidator $validator;

    private ?int $drainBoundary = null;

    private ?int $headerBlockTimer = null;

    private int $lastClientStreamId = 0;

    private ?PendingHeaderBlock $pendingHeaders = null;

    private bool $rotationPending = false;

    /** @var array<int, Http2Stream> */
    private array $streams = [];

    private int $streamsCreated = 0;

    private ?float $uploadTimeoutSeconds = null;

    /**
     * @param callable(HttpRequest, \Infocyph\Runwire\Http\Http2\Http2ResponseWriter): void $handler
     * @param callable(ErrorCode): void $connectionFailure
     * @param callable(): void $rotationRequested
     * @param callable(StreamError): void $streamFailure
     * @param callable(): void $streamRemoved
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $connection,
        private readonly Http2Limits $limits,
        private readonly PeerSettings $peerSettings,
        private readonly FlowController $flow,
        private readonly ResponseScheduler $output,
        callable $handler,
        callable $connectionFailure,
        callable $rotationRequested,
        callable $streamFailure,
        callable $streamRemoved,
    ) {
        $this->decoder = new Decoder(
            $limits->maxDynamicTableBytes,
            $limits->maxHeaderListBytes,
            $limits->maxHeaderCount,
        );
        $this->validator = $limits->webSocketConnectEnabled() ? RequestHeaderValidator::webSocketConnect() : new RequestHeaderValidator('HTTP/2');
        $this->handler = Closure::fromCallable($handler);
        $this->connectionFailure = Closure::fromCallable($connectionFailure);
        $this->rotationRequested = Closure::fromCallable($rotationRequested);
        $this->streamFailure = Closure::fromCallable($streamFailure);
        $this->streamRemoved = Closure::fromCallable($streamRemoved);
    }

    /**
     * Cancel timers and release all active request streams.
     * @throws \Throwable
     */
    public function cleanup(): void
    {
        $failure = ConnectionCallbackDispatcher::retire(null, $this->cancelHeaderTimer(...));
        foreach ($this->streams as $stream) {
            $failure = ConnectionCallbackDispatcher::retire(
                $failure,
                fn() => $this->cancelTimer($stream->idleTimer),
                fn() => $this->output->discardStream($stream),
                $stream->reset(...),
                fn() => $this->retireWebSocket($stream),
            );
        }
        $this->streams = [];
        $this->pendingHeaders = null;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Remove a stream once both sides and pending output are closed.
     * @throws \Throwable
     */
    public function cleanupIfClosed(Http2Stream $stream): void
    {
        if ($stream->dispatching || $stream->state !== \Infocyph\Runwire\Http\Http2\Enum\StreamState::CLOSED) {
            return;
        }
        if (!$stream->outbound->isEmpty() || $stream->endPending) {
            return;
        }
        $this->remove($stream);
    }

    /** @internal Configure the native upload ceiling before request admission. */
    public function configureUploadDeadline(RequestExecutionPolicy $policy): void
    {
        $this->uploadTimeoutSeconds = $policy->maxExecutionSeconds;
    }

    /**
     * Return the number of active request streams.
     */
    public function count(): int
    {
        return count($this->streams);
    }

    /**
     * Consume an inbound CONTINUATION frame.
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function handleContinuation(Frame $frame): void
    {
        if ($this->pendingHeaders === null) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Unexpected HTTP/2 CONTINUATION frame.');
        }
        $this->pendingHeaders->append($frame->streamId, $frame->payload);
        if (!$frame->hasFlag(0x4)) {
            return;
        }
        $pending = $this->pendingHeaders;
        $this->pendingHeaders = null;
        $this->cancelHeaderTimer();
        $this->completeHeaderBlock($pending);
    }

    /**
     * Consume an inbound DATA frame.
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function handleData(Frame $frame): void
    {
        if ($frame->streamId === 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 DATA requires a non-zero stream ID.');
        }
        $stream = $this->stream($frame->streamId);
        if ($stream === null) {
            $this->handleDataForMissingStream($frame);

            return;
        }
        if (!$stream->remoteOpen()) {
            $this->discardClosedData($frame);

            throw new StreamError($stream->id, ErrorCode::STREAM_CLOSED, 'DATA received after remote stream closure.');
        }

        $this->acceptData($stream, $frame);
        if ($frame->hasFlag(0x1)) {
            $this->finishRemote($stream);
        }
    }

    /**
     * Consume an inbound HEADERS frame.
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function handleHeaders(Frame $frame): void
    {
        $this->validateHeadersStream($frame);
        $fragment = FramePayload::headersFragment($frame);
        $existing = $this->stream($frame->streamId);
        $pending = new PendingHeaderBlock(
            $frame->streamId,
            $fragment,
            $frame->hasFlag(0x1),
            $existing !== null && $existing->headersReceived,
            $this->limits,
        );
        if ($frame->hasFlag(0x4)) {
            $this->completeHeaderBlock($pending);

            return;
        }
        $this->pendingHeaders = $pending;
        $this->armHeaderBlockTimer();
    }

    /**
     * Determine whether a fragmented header block is open.
     */
    public function hasOpenHeaderBlock(): bool
    {
        return $this->pendingHeaders !== null;
    }

    /** Return the boundary including an accepted unfinished header block. */
    public function lastAcceptedStreamId(): int
    {
        return $this->drainBoundary ?? max($this->lastClientStreamId, $this->pendingHeaders->streamId ?? 0);
    }

    /**
     * Return the greatest client-initiated stream ID observed.
     */
    public function lastClientStreamId(): int
    {
        return $this->lastClientStreamId;
    }

    /**
     * Reset and remove an active request stream.
     * @throws \Throwable
     */
    public function reset(Http2Stream $stream): void
    {
        $failure = ConnectionCallbackDispatcher::retire(null, fn() => $this->output->discardStream($stream), $stream->reset(...), fn() => $this->remove($stream));
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Drain only WebSocket streams while leaving ordinary HTTP responses to finish. */
    public function drainWebSockets(): void
    {
        foreach ($this->streams as $stream) {
            try {
                $stream->webSocket?->drain();
            } catch (Throwable) {
                $stream->webSocketTransport?->abort();
            }
        }
    }

    /**
     * Enable or disable refusal of newly opened streams during draining.
     */
    public function setDraining(bool $draining): void
    {
        $this->drainBoundary = $draining ? $this->lastAcceptedStreamId() : null;
    }

    /**
     * Return an active request stream by ID.
     */
    public function stream(int $id): ?Http2Stream
    {
        return $this->streams[$id] ?? null;
    }

    /** @return array<int, Http2Stream> */
    public function streams(): array
    {
        return $this->streams;
    }

    /**
     * Refresh the idle timeout for an active stream.
     */
    public function touch(Http2Stream $stream): void
    {
        $this->cancelTimer($stream->idleTimer);
        $streamId = $stream->id;
        $delay = $this->limits->streamIdleTimeoutSeconds;
        if ($stream->uploadDeadlineAt !== null) {
            $delay = min($delay, max(0.0, $stream->uploadDeadlineAt - $this->loop->now()));
        }
        $stream->idleTimer = $this->loop->delay($delay, function () use ($streamId): void {
            $stream = $this->stream($streamId);
            if ($stream !== null) {
                ($this->streamFailure)(StreamError::timeout($streamId, 'HTTP/2 stream idle timeout.'));
            }
        });
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function acceptBodyData(Http2Stream $stream, string $data, int $flowBytes, int $protocolConsumed): void
    {
        $dataBytes = strlen($data);
        if ($dataBytes > $stream->body->capacity()) {
            $this->creditReceive(null, $flowBytes);

            throw new StreamError($stream->id, ErrorCode::FLOW_CONTROL_ERROR, 'HTTP/2 request body buffer capacity was exceeded.');
        }
        if ($data !== '') {
            $stream->body->push($data);
        }
        if ($protocolConsumed > 0) {
            $this->creditReceive($stream, $protocolConsumed);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function acceptData(Http2Stream $stream, Frame $frame): void
    {
        $data = $frame->payload;
        $flowBytes = strlen($data);
        $protocolConsumed = 0;
        if ($frame->hasFlag(0x8)) {
            [$data, $flowBytes, $protocolConsumed] = FramePayload::paddedData($frame);
        }

        try {
            $this->flow->consumeReceive($stream, $flowBytes);
        } catch (StreamError $error) {
            $this->creditReceive(null, $flowBytes);

            throw $error;
        }
        $dataBytes = strlen($data);
        if ($stream->uploadExpired($this->loop)) {
            $this->creditReceive(null, $flowBytes);

            throw StreamError::timeout($stream->id, 'HTTP/2 request upload deadline exceeded.');
        }
        if ($stream->webSocketTransport === null && $dataBytes > $this->limits->maxBodyBytes - $stream->receivedBodyBytes) {
            $this->creditReceive(null, $flowBytes);

            throw new StreamError($stream->id, ErrorCode::CANCEL, 'HTTP/2 request body exceeds configured limit.');
        }
        if ($stream->declaredContentLength !== null && $dataBytes > $stream->declaredContentLength - $stream->receivedBodyBytes) {
            $this->creditReceive(null, $flowBytes);

            throw new StreamError($stream->id, ErrorCode::PROTOCOL_ERROR, 'HTTP/2 request body length does not match Content-Length.');
        }
        if ($stream->webSocketTransport === null) {
            $stream->receivedBodyBytes += $dataBytes;
        }
        if ($data !== '') {
            $this->touch($stream);
        }
        if ($stream->discardInbound) {
            $this->creditReceive($stream, $flowBytes);

            return;
        }
        if ($stream->extendedConnect) {
            $this->acceptExtendedData($stream, $data, $flowBytes, $protocolConsumed);

            return;
        }
        $this->acceptBodyData($stream, $data, $flowBytes, $protocolConsumed);
    }

    /**
     * Release connection credit immediately; the tunnel owns its individual receive window.
     * @throws \Throwable
     */
    private function acceptExtendedData(Http2Stream $stream, string $data, int $flowBytes, int $protocolConsumed): void
    {
        $this->creditReceive(null, $flowBytes);
        if (strlen($data) > $stream->body->capacity()) {
            throw new StreamError($stream->id, ErrorCode::FLOW_CONTROL_ERROR, 'WebSocket stream receive budget was exceeded.');
        }
        $this->creditExtendedStream($stream, $protocolConsumed);
        if ($data !== '') {
            $stream->body->push($data);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \Throwable
     */
    private function acceptExpectation(Http2Stream $stream, ValidatedRequestHead $head, \Infocyph\Runwire\Http\Http2\Http2ResponseWriter $writer): bool
    {
        $expect = RequestExpectation::status($head->headers);
        if ($expect === 417) {
            if (!$writer->start(417)->accepted() || !$writer->end()->accepted()) {
                throw new StreamError($stream->id, ErrorCode::INTERNAL_ERROR, 'Unable to send HTTP/2 expectation rejection.');
            }

            return false;
        }
        if ($expect === 100 && $stream->remoteOpen() && $head->contentLength !== 0 && !$writer->informational(100)->accepted()) {
            throw new StreamError($stream->id, ErrorCode::INTERNAL_ERROR, 'Unable to send HTTP/2 Continue.');
        }

        return true;
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function admit(PendingHeaderBlock $pending, ?int $contentLength): bool
    {
        if ($this->drainBoundary !== null && $pending->streamId > $this->drainBoundary) {
            $this->output->sendControl(FrameWriter::rstStream($pending->streamId, ErrorCode::REFUSED_STREAM));

            return false;
        }
        $this->lastClientStreamId = $pending->streamId;
        if (++$this->streamsCreated > $this->limits->maxStreamsPerConnection) {
            throw new ConnectionError(ErrorCode::ENHANCE_YOUR_CALM, 'HTTP/2 stream churn limit exceeded.');
        }
        $rotationDue = $this->streamsCreated === $this->limits->maxStreamsPerConnection;
        if ($this->count() >= $this->limits->maxConcurrentStreams) {
            $this->output->sendControl(FrameWriter::rstStream($pending->streamId, ErrorCode::REFUSED_STREAM));
            if ($rotationDue) {
                ($this->rotationRequested)();
            }

            return false;
        }
        if ($pending->endStream && ($contentLength ?? 0) !== 0) {
            throw new StreamError($pending->streamId, ErrorCode::PROTOCOL_ERROR, 'HTTP/2 END_STREAM conflicts with non-zero Content-Length.');
        }
        if ($contentLength !== null && $contentLength > $this->limits->maxBodyBytes) {
            if ($rotationDue) {
                ($this->rotationRequested)();
            }

            throw new StreamError($pending->streamId, ErrorCode::CANCEL, 'HTTP/2 request body exceeds configured limit.');
        }

        $this->rotationPending = $rotationDue;

        return true;
    }

    private function armHeaderBlockTimer(): void
    {
        $this->cancelHeaderTimer();
        $this->headerBlockTimer = $this->loop->delay($this->limits->headerBlockTimeoutSeconds, function (): void {
            $this->headerBlockTimer = null;
            if ($this->pendingHeaders !== null) {
                ($this->connectionFailure)(ErrorCode::PROTOCOL_ERROR);
            }
        });
    }

    private function cancelHeaderTimer(): void
    {
        $this->cancelTimer($this->headerBlockTimer);
        $this->headerBlockTimer = null;
    }

    private function cancelTimer(?int $timer): void
    {
        if ($timer !== null) {
            $this->loop->cancel($timer);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function completeHeaderBlock(PendingHeaderBlock $pending): void
    {
        try {
            $fields = $this->decoder->decode($pending->bytes());
        } catch (HpackException $error) {
            throw new ConnectionError(ErrorCode::COMPRESSION_ERROR, $error->getMessage());
        }
        if ($pending->trailers) {
            $this->completeTrailers($pending, $fields);

            return;
        }
        $this->openRequest($pending, $fields);
    }

    /**
     * @param list<array{0: string, 1: string}> $fields
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \Throwable
     */
    private function completeTrailers(PendingHeaderBlock $pending, array $fields): void
    {
        $stream = $this->stream($pending->streamId);
        if ($stream === null) {
            throw new StreamError($pending->streamId, ErrorCode::STREAM_CLOSED, 'Trailers received for a closed stream.');
        }
        if ($stream->extendedConnect) {
            throw new StreamError($pending->streamId, ErrorCode::PROTOCOL_ERROR, 'WebSocket CONNECT streams do not carry HTTP trailers.');
        }
        if (!$pending->endStream) {
            throw new StreamError($pending->streamId, ErrorCode::PROTOCOL_ERROR, 'HTTP/2 request trailers must end the stream.');
        }

        try {
            $trailers = $this->validator->trailers($fields);
        } catch (HeaderValidationException $error) {
            throw new StreamError($pending->streamId, ErrorCode::PROTOCOL_ERROR, $error->getMessage());
        }
        if ($stream->uploadExpired($this->loop)) {
            throw StreamError::timeout($stream->id, 'HTTP/2 request upload deadline exceeded.');
        }
        $stream->trailersReceived = true;
        $this->finishRemote($stream, $trailers);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function createStream(int $id, ?int $contentLength, bool $extended): Http2Stream
    {
        $body = new StreamingRequestBody(
            $this->limits->bodyLowWatermarkBytes,
            $this->limits->bodyHighWatermarkBytes,
            $this->limits->maxPendingBodyBytesPerStream,
            static function (): void {},
            fn(int $bytes) => $this->creditBodyBytes($id, $bytes, $extended),
            $this->connection->bufferBudget(),
        );
        $stream = new Http2Stream($id, $body, $this->peerSettings->initialWindowSize, $this->limits->initialReceiveWindow(), $this->connection->bufferBudget());
        $stream->declaredContentLength = $contentLength;
        $stream->extendedConnect = $extended;

        return $stream;
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function creditBodyBytes(int $streamId, int $bytes, bool $extended): void
    {
        if ($bytes > 0) {
            $stream = $this->stream($streamId);
            if ($extended) {
                if ($stream !== null) {
                    $this->creditExtendedStream($stream, $bytes);
                }
            } else {
                $this->creditReceive($stream, $bytes);
            }
        }
    }

    /** @throws \Throwable */
    private function creditExtendedStream(Http2Stream $stream, int $bytes): void
    {
        $credit = $this->flow->creditStreamReceive($stream, $bytes);
        if ($credit !== null) {
            $this->output->sendControl($credit);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function creditReceive(?Http2Stream $stream, int $bytes): void
    {
        foreach ($this->flow->creditReceive($stream, $bytes) as $frame) {
            $this->output->sendControl($frame);
        }
    }

    /**
     * @throws \Throwable
     */
    private function discardClosedData(Frame $frame): void
    {
        $bytes = strlen($frame->payload);
        $this->flow->consumeConnectionReceive($bytes);
        $this->creditReceive(null, $bytes);
    }

    /**
     * @throws \OverflowException
     */
    private function dispatch(Http2Stream $stream, ValidatedRequestHead $head, \Infocyph\Runwire\Http\Http2\Http2ResponseWriter $writer): void
    {
        $request = new HttpRequest(
            $head->method,
            $head->target,
            ProtocolVersion::HTTP_2,
            $head->headers,
            $stream->body,
            $this->connection->peerAddress(),
            $this->connection->localAddress(),
            $this->connection->isEncrypted(),
        );
        if ($stream->extendedConnect) {
            $request = $request->withWebSocketConnect();
        }
        $stream->dispatching = true;

        try {
            ($this->handler)($request, $writer);
        } catch (Throwable) {
            $stream->dispatching = false;
            ($this->streamFailure)(new StreamError($stream->id, ErrorCode::INTERNAL_ERROR, 'Application handler failed.'));

            return;
        }
        $stream->dispatching = false;
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \Throwable
     */
    private function finishRemote(Http2Stream $stream, ?Headers $trailers = null): void
    {
        if ($stream->declaredContentLength !== null && $stream->receivedBodyBytes !== $stream->declaredContentLength) {
            throw new StreamError($stream->id, ErrorCode::PROTOCOL_ERROR, 'HTTP/2 request body length does not match Content-Length.');
        }
        if (!$stream->body->cancelled()) {
            $stream->body->finish($trailers);
        }
        $stream->remoteEnd();
        $stream->uploadDeadlineAt = null;
        if ($this->stream($stream->id) === null) {
            return;
        }
        $this->touch($stream);
        $this->cleanupIfClosed($stream);
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function handleDataForMissingStream(Frame $frame): void
    {
        if ($frame->streamId > $this->lastClientStreamId) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'DATA received for an idle stream.');
        }
        $this->discardClosedData($frame);

        throw new StreamError($frame->streamId, ErrorCode::STREAM_CLOSED, 'DATA received for a closed stream.');
    }

    /** @throws \Throwable */
    private function handleResponseEnd(int $streamId): void
    {
        $stream = $this->stream($streamId);
        if ($stream === null) {
            return;
        }
        if ($stream->remoteOpen()) {
            $stream->discardInbound = true;
            $stream->body->cancel(false);
        }
        $this->cleanupIfClosed($stream);
    }

    /**
     * @param list<array{0: string, 1: string}> $fields
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function openRequest(PendingHeaderBlock $pending, array $fields): void
    {
        $head = $this->validatedHead($pending, $fields);
        if (!$this->admit($pending, $head->contentLength)) {
            return;
        }

        $extended = $head->webSocketScheme() !== null;
        if ($extended && ($pending->endStream || $head->webSocketScheme() !== ($this->connection->isEncrypted() ? 'https' : 'http')
            || $head->headers->has('expect'))) {
            throw new StreamError($pending->streamId, ErrorCode::PROTOCOL_ERROR, 'Invalid extended CONNECT transport or premature end.');
        }
        $stream = $this->createStream($pending->streamId, $head->contentLength, $extended);
        $stream->open($pending->endStream);
        if (!$pending->endStream && $this->uploadTimeoutSeconds !== null) {
            $stream->uploadDeadlineAt = $this->loop->now() + $this->uploadTimeoutSeconds;
        }
        $this->streams[$stream->id] = $stream;
        $this->touch($stream);
        $this->requestRotationIfPending();
        $writer = $this->output->writer(
            $stream,
            $head->method,
            fn() => $this->handleResponseEnd($stream->id),
        );
        if ($extended) {
            $writer->enableWebSocketConnect(fn(?string $protocol, WebSocketOptions $options): WebSocketSession => $this->upgradeWebSocket($stream, $protocol, $options));
        }
        $stream->writer = $writer;
        if ($this->acceptExpectation($stream, $head, $writer)) {
            $this->dispatch($stream, $head, $writer);
        }

        if ($pending->endStream && $this->stream($stream->id) !== null) {
            $this->finishRemote($stream);
        }
    }

    /** @throws \Throwable */
    private function remove(Http2Stream $stream): void
    {
        unset($this->streams[$stream->id]);
        $failure = ConnectionCallbackDispatcher::retire(null, fn() => $this->cancelTimer($stream->idleTimer), fn() => $this->retireWebSocket($stream), $this->streamRemoved);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @throws \Throwable */
    private function upgradeWebSocket(Http2Stream $stream, ?string $protocol, WebSocketOptions $options): WebSocketSession
    {
        if (!$stream->extendedConnect || !$stream->remoteOpen() || !$stream->localOpen() || $stream->webSocketTransport !== null) {
            throw new StreamError($stream->id, ErrorCode::PROTOCOL_ERROR, 'WebSocket CONNECT stream is not available.');
        }
        $stream->uploadDeadlineAt = null;
        $transport = $this->output->webSocketTransport($stream, fn(CloseReason $reason) => ($this->streamFailure)(
            new StreamError($stream->id, $reason === CloseReason::PROTOCOL_ERROR ? ErrorCode::PROTOCOL_ERROR : ErrorCode::CANCEL, 'WebSocket stream was aborted.'),
        ));
        $stream->webSocketTransport = $transport;
        $stream->webSocket = WebSocketSession::forHttp2($this->loop, $transport, $options, $protocol);
        $this->touch($stream);

        return $stream->webSocket;
    }

    private function retireWebSocket(Http2Stream $stream): void
    {
        $transport = $stream->webSocketTransport;
        $stream->webSocket = null;
        $stream->webSocketTransport = null;
        if ($transport !== null) {
            $transport->retire();
            $stream->body->discardBuffered();
        }
    }

    private function requestRotationIfPending(): void
    {
        if (!$this->rotationPending) {
            return;
        }

        $this->rotationPending = false;
        ($this->rotationRequested)();
    }

    /**
     * @param list<array{0: string, 1: string}> $fields
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \InvalidArgumentException
     */
    private function validatedHead(PendingHeaderBlock $pending, array $fields): ValidatedRequestHead
    {
        if (($pending->streamId & 1) === 0 || $pending->streamId <= $this->lastClientStreamId) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Client-initiated HTTP/2 stream IDs must be odd and strictly increasing.');
        }

        try {
            return $this->validator->request($fields);
        } catch (HeaderValidationException $error) {
            throw new StreamError($pending->streamId, ErrorCode::PROTOCOL_ERROR, $error->getMessage());
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     */
    private function validateHeadersStream(Frame $frame): void
    {
        if ($frame->streamId === 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 HEADERS requires a non-zero stream ID.');
        }
        $existing = $this->stream($frame->streamId);
        if ($existing === null && $frame->streamId <= $this->lastClientStreamId) {
            throw new StreamError($frame->streamId, ErrorCode::STREAM_CLOSED, 'HEADERS received for a closed stream.');
        }
        if ($existing !== null && !$existing->remoteOpen()) {
            throw new StreamError($frame->streamId, ErrorCode::STREAM_CLOSED, 'HEADERS received after remote stream closure.');
        }
    }
}
