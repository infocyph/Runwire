<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2;

use Closure;
use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\InformationalResponseWriterInterface;
use Infocyph\Runwire\Http\Internal\ResponseSemantics;
use Infocyph\Runwire\Http\Internal\ResponseTerminalState;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;
use InvalidArgumentException;
use LogicException;

/**
 * Writes bounded HTTP/2 responses through stream-aware scheduling callbacks.
 */
final class Http2ResponseWriter implements InformationalResponseWriterInterface
{
    /** @var Closure(): void */
    private readonly Closure $onEnd;

    /** @var Closure(Closure(): void): void */
    private readonly Closure $registerDrain;

    /** @var Closure(string, bool): WriteResult */
    private readonly Closure $sendData;

    /** @var Closure(int, list<array{0: string, 1: string}>): WriteResult */
    private readonly Closure $sendHeaders;

    /** @var Closure(list<array{0: string, 1: string}>, string): ?WriteResult|null */
    private readonly ?Closure $sendOneShot;

    private readonly ResponseTerminalState $terminal;

    private int $bodyBytes = 0;

    private bool $bodySuppressed = false;

    private ?int $contentLength = null;

    private bool $ended = false;

    private int $informationalCount = 0;

    private bool $started = false;

    /**
     * @param callable(int, list<array{0: string, 1: string}>): WriteResult $sendHeaders
     * @param callable(string, bool): WriteResult $sendData
     * @param callable(Closure(): void): void $registerDrain
     * @param callable(): void $onEnd
     * @param (callable(list<array{0: string, 1: string}>, string): ?WriteResult)|null $sendOneShot
     */
    public function __construct(
        private readonly string $requestMethod,
        callable $sendHeaders,
        callable $sendData,
        callable $registerDrain,
        callable $onEnd,
        ?callable $sendOneShot = null,
    ) {
        $this->sendHeaders = Closure::fromCallable($sendHeaders);
        $this->sendData = Closure::fromCallable($sendData);
        $this->registerDrain = Closure::fromCallable($registerDrain);
        $this->onEnd = Closure::fromCallable($onEnd);
        $this->sendOneShot = $sendOneShot === null ? null : Closure::fromCallable($sendOneShot);
        $this->terminal = new ResponseTerminalState();
    }

