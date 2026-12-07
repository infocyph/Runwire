<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Closure;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;

/**
 * Adapts host callbacks to the common HTTP response writer contract.
 */
final class CallbackResponseWriter implements ResponseWriterInterface
{
    /** @var Closure(): void */
    private readonly Closure $endCallback;

    private readonly int $maxBodyBytes;

    /** @var Closure(int, Headers): void */
    private readonly Closure $startCallback;

    private readonly ResponseTerminalState $terminal;

    /** @var Closure(string): void */
    private readonly Closure $writeCallback;

    private int $bodyBytes = 0;

    private ?int $contentLength = null;

    private bool $ended = false;

    private bool $started = false;

    private int $status = 200;

    /**
     * @param callable(int, Headers): void $startCallback
     * @param callable(string): void $writeCallback
     * @param callable(): void $endCallback
     * @throws \InvalidArgumentException
     */
    public function __construct(
        callable $startCallback,
        callable $writeCallback,
        callable $endCallback,
        int $maxBodyBytes,
        private readonly bool $headRequest = false,
        private readonly ?RequestContext $requestContext = null,
    ) {
        if ($maxBodyBytes < 1) {
            throw new InvalidArgumentException('Maximum host response body size must be positive.');
        }

        $this->endCallback = Closure::fromCallable($endCallback);
        $this->maxBodyBytes = $maxBodyBytes;
        $this->startCallback = Closure::fromCallable($startCallback);
        $this->writeCallback = Closure::fromCallable($writeCallback);
        $this->terminal = new ResponseTerminalState();
    }

    /**
     * End the response, optionally writing a final chunk first.
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function end(string $finalChunk = ''): WriteResult
    {
        if ($this->ended) {
            return new WriteResult(WriteState::CLOSED, 0);
        }

        $result = $finalChunk === '' ? $this->ensureStarted() : $this->write($finalChunk);
        if (!$result->accepted()) {
            return $result;
        }

        $this->assertCompleteLength();
        $this->ended = true;

        try {
            ($this->endCallback)();
        } catch (CancelledException $error) {
            return $this->closeTransport($error);
        }

        $this->terminal->terminate($this);

        return new WriteResult(WriteState::ACCEPTED, 0);
    }

    /**
     * Determine whether the response has ended.
     */
    #[\Override]
    public function isEnded(): bool
    {
        return $this->ended;
    }

    /**
     * Determine whether response headers have been started.
     */
    #[\Override]
    public function isStarted(): bool
    {
        return $this->started;
    }

    /**
     * Register a drain callback for this non-buffering writer.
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
     * Register a callback invoked when response ownership becomes terminal.
     * @throws \OverflowException
     */
    #[\Override]
    public function onTerminal(callable $callback): self
    {
        $this->terminal->observe($this, $callback);

        return $this;
    }

    /**
     * Start the response with status and headers.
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

        $headers ??= new Headers();
        $contentLength = ResponseSemantics::contentLength($headers);
        ResponseSemantics::assertContentLength($status, $contentLength);

        $this->status = $status;
        $this->contentLength = $contentLength;
        $this->started = true;
        ($this->startCallback)($status, $headers);

        return new WriteResult(WriteState::ACCEPTED, 0);
    }

    /**
     * Write a bounded response body chunk.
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
        if ($this->contentLength !== null && $this->bodyBytes + $length > $this->contentLength) {
            throw new LogicException('HTTP response body exceeds declared Content-Length.');
        }
        if ($length > $this->maxBodyBytes - $this->bodyBytes) {
            return new WriteResult(WriteState::REJECTED_LIMIT, 0);
        }

        try {
            ($this->writeCallback)($chunk);
        } catch (CancelledException $error) {
            return $this->closeTransport($error);
        }

        $this->bodyBytes += $length;

        return new WriteResult(WriteState::ACCEPTED, 0);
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

    /**
     * @throws \Throwable
     */
    private function closeTransport(CancelledException $error): WriteResult
    {
        if ($error->reason !== CancellationReason::TRANSPORT_CANCELLED || $this->requestContext === null) {
            throw $error;
        }

        $this->ended = true;
        $this->requestContext->cancel(CancellationReason::TRANSPORT_CANCELLED);
        $this->terminal->terminate($this);

        return new WriteResult(WriteState::CLOSED, 0);
    }

    private function ensureStarted(): WriteResult
    {
        return $this->started ? new WriteResult(WriteState::ACCEPTED, 0) : $this->start();
    }

    private function suppressesBody(): bool
    {
        return ResponseSemantics::suppressesBody($this->headRequest, $this->status);
    }
}
