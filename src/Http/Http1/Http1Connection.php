<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http1;

use Closure;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http1\Enum\ParserState;
use Infocyph\Runwire\Http\Http1\Internal\ChunkSizeDecoder;
use Infocyph\Runwire\Http\Http1\Internal\Http1Input;
use Infocyph\Runwire\Http\Http1\Internal\Http1Syntax;
use Infocyph\Runwire\Http\Http1\Internal\ParseFailure;
use Infocyph\Runwire\Http\Http1\Internal\RequestHead;
use Infocyph\Runwire\Http\Http1\Internal\RequestHeadValidator;
use Infocyph\Runwire\Http\Http1\Internal\WebSocketUpgradeOwner;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Metrics\Enum\ApplicationErrorClass;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use Throwable;

/**
 * Parses and serves HTTP/1.1 exchanges over a single network connection.
 */
final class Http1Connection
{
    private const array ERROR_PHRASES = [
        400 => 'Bad Request',
        408 => 'Request Timeout',
        413 => 'Content Too Large',
        414 => 'URI Too Long',
        417 => 'Expectation Failed',
        431 => 'Request Header Fields Too Large',
        503 => 'Service Unavailable',
    ];

    private readonly ChunkSizeDecoder $chunkSizeDecoder;

    /** @var Closure(HttpRequest, ResponseWriterInterface): void */
    private readonly Closure $handler;

    private readonly Http1Input $input;

    private readonly RequestHeadValidator $requestHeadValidator;

    private readonly Http1Syntax $syntax;

    private ?StreamingRequestBody $body = null;

    private bool $bodyPressured = false;

    private int $bodyReceived = 0;

    private ?int $bodyTimer = null;

    private bool $closed = false;

    private ?ApplicationErrorClass $connectionFailure = null;

    private bool $discardBody = false;

    private bool $draining = false;

    private int $headerBytes = 0;

    private int $headerCount = 0;

    /** @var list<HeaderField> */
    private array $headerFields = [];

    private ?int $headerTimer = null;

    private bool $keepAlive = true;

    private float $lastBodyProgressAt = 0.0;

    private string $method = '';

    private ?int $pumpHandle = null;

    private bool $pumping = false;

    private int $remainingBody = 0;

    private int $remainingChunk = 0;

    private int $requestCount = 0;

    private bool $responseCloseAfter = false;

    private bool $responseEnded = false;

    private ParserState $state = ParserState::REQUEST_LINE;

    private string $target = '';

    private int $trailerBytes = 0;

    private int $trailerCount = 0;

    /** @var list<HeaderField> */
    private array $trailerFields = [];

    private float $uploadDeadlineAt = INF;

    private float $uploadTimeoutSeconds = INF;

    private bool $waitingResponse = false;

    private ?WebSocketUpgradeOwner $webSocketOwner = null;

    private ?Http1ResponseWriter $writer = null;

    /**
     * @param callable(HttpRequest, ResponseWriterInterface): void $handler
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $connection,
        private readonly Http1Limits $limits,
        callable $handler,
    ) {
        $handlerClosure = Closure::fromCallable($handler);
        $this->handler = $handlerClosure;
        $this->requestHeadValidator = new RequestHeadValidator();
        $this->chunkSizeDecoder = new ChunkSizeDecoder();
        $this->input = new Http1Input($connection);
        $this->syntax = new Http1Syntax();
        $connection->onData(function (): void {
            if ($this->pumpHandle === null) {
                $this->pump();
            }
        });
        $connection->onEof(function (): void {
            $this->handleEof();
        });
        $connection->onClose(function (): void {
            $this->cleanup();
        });
        $this->armHeaderTimer();
        if ($connection->receivedBytes() > 0) {
            $this->schedulePump();
        }
    }

    /**
     * Read live HTTP body pressure without registering another observer.
     * @return array<string, int>|null
     * @internal
     */
    public function backpressureSnapshot(): ?array
    {
        return match (true) {
            $this->closed, $this->webSocketOwner?->active() === true => null,
            default => [
                'request_body_bytes' => $this->body?->bufferedBytes() ?? 0,
                'pressured_request_bodies' => (int) $this->bodyPressured,
            ],
        };
    }

    /** @internal Configure the native upload ceiling before request admission. */
    public function configureUploadDeadline(RequestExecutionPolicy $policy): void
    {
        $this->uploadTimeoutSeconds = $policy->maxExecutionSeconds ?? INF;
    }