    /**
     * End the response, optionally with one final data chunk.
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function end(string $finalChunk = ''): WriteResult
    {
        if ($this->ended) {
            return $this->closedResult();
        }
        if (!$this->started) {
            $implicit = $this->prepareImplicitEnd($finalChunk);
            if ($implicit !== null) {
                return $implicit;
            }
        }

        if ($this->bodySuppressed) {
            $this->bodyBytes += strlen($finalChunk);

            return $this->finish(($this->sendData)('', true));
        }

        if ($this->contentLength !== null) {
            $next = $this->bodyBytes + strlen($finalChunk);
            if ($next !== $this->contentLength) {
                throw new LogicException(
                    $next > $this->contentLength
                        ? 'HTTP response body exceeds declared Content-Length.'
                        : 'HTTP response body is shorter than declared Content-Length.',
                );
            }
        }

        $result = ($this->sendData)($finalChunk, true);
        if ($result->accepted()) {
            $this->bodyBytes += strlen($finalChunk);
        }

        return $this->finish($result);
    }

    /**
     * Send provisional response metadata without starting the final response.
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function informational(int $status, ?Headers $headers = null): WriteResult
    {
        if ($this->ended) {
            return $this->closedResult();
        }
        if ($this->started) {
            throw new LogicException('Informational HTTP response requires an unstarted final response.');
        }
        $headers ??= new Headers();
        ResponseSemantics::assertInformational($status, $headers, false, $this->informationalCount + 1);
        [$fields] = $this->normalizeHeaders($headers);
        $block = [[':status', (string) $status]];
        foreach ($fields as $field) {
            $block[] = [$field->name, $field->value];
        }
        $result = ($this->sendHeaders)($status, $block);
        if ($result->accepted()) {
            ++$this->informationalCount;
        }

        return $result;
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
     * Register a callback invoked when stream write pressure drains.
     */
    #[\Override]
    public function onDrain(callable $callback): self
    {
        $consumer = Closure::fromCallable($callback);
        ($this->registerDrain)(function () use ($consumer): void {
            if (!$this->ended) {
                $consumer($this);
            }
        });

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
     * @throws \LogicException
     */
    #[\Override]
    public function start(int $status = 200, ?Headers $headers = null): WriteResult
    {
        if ($this->ended) {
            return $this->closedResult();
        }
        if ($this->started) {
            throw new LogicException('HTTP response has already started.');
        }
        ResponseSemantics::assertFinalStatus($status);

        [$fields, $contentLength] = $this->normalizeHeaders($headers ?? new Headers());
        ResponseSemantics::assertContentLength($status, $contentLength);
        $bodySuppressed = ResponseSemantics::suppressesBody($this->requestMethod === 'HEAD', $status);
        if ($status === 204 && $contentLength !== null) {
            $fields = array_values(array_filter($fields, static fn(HeaderField $field): bool => $field->name !== 'content-length'));
            $contentLength = null;
        }

        /** @var list<array{0: string, 1: string}> $block */
        $block = [[':status', (string) $status]];
        foreach ($fields as $field) {
            $block[] = [$field->name, $field->value];
        }
        $result = ($this->sendHeaders)($status, $block);
        if (!$result->accepted()) {
            return $result;
        }

        $this->started = true;
        $this->bodySuppressed = $bodySuppressed;
        $this->contentLength = $contentLength;

        return $result;
    }

    /**
     * Write a response data chunk.
     * @throws \LogicException
     */
    #[\Override]
    public function write(string $chunk): WriteResult
    {
        if ($this->ended) {
            return $this->closedResult();
        }
        if (!$this->started) {
            $start = $this->start();
            if (!$start->accepted()) {
                return $start;
            }
        }
        if ($chunk === '') {
            return ($this->sendData)('', false);
        }
        if ($this->bodySuppressed) {
            $this->bodyBytes += strlen($chunk);

            return ($this->sendData)('', false);
        }
        if ($this->contentLength !== null && $this->bodyBytes + strlen($chunk) > $this->contentLength) {
            throw new LogicException('HTTP response body exceeds declared Content-Length.');
        }

        $result = ($this->sendData)($chunk, false);
        if ($result->accepted()) {
            $this->bodyBytes += strlen($chunk);
        }

        return $result;
    }

    private function closedResult(): WriteResult
    {
        return new WriteResult(WriteState::CLOSED, 0);
    }

    /**
     * @throws \Throwable
     */
    private function endOneShot(string $finalChunk): ?WriteResult
    {
        if ($this->sendOneShot === null) {
            return null;
        }

        $contentLength = strlen($finalChunk);
        $bodySuppressed = ResponseSemantics::suppressesBody($this->requestMethod === 'HEAD', 200);
        $headers = [
            [':status', '200'],
            ['content-length', (string) $contentLength],
        ];
        $result = ($this->sendOneShot)($headers, $bodySuppressed ? '' : $finalChunk);
        if ($result === null || !$result->accepted()) {
            return $result;
        }

        $this->started = true;
        $this->bodySuppressed = $bodySuppressed;
        $this->contentLength = $contentLength;
        $this->bodyBytes = $contentLength;

        return $this->finish($result);
    }

    /**
     * @throws \Throwable
     */
    private function finish(WriteResult $result): WriteResult
    {
        if (!$result->accepted()) {
            return $result;
        }
        $this->ended = true;
        ($this->onEnd)();
        $this->terminal->terminate($this);

        return $result;
    }

    /**
     * @return array{0: list<HeaderField>, 1: ?int}
     * @throws \InvalidArgumentException
     */
    private function normalizeHeaders(Headers $headers): array
    {
        $fields = [];
        $contentLength = null;
        foreach ($headers->fields() as $field) {
            if (in_array($field->name, ['connection', 'proxy-connection', 'keep-alive', 'transfer-encoding', 'upgrade'], true)) {
                throw new InvalidArgumentException(sprintf('Connection-specific response field "%s" is forbidden in HTTP/2.', $field->name));
            }
            if ($field->name === 'content-length') {
                $contentLength = ResponseSemantics::mergeContentLength($contentLength, $field->value);
            }
            $fields[] = $field;
        }

        return [$fields, $contentLength];
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function prepareImplicitEnd(string $finalChunk): ?WriteResult
    {
        $oneShot = $this->endOneShot($finalChunk);
        if ($oneShot !== null) {
            return $oneShot;
        }

        $start = $this->start(200, new Headers([
            new HeaderField('content-length', (string) strlen($finalChunk)),
        ]));

        return $start->accepted() ? null : $start;
    }
}
