<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2\Internal;

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Internal\HeaderValidationException;

/** @internal Inbound DATA, trailers and receive-credit ownership for the request stream processor. */
trait RequestStreamInputTrait
{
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
}