    /** @internal Return the specific native protocol failure, if any. */
    public function connectionFailure(): ?ApplicationErrorClass
    {
        return $this->connectionFailure;
    }

    /**
     * Stop further keep-alive work and finish the accepted initial exchange.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function drain(): void
    {
        if ($this->closed || $this->draining) {
            return;
        }

        $this->draining = true;
        if ($this->webSocketOwner?->drain() === true) {
            return;
        }

        $this->keepAlive = false;
        $this->responseCloseAfter = true;
        $this->writer?->forceCloseAfterResponse();

        if ($this->writer === null && $this->requestCount > 0) {
            $this->connection->closeGracefully();
        }
    }

    /** @internal Reports an accepted connection awaiting its first request. */
    public function hasPendingRequestAdmission(): bool
    {
        return $this->requestCount === 0;
    }

    /**
     * Return the number of requests processed on this connection.
     */
    public function requestCount(): int
    {
        return $this->requestCount;
    }

    /**
     * @throws \Throwable
     */
    private function advanceBody(int $bytes, bool $chunked): void
    {
        match ($chunked) {
            true => $this->advanceChunk($bytes),
            false => $this->advanceFixedBody($bytes),
        };
    }

    private function advanceChunk(int $bytes): void
    {
        $this->remainingChunk -= $bytes;
        if ($this->remainingChunk === 0) {
            $this->state = ParserState::CHUNK_CRLF;
        }
    }

    /**
     * @throws \Throwable
     */
    private function advanceFixedBody(int $bytes): void
    {
        $this->remainingBody -= $bytes;
        if ($this->remainingBody === 0) {
            $this->finishBody();
        }
    }

    private function armBodyTimer(): void
    {
        $this->lastBodyProgressAt = $this->loop->now();
        $this->uploadDeadlineAt = $this->lastBodyProgressAt + $this->uploadTimeoutSeconds;
        $this->scheduleBodyTimer(min($this->limits->bodyIdleTimeoutSeconds, $this->uploadTimeoutSeconds));
    }

    private function armHeaderTimer(): void
    {
        $this->headerTimer ??= $this->loop->delay($this->limits->headerTimeoutSeconds, $this->handleHeaderTimeout(...));
    }

    /** @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure */
    private function assertUploadDeadline(float $now): void
    {
        if ($now >= $this->uploadDeadlineAt) {
            throw new ParseFailure(408, 'HTTP/1 request upload deadline exceeded.');
        }
    }

    private function cancelPump(): void
    {
        $handle = $this->pumpHandle;
        $this->pumpHandle = null;
        $this->cancelTimer($handle);
    }

