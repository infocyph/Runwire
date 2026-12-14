<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Host;

use Closure;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Internal\ResponseSemantics;
use Infocyph\Runwire\Http\Internal\ResponseTerminalState;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;

/**
 * Streams bounded HTTP responses through a RoadRunner session.
 */
final class RoadRunnerResponseWriter implements ResponseWriterInterface
{
    private readonly int $maxBodyBytes;

    private readonly ResponseTerminalState $terminal;

    private int $bodyBytes = 0;

    private ?int $contentLength = null;

    private bool $ended = false;

    private Headers $headers;

    private bool $started = false;

    private int $status = 200;

    /**
     * Creates a RoadRunner response writer with an optional HEAD body suppression mode.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly RoadRunnerSessionInterface $session,
        int $maxBodyBytes,
        private readonly bool $headRequest = false,
        private readonly ?RequestContext $requestContext = null,
    ) {
        if ($maxBodyBytes < 1) {
            throw new InvalidArgumentException('Maximum RoadRunner response body size must be positive.');
        }

        $this->headers = new Headers();
        $this->maxBodyBytes = $maxBodyBytes;
        $this->terminal = new ResponseTerminalState();
    }

    /**
     * Finishes the response, optionally writing a final body chunk.
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function end(string $finalChunk = ''): WriteResult
    {
        if ($this->ended) {
            return new WriteResult(WriteState::CLOSED, 0);
        }

        $started = $this->ensureStarted();
        if (!$started->accepted()) {
            return $started;
        }

        if ($finalChunk !== '' && !$this->suppressesBody()) {
            $length = strlen($finalChunk);
            if ($this->contentLength !== null && $length > $this->contentLength - $this->bodyBytes) {
                throw new LogicException('HTTP response body exceeds declared Content-Length.');
            }
            if ($length > $this->maxBodyBytes - $this->bodyBytes) {
                return new WriteResult(WriteState::REJECTED_LIMIT, 0);
            }

            if ($this->contentLength !== null && $length !== $this->contentLength - $this->bodyBytes) {
                throw new LogicException('HTTP response body is shorter than declared Content-Length.');
            }
            $this->bodyBytes += $length;

            return $this->finish($finalChunk);
        }

        $this->assertCompleteLength();

        return $this->finish('');
    }

    /**
     * Reports whether the response has ended.
     */
    #[\Override]
    public function isEnded(): bool
    {
        return $this->ended;
    }

    /**
     * Reports whether response status and headers have been started.
     */
    #[\Override]
    public function isStarted(): bool
    {
        return $this->started;
    }

    /**
     * Registers an immediate drain callback for this non-buffering writer.
     */
    #[\Override]
    public function onDrain(callable $callback): ResponseWriterInterface
    {
        if (!$this->ended) {
            Closure::fromCallable($callback)($this);
        }

        return $this;
    }

    /**
     * Registers a callback invoked when response ownership becomes terminal.
     * @throws \OverflowException
     */
    #[\Override]
    public function onTerminal(callable $callback): self
    {
        $this->terminal->observe($this, $callback);

        return $this;
    }

    /**
     * Starts the response with status and optional headers.
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function start(int $status = 200, ?Headers $headers = null): WriteResult
    {
        if ($this->ended) {
            return new WriteResult(WriteState::CLOSED, 0);
        }
        ResponseSemantics::assertFinalStatus($status);
        if ($this->started) {
            return new WriteResult(WriteState::ACCEPTED, 0);
        }

        $this->headers = $headers ?? new Headers();
        $this->contentLength = ResponseSemantics::contentLength($this->headers);
        ResponseSemantics::assertContentLength($status, $this->contentLength);
        $this->started = true;
        $this->status = $status;

        return new WriteResult(WriteState::ACCEPTED, 0);
    }

    /**
     * Writes one response body chunk through the RoadRunner session.
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function write(string $chunk): WriteResult
    {
        if ($this->ended) {
            return new WriteResult(WriteState::CLOSED, 0);
        }

        $started = $this->ensureStarted();
        if (!$started->accepted() || $chunk === '' || $this->suppressesBody()) {
            return $started;
        }

        $length = strlen($chunk);
        if ($this->contentLength !== null && $length > $this->contentLength - $this->bodyBytes) {
            throw new LogicException('HTTP response body exceeds declared Content-Length.');
        }
        if ($length > $this->maxBodyBytes - $this->bodyBytes) {
            return new WriteResult(WriteState::REJECTED_LIMIT, 0);
        }

        $result = $this->send($chunk, false);
        if ($result->accepted()) {
            $this->bodyBytes += $length;
        }

        return $result;
    }

    /**
     * @throws \LogicException
     */
    private function assertCompleteLength(): void
    {
        if ($this->suppressesBody() || $this->contentLength === null || $this->bodyBytes === $this->contentLength) {
            return;
        }

        throw new LogicException('HTTP response body is shorter than declared Content-Length.');
    }

    private function ensureStarted(): WriteResult
    {
        return $this->started ? new WriteResult(WriteState::ACCEPTED, 0) : $this->start();
    }

    /**
     * @throws \Throwable
     */
    private function finish(string $body): WriteResult
    {
        $result = $this->send($body, true);
        if ($result->accepted()) {
            $this->ended = true;
            $this->terminal->terminate($this);
        }

        return $result;
    }

    /** @return array<string, list<string>> */
    private function headerMap(): array
    {
        $headers = [];
        foreach ($this->headers->fields() as $field) {
            $headers[$field->name][] = $field->value;
        }

        return $headers;
    }

    /**
     * @throws \Throwable
     */
    private function send(string $body, bool $endOfStream): WriteResult
    {
        try {
            $this->session->respond($this->status, $body, $this->headerMap(), $endOfStream);
        } catch (CancelledException $error) {
            if ($error->reason !== CancellationReason::TRANSPORT_CANCELLED || $this->requestContext === null) {
                throw $error;
            }

            $this->ended = true;
            $this->requestContext->cancel(CancellationReason::TRANSPORT_CANCELLED);
            $this->terminal->terminate($this);

            return new WriteResult(WriteState::CLOSED, 0);
        }

        return new WriteResult(WriteState::ACCEPTED, 0);
    }

    private function suppressesBody(): bool
    {
        return ResponseSemantics::suppressesBody($this->headRequest, $this->status);
    }
}