    private function cancelTimer(?int $handle): void
    {
        if ($handle !== null) {
            $this->loop->cancel($handle);
        }
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function checkBodyDeadline(): void
    {
        if ($this->closed || $this->body === null || $this->body->ended()) {
            return;
        }

        $now = $this->loop->now();
        $remaining = min(
            $this->limits->bodyIdleTimeoutSeconds - ($now - $this->lastBodyProgressAt),
            $this->uploadDeadlineAt - $now,
        );
        if ($remaining <= 0) {
            $this->fail(408);

            return;
        }

        $this->scheduleBodyTimer($remaining);
    }

    private function cleanup(): void
    {
        $this->closed = true;
        $this->input->clear();

        try {
            $this->body?->cancel();
        } finally {
            try {
                $this->cancelPump();
            } finally {
                $this->cancelTimer($this->headerTimer);
                $this->cancelTimer($this->bodyTimer);
                $this->headerTimer = $this->bodyTimer = null;
            }
        }
    }

    private function configureRequestBody(RequestHead $head, StreamingRequestBody $body): void
    {
        $state = $head->bodyState();
        if ($state === ParserState::WAIT_RESPONSE) {
            $body->finish();
            $this->state = $state;

            return;
        }

        $this->remainingBody = $head->contentLength;
        $this->state = $state;
        $this->armBodyTimer();
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function consumeBodyBytes(int $remaining, bool $chunked): bool
    {
        if ($remaining === 0) {
            $this->advanceBody(0, $chunked);

            return true;
        }
        $available = $this->input->availableBytes();
        if ($available === 0) {
            return false;
        }
        $capacity = $this->discardBody || $this->body === null ? 65_536 : $this->body->transferCapacity();
        if ($capacity <= 0) {
            $this->bodyPressured = true;
            $this->syncReadPause();

            return false;
        }

        $length = min($remaining, 65_536, $capacity, $available);
        $chunk = $this->input->take($length);
        $bytes = strlen($chunk);
        if ($bytes > $this->limits->maxBodyBytes - $this->bodyReceived) {
            throw new ParseFailure(413, 'Request body exceeds configured limit.');
        }
        $now = $this->loop->now();
        $this->assertUploadDeadline($now);
        $this->bodyReceived += $bytes;
        $this->lastBodyProgressAt = $now;

        if (!$this->discardBody && $this->body !== null && !$this->body->push($chunk)) {
            $this->bodyPressured = true;
            $this->syncReadPause();
        }
        $this->advanceBody($bytes, $chunked);

        return true;
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \InvalidArgumentException
     */
    private function consumeChunkCrlf(): bool
    {
        if ($this->input->availableBytes() < 2) {
            return false;
        }
        if ($this->input->take(2) !== "\r\n") {
            throw new ParseFailure(400, 'Chunk data is not followed by CRLF.');
        }
        $this->state = ParserState::CHUNK_SIZE;

        return true;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function createBody(): StreamingRequestBody
    {
        return new StreamingRequestBody(
            $this->limits->bodyLowWatermarkBytes,
            $this->limits->bodyHighWatermarkBytes,
            $this->limits->maxPendingBodyBytes,
            function (): void {
                $this->bodyPressured = false;
                $this->syncReadPause();
                $this->schedulePump();
            },
            budget: $this->connection->bufferBudget(),
        );
    }

    private function createWriter(): Http1ResponseWriter
    {
        return new Http1ResponseWriter(
            $this->connection,
            $this->limits,
            $this->method,
            $this->keepAlive,
            function (bool $closeAfter): void {
                $this->handleResponseEnd($closeAfter);
            },
            fn(string $accept, ?string $subprotocol, WebSocketOptions $options): WebSocketSession => ($this->webSocketOwner ??= new WebSocketUpgradeOwner(
                $this->loop,
                $this->connection,
                $this->input,
                function (): void {
                    $this->prepareWebSocketHandoff();
                },
            ))->upgrade($accept, $subprotocol, $options, $this->body),
        );
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \Throwable
     */
    private function dispatchRequest(): void
    {
        $headers = new Headers($this->headerFields);
        $head = $this->requestHeadValidator->validate(
            $headers,
            $this->limits->maxBodyBytes,
            $this->method,
            $this->target,
        );

        ++$this->requestCount;
        $this->keepAlive = !$this->draining
            && !$head->closeRequested
            && $this->requestCount < $this->limits->maxKeepAliveRequests;
        $this->bodyReceived = 0;
        $this->discardBody = false;
        $this->responseEnded = false;
        $this->responseCloseAfter = false;

        $body = $this->createBody();
        $writer = $this->createWriter();
        $this->body = $body;
        $this->writer = $writer;
        $this->configureRequestBody($head, $body);
        $this->sendContinueIfNeeded($head, $writer);

        $request = new HttpRequest(
            $this->method,
            $this->target,
            ProtocolVersion::HTTP_1_1,
            $headers,
            $body,
            $this->connection->peerAddress(),
            $this->connection->localAddress(),
            $this->connection->isEncrypted(),
        );

        try {
            ($this->handler)($request, $writer);
        } catch (Throwable $failure) {
            $body->cancel(false);
            $this->connection->abort(CloseReason::LOCAL_ABORT);

            throw $failure;
        }

        if ($this->shouldWaitForResponse($body)) {
            $this->waitingResponse = true;
            $this->state = ParserState::WAIT_RESPONSE;
            $this->syncReadPause();
        }
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function fail(int $status): void
    {
        if ($this->closed) {
            return;
        }
        $this->connectionFailure = ApplicationErrorClass::fromHttp1Failure($status);
        $this->cancelTimer($this->headerTimer);
        $this->cancelTimer($this->bodyTimer);
        $this->headerTimer = $this->bodyTimer = null;
        $this->waitingResponse = false;
        $this->bodyPressured = false;
        $this->syncReadPause();
        $this->body?->cancel();

        if ($this->writer !== null && $this->writer->isStarted()) {
            $this->connection->abort(CloseReason::PROTOCOL_ERROR);

            return;
        }
        $wire = sprintf(
            "HTTP/1.1 %d %s\r\nconnection: close\r\ncontent-length: 0\r\n\r\n",
            $status,
            self::ERROR_PHRASES[$status] ?? 'Bad Request',
        );
        $result = $this->connection->write($wire);
        if (!$result->accepted()) {
            $this->connection->abort(CloseReason::PROTOCOL_ERROR);

            return;
        }
        $this->connection->closeGracefully();
    }

    /**
     * @throws \Throwable
     */
    private function finishBody(?Headers $trailers = null): void
    {
        $this->cancelTimer($this->bodyTimer);
        $this->bodyTimer = null;
        $body = $this->body;
        $body?->finish($trailers);
        if ($this->body !== $body) {
            return;
        }
        $this->bodyPressured = false;
        $this->syncReadPause();

        if ($this->responseEnded) {
            $this->finishExchange($this->responseCloseAfter);

            return;
        }
        $this->waitingResponse = true;
        $this->state = ParserState::WAIT_RESPONSE;
        $this->syncReadPause();
    }

    /**
     * @throws \Throwable
     */
    private function finishExchange(bool $closeAfter): void
    {
        if ($closeAfter) {
            $this->connection->closeGracefully();

            return;
        }
        $this->resetExchange();
    }

    /**
     * @throws \Throwable
     */
    private function handleEof(): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->state !== ParserState::REQUEST_LINE || $this->input->availableBytes() > 0) {
            $this->pump();
        }
        if ($this->incompleteInboundOnEof()) {
            $this->fail(400);
        }
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function handleHeaderTimeout(): void
    {
        $this->headerTimer = null;
        if (!$this->closed && ($this->state === ParserState::REQUEST_LINE || $this->state === ParserState::HEADERS)) {
            $this->fail(408);
        }
    }

    /**
     * @throws \Throwable
     */
    private function handleResponseEnd(bool $closeAfter): void
    {
        if ($this->closed) {
            return;
        }
        $this->responseEnded = true;
        $this->responseCloseAfter = $closeAfter;
        if ($this->body === null || !$this->body->ended()) {
            $this->discardBody = true;
            $this->body?->discardBuffered();
            $this->bodyPressured = false;
            $this->syncReadPause();
            $this->schedulePump();

            return;
        }
        $this->finishExchange($closeAfter);
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     */
    /**
     * Check current state after pump callbacks, which may synchronously close
     * this connection or consume the final buffered request bytes.
     */
    private function incompleteInboundOnEof(): bool
    {
        return !$this->closed
            && ($this->state !== ParserState::REQUEST_LINE || $this->input->bufferedBytes() > 0);
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    private function parseChunkSizeLine(): bool
    {
        $line = $this->input->readLine($this->limits->maxChunkLineBytes, 400);
        if ($line === null) {
            return false;
        }
        $size = $this->chunkSizeDecoder->decode(
            $line,
            $this->limits->maxBodyBytes,
            $this->bodyReceived,
        );
        if ($size === 0) {
            $this->trailerFields = [];
            $this->trailerBytes = 0;
            $this->trailerCount = 0;
            $this->state = ParserState::TRAILERS;

            return true;
        }
        $this->remainingChunk = $size;
        $this->state = ParserState::CHUNK_DATA;

        return true;
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \Throwable
     */
    private function parseHeaderLine(): bool
    {
        $line = $this->input->readFieldLine($this->limits, $this->headerBytes, $this->headerCount, 'header');
        if ($line === null) {
            return false;
        }
        if ($line === '') {
            $this->cancelTimer($this->headerTimer);
            $this->headerTimer = null;
            $this->dispatchRequest();

            return true;
        }
        $this->headerFields[] = $this->syntax->headerField($line);

        return true;
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    private function parseRequestLine(): bool
    {
        if ($this->input->availableBytes() === 0) {
            return false;
        }
        $this->armHeaderTimer();
        $line = $this->input->readLine($this->limits->maxRequestLineBytes, 414);
        if ($line === null) {
            return false;
        }
        [$this->method, $this->target] = $this->syntax->requestLine($line);
        $this->state = ParserState::HEADERS;

        return true;
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \Throwable
     */
    private function parseTrailerLine(): bool
    {
        $line = $this->input->readFieldLine($this->limits, $this->trailerBytes, $this->trailerCount, 'trailer');
        if ($line === null) {
            return false;
        }
        if ($line === '') {
            $this->assertUploadDeadline($this->loop->now());
            $this->finishBody(new Headers($this->trailerFields));

            return true;
        }
        $this->trailerFields[] = $this->syntax->trailerField($line);

        return true;
    }

    private function prepareWebSocketHandoff(): void
    {
        $this->cancelTimer($this->headerTimer);
        $this->cancelTimer($this->bodyTimer);
        $this->headerTimer = $this->bodyTimer = null;
        $this->waitingResponse = false;
        $this->bodyPressured = false;
        $this->keepAlive = false;
        $this->state = ParserState::WAIT_RESPONSE;
        $this->connection->resumeReads();
        $this->body = null;
        $this->writer = null;
    }

    /**
     * @throws \Throwable
     */
    private function pump(): void
    {
        if ($this->closed || $this->pumping || $this->webSocketOwner?->active() === true) {
            return;
        }
        $this->pumping = true;

        try {
            for ($steps = 0; $steps < $this->limits->maxParserStepsPerTick; ++$steps) {
                if (!$this->step()) {
                    return;
                }
            }
            $this->schedulePump();
        } catch (ParseFailure $failure) {
            $this->fail($failure->status);
        } catch (Throwable $throwable) {
            $this->connection->abort(CloseReason::PROTOCOL_ERROR);

            throw $throwable;
        } finally {
            $this->pumping = false;
        }
    }

    /**
     * @throws \Throwable
     */
    private function resetExchange(): void
    {
        if ($this->draining) {
            $this->connection->closeGracefully();

            return;
        }

        $this->state = ParserState::REQUEST_LINE;
        $this->method = '';
        $this->target = '';
        $this->headerFields = [];
        $this->headerBytes = 0;
        $this->headerCount = 0;
        $this->trailerFields = [];
        $this->trailerBytes = 0;
        $this->trailerCount = 0;
        $this->remainingBody = 0;
        $this->remainingChunk = 0;
        $this->bodyReceived = 0;
        $this->discardBody = false;
        $this->bodyPressured = false;
        $this->waitingResponse = false;
        $this->responseEnded = false;
        $this->responseCloseAfter = false;
        $this->body = null;
        $this->writer = null;
        $this->syncReadPause();
        $this->armHeaderTimer();
        if ($this->input->availableBytes() > 0) {
            $this->schedulePump();
        }
    }

    private function scheduleBodyTimer(float $delay): void
    {
        $this->bodyTimer = $this->loop->delay($delay, function (): void {
            $this->bodyTimer = null;
            $this->checkBodyDeadline();
        });
    }

    private function schedulePump(): void
    {
        if ($this->closed || $this->pumpHandle !== null) {
            return;
        }
        $this->pumpHandle = $this->loop->defer(function (int $handle): void {
            if ($this->pumpHandle !== $handle) {
                return;
            }
            $this->pumpHandle = null;
            $this->pump();
        });
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function sendContinueIfNeeded(RequestHead $head, Http1ResponseWriter $writer): void
    {
        if (!$head->expectsContinue()) {
            return;
        }
        $result = $writer->informational(100);
        if (!$result->accepted()) {
            throw new ParseFailure(503, 'Unable to queue 100 Continue response.');
        }
    }

    /**
     * Re-read state after application callbacks may have finished the response
     * or advanced the request body while handling a newly dispatched request.
     */
    private function shouldWaitForResponse(StreamingRequestBody $body): bool
    {
        return $this->body === $body && $body->ended() && !$this->responseEnded;
    }

    private function step(): bool
    {
        if ($this->closed) {
            return false;
        }

        return match ($this->state) {
            ParserState::REQUEST_LINE => $this->parseRequestLine(),
            ParserState::HEADERS => $this->parseHeaderLine(),
            ParserState::FIXED_BODY => $this->consumeBodyBytes($this->remainingBody, false),
            ParserState::CHUNK_SIZE => $this->parseChunkSizeLine(),
            ParserState::CHUNK_DATA => $this->consumeBodyBytes($this->remainingChunk, true),
            ParserState::CHUNK_CRLF => $this->consumeChunkCrlf(),
            ParserState::TRAILERS => $this->parseTrailerLine(),
            ParserState::WAIT_RESPONSE => false,
        };
    }

    private function syncReadPause(): void
    {
        if ($this->bodyPressured || $this->waitingResponse) {
            $this->connection->pauseReads();

            return;
        }
        $this->connection->resumeReads();
    }
}
