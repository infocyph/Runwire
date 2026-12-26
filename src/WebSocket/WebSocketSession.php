<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket;

use Closure;
use Infocyph\Runwire\Http\Http2\Internal\Http2WebSocketTransport;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\WebSocket\Internal\WebSocketDeflate;
use Infocyph\Runwire\WebSocket\Internal\WebSocketFrameParser;
use Infocyph\Runwire\WebSocket\Internal\WebSocketHeartbeatTrait;
use Infocyph\Runwire\WebSocket\Internal\WebSocketMessageStreamTrait;
use Infocyph\Runwire\WebSocket\Internal\WebSocketReceiveTrait;
use Infocyph\Runwire\WebSocket\Internal\WebSocketWireCodec;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

/**
 * Owns one bounded native RFC 6455 session over an upgraded socket or HTTP/2 stream.
 */
final class WebSocketSession
{
    use WebSocketHeartbeatTrait;
    use WebSocketMessageStreamTrait;
    use WebSocketReceiveTrait;

    private const int MAX_DRAIN_OBSERVERS = 16;

    private const int MAX_OPPORTUNISTIC_COMPRESSION_BYTES = 65_536;

    private const int MIN_OPPORTUNISTIC_COMPRESSION_BYTES = 256;

    private const int OUTBOUND_DEFLATE_WORKSPACE_BYTES = 524_288;

    private ?ByteBudget $budget;

    /** @var Closure(self, int, string): void|null */
    private ?Closure $closeCallback = null;

    private int $closeCode = 1006;

    private bool $closed = false;

    private string $closeReason = '';

    private bool $closeSent = false;

    private ?int $closeTimer = null;

    private bool $closing = false;

    private Connection|Http2WebSocketTransport $connection;

    /** @var list<Closure(self): void> */
    private array $drainCallbacks = [];

    private LoopInterface $loop;

    private WebSocketOptions $options;

    private WebSocketFrameParser $parser;

    private bool $peerCloseReceived = false;

    /**
     * @internal Created by an HTTP/1 upgrade or an HTTP/2 extended CONNECT owner.
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function __construct(
        LoopInterface $loop,
        Connection $connection,
        WebSocketOptions $options = new WebSocketOptions(),
        private readonly ?string $selectedSubprotocol = null,
        string $initialBytes = '',
        private readonly bool $clientMode = false,
    ) {
        $this->initialize($loop, $connection, $options, $initialBytes);
    }

    /**
     * Construct the same closed session type over an H2 stream without changing the published socket constructor.
     * @internal
     * @throws \Throwable
     */
    public static function forHttp2(
        LoopInterface $loop,
        Http2WebSocketTransport $transport,
        WebSocketOptions $options,
        ?string $subprotocol,
    ): self {
        return self::forHttp2Role($loop, $transport, $options, $subprotocol, false);
    }

    /**
     * @internal Drive the same frame and message state machine in the client role.
     * @throws \Throwable
     */
    public static function forOutboundHttp2(
        LoopInterface $loop,
        Http2WebSocketTransport $transport,
        WebSocketOptions $options,
        ?string $subprotocol,
    ): self {
        return self::forHttp2Role($loop, $transport, $options, $subprotocol, true);
    }

    /**
     * Begin a standards-compliant close handshake.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function close(int $code = 1000, string $reason = ''): WriteResult
    {
        if ($this->closed) {
            $failure = $this->retireTimers();
            if ($failure !== null) {
                throw $failure;
            }

            return new WriteResult(WriteState::CLOSED, $this->connection->pendingWriteBytes());
        }
        WebSocketWireCodec::assertCloseCode($code);
        WebSocketWireCodec::assertUtf8($reason, 'WebSocket close reason');
        if (strlen($reason) > 123) {
            throw new InvalidArgumentException('WebSocket close reason cannot exceed 123 bytes.');
        }
        if ($this->closeSent) {
            return new WriteResult(
                $this->connection->isWritePressured() ? WriteState::PRESSURED : WriteState::ACCEPTED,
                $this->connection->pendingWriteBytes(),
            );
        }

        return $this->sendClosePayload(pack('n', $code) . $reason, $code, $reason);
    }

    /** Report whether the no-context-takeover compression profile was negotiated. */
    public function compressionNegotiated(): bool
    {
        return $this->options->compressionEnabled();
    }

    /**
     * Ask an upgraded session to stop accepting application work during worker drain.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function drain(): void
    {
        if ($this->closing) {
            return;
        }

        $this->close(1001, 'server shutdown');
    }

    /**
     * Determine whether the session is fully closed.
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Determine whether a close handshake is in progress.
     */
    public function isClosing(): bool
    {
        return $this->closing;
    }

    /**
     * Register one close observer.
     *
     * @param callable(self, int, string): void $callback
     */
    public function onClose(callable $callback): self
    {
        $consumer = $callback(...);
        if ($this->closed) {
            $consumer($this, $this->closeCode, $this->closeReason);

            return $this;
        }

        $this->closeCallback = $consumer;

        return $this;
    }

    /**
     * Register a callback for the next write-pressure relief event.
     *
     * @param callable(self): void $callback
     * @throws \OverflowException
     */
    public function onDrain(callable $callback): self
    {
        if ($this->closed) {
            return $this;
        }
        if (count($this->drainCallbacks) >= self::MAX_DRAIN_OBSERVERS) {
            throw new OverflowException('WebSocket drain observer limit exceeded.');
        }

        $this->drainCallbacks[] = $callback(...);

        return $this;
    }

    /**
     * Register the message consumer for fully reassembled text and binary messages.
     * After opting into streaming, the chunk consumer remains the sole owner.
     *
     * @param callable(self, WebSocketMessage): void $callback
     */
    public function onMessage(callable $callback): self
    {
        if (!$this->closed && $this->chunkCallback === null) {
            $this->messageCallback = $callback(...);
        }

        return $this;
    }

    /**
     * Receive bounded provisional message chunks; final=true commits whole-message validity.
     * The consumer must discard uncommitted chunks on close. Register before any message.
     * @param callable(self, string, bool, bool):void $callback Session, bytes, binary, final.
     * @throws \LogicException
     */
    public function onMessageChunk(callable $callback): self
    {
        if ($this->closed) {
            return $this;
        }
        if ($this->messageCallback !== null || $this->fragmentOpcode !== null || $this->chunkCallback !== null) {
            throw new LogicException('WebSocket chunk consumers must be selected before message delivery.');
        }
        $this->chunkCallback = $callback(...);

        return $this;
    }

    /**
     * Send a WebSocket ping control frame.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function ping(string $payload = ''): WriteResult
    {
        if (strlen($payload) > 125) {
            throw new InvalidArgumentException('WebSocket ping payload cannot exceed 125 bytes.');
        }

        return $this->sendApplicationFrame(0x9, $payload);
    }

    /**
     * Send one bounded binary message.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function sendBinary(string $payload): WriteResult
    {
        $this->assertOutboundMessage($payload, false);

        return $this->sendApplicationFrame(0x2, $payload);
    }

    /**
     * Explicitly compress one binary message, with a fresh dictionary for this message alone.
     * @throws \Throwable
     */
    public function sendCompressedBinary(string $payload): WriteResult
    {
        return $this->sendCompressedMessage(0x2, $payload);
    }

    /**
     * Explicitly compress one UTF-8 text message; do not combine secrets with untrusted input.
     * @throws \Throwable
     */
    public function sendCompressedText(string $payload): WriteResult
    {
        return $this->sendCompressedMessage(0x1, $payload);
    }

    /**
     * Send a complete message, using negotiated deflate only when authorized for this payload.
     * @throws \Throwable
     */
    public function sendMessage(WebSocketMessage $message, bool $compressionEligible = false): WriteResult
    {
        $length = strlen($message->data);
        if ($compressionEligible && $this->compressionNegotiated()
            && $length >= self::MIN_OPPORTUNISTIC_COMPRESSION_BYTES
            && $length <= min(self::MAX_OPPORTUNISTIC_COMPRESSION_BYTES, $this->options->maxReadBytesPerTurn)) {
            return $this->sendCompressedMessage($message->binary ? 0x2 : 0x1, $message->data, preferSmaller: true);
        }

        return $message->binary ? $this->sendBinary($message->data) : $this->sendText($message->data);
    }

    /**
     * Send one incremental fragment. Retry the same fragment after write rejection.
     * A final accepted fragment commits the message; close to abandon an unfinished message.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function sendMessageFragment(string $payload, bool $binary, bool $final): WriteResult
    {
        return $this->writeMessageFragment($payload, $binary, $final);
    }

    /**
     * Send one bounded UTF-8 text message.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function sendText(string $payload): WriteResult
    {
        $this->assertOutboundMessage($payload, true);

        return $this->sendApplicationFrame(0x1, $payload);
    }

    /**
     * Return the negotiated WebSocket subprotocol.
     */
    public function subprotocol(): ?string
    {
        return $this->selectedSubprotocol;
    }

    /** @throws \Throwable */
    private static function forHttp2Role(
        LoopInterface $loop,
        Http2WebSocketTransport $transport,
        WebSocketOptions $options,
        ?string $subprotocol,
        bool $client,
    ): self {
        // Only this final class is allocated here; no external type or constructor is bypassed.
        $session = new ReflectionClass(self::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(self::class, 'selectedSubprotocol')->setValue($session, $subprotocol);
        new ReflectionProperty(self::class, 'clientMode')->setValue($session, $client);
        $session->initialize($loop, $transport, $options, '');

        return $session;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertOutboundMessage(string $payload, bool $text): void
    {
        if (strlen($payload) > $this->options->maxFramePayloadBytes) {
            throw new InvalidArgumentException('Outbound WebSocket message exceeds the configured frame ceiling.');
        }
        if ($text) {
            WebSocketWireCodec::assertUtf8($payload, 'WebSocket text message');
        }
    }

    /** @throws \Throwable */
    private function cancelTimer(?int $timer): void
    {
        if ($timer === null) {
            return;
        }

        try {
            $this->loop->cancel($timer);
        } catch (Throwable $failure) {
            try {
                $this->loop->cancel($timer);
            } catch (Throwable) {
                throw $failure;
            }
        }
    }

    /** @throws \Throwable */
    private function finishClosed(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closing = true;
        $callback = $this->closeCallback;
        $this->closeCallback = null;
        $this->messageCallback = null;
        $this->chunkCallback = null;
        $this->outboundOpcode = null;
        $this->outboundBytes = 0;
        $this->outboundTail = '';
        $this->drainCallbacks = [];
        $failure = ConnectionCallbackDispatcher::retire(
            $this->retireTimers(),
            $this->clearFragment(...),
            $this->parser->discardBuffered(...),
        );

        try {
            $this->connection->releaseCallbacks($this);
        } catch (Throwable) {
            // Connection teardown owns callback release if the transport already discarded them.
        }

        try {
            $callback?->__invoke($this, $this->closeCode, $this->closeReason);
        } catch (Throwable) {
            // Close observers are isolated from transport teardown.
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function handleEof(): void
    {
        if ($this->closed) {
            return;
        }

        if (!$this->peerCloseReceived) {
            $this->closeCode = 1006;
            $this->closeReason = 'peer closed without WebSocket close frame';
        }
        $this->closing = true;
    }

    /**
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function handlePeerClose(string $payload): void
    {
        [$code, $reason] = WebSocketWireCodec::parseClosePayload($payload);
        $this->peerCloseReceived = true;
        $this->closeCode = $code;
        $this->closeReason = $reason;
        $this->closing = true;

        if (!$this->closeSent) {
            $result = $this->sendClosePayload($payload, $code, $reason);
            if (!$result->accepted()) {
                $this->connection->abort(CloseReason::PROTOCOL_ERROR);

                return;
            }
        }

        $this->connection->closeGracefully();
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function handlePing(string $payload): void
    {
        $result = $this->sendFrame(0xA, $payload, true);
        if (!$result->accepted()) {
            $this->connection->abort(CloseReason::WRITE_ERROR);
        }
    }

    /** @throws \Throwable */
    private function initialize(LoopInterface $loop, Connection|Http2WebSocketTransport $connection, WebSocketOptions $options, string $initialBytes): void
    {
        $this->budget = $connection->bufferBudget();
        $this->connection = $connection;
        $this->loop = $loop;
        $this->options = $options;
        $this->parser = new WebSocketFrameParser($this->options, $this->budget, expectMasked: !$this->clientMode);
        $this->lastActivityAt = $this->loop->now();

        $connection->handoffCallbacks(
            $this,
            function (): void {
                $this->receiveReady();
            },
            function (): void {
                $this->notifyDrain();
            },
            function (): void {
                $this->handleEof();
            },
        );

        try {
            $connection->onClose(function (): void {
                $this->finishClosed();
            });
            if ($this->isClosed()) {
                return;
            }

            $this->parser->append($initialBytes);
            if ($initialBytes !== '' || $connection->receivedBytes() > 0) {
                $this->schedulePump();
            }
            $this->scheduleHeartbeat($this->options->heartbeatIntervalSeconds);
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, static fn() => $connection->abort(CloseReason::LOCAL_ABORT));

            throw $error;
        }
    }

    /**
     * @throws \Throwable
     */
    private function notifyDrain(): void
    {
        if ($this->closed) {
            return;
        }

        $this->connection->resumeReads();
        $this->schedulePump();
        $remaining = count($this->drainCallbacks);
        while ($remaining-- > 0 && !$this->isClosed() && !$this->connection->isWritePressured()) {
            $callback = array_shift($this->drainCallbacks);
            if ($callback === null) {
                return;
            }

            try {
                $callback($this);
            } catch (Throwable) {
                $this->protocolFailure(1011, 'drain handler failed');

                return;
            }
        }
    }

    /**
     * @throws \Throwable
     */
    private function protocolFailure(int $code, string $reason): void
    {
        if ($this->closed) {
            return;
        }

        $this->clearFragment();
        $this->parser->discardBuffered();
        $reason = substr($reason, 0, 123);

        try {
            $this->close($code, $reason);
        } catch (Throwable) {
            $this->connection->abort(CloseReason::PROTOCOL_ERROR);
        }
    }

    private function retireTimers(): ?Throwable
    {
        return ConnectionCallbackDispatcher::retire(
            null,
            $this->retireHeartbeat(...),
            function (): void {
                $this->cancelTimer($this->closeTimer);
                $this->closeTimer = null;
            },
            function (): void {
                $this->cancelTimer($this->pumpHandle);
                $this->pumpHandle = null;
            },
        );
    }

    /**
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function sendApplicationFrame(int $opcode, string $payload): WriteResult
    {
        if ($this->closing) {
            return new WriteResult(WriteState::CLOSED, $this->connection->pendingWriteBytes());
        }

        if ($opcode < 0x8 && $this->outboundOpcode !== null) {
            throw new LogicException('Finish the fragmented WebSocket message before starting another.');
        }

        return $this->sendFrame($opcode, $payload, false);
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function sendClosePayload(string $payload, int $code, string $reason): WriteResult
    {
        $this->closing = true;
        $this->closeSent = true;
        $this->closeCode = $code;
        $this->closeReason = $reason;
        $this->clearFragment();

        try {
            $this->retireHeartbeat();
            $result = $this->sendFrame(0x8, $payload, true);
            if (!$result->accepted()) {
                $this->connection->abort(CloseReason::LOCAL_ABORT);

                return $result;
            }
            if ($this->closed) {
                return $result;
            }
            $this->closeTimer ??= $this->loop->delay(
                $this->options->closeTimeoutSeconds,
                function (int $handle): void {
                    if ($this->closeTimer !== $handle) {
                        return;
                    }
                    $this->closeTimer = null;
                    if (!$this->closed) {
                        $this->connection->abort(CloseReason::LOCAL_ABORT);
                    }
                },
            );
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, fn() => $this->connection->abort(CloseReason::LOCAL_ABORT));

            throw $error;
        }

        if ($this->peerCloseReceived) {
            $this->connection->closeGracefully();
        }

        return $result;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function sendCompressedMessage(int $opcode, string $payload, bool $preferSmaller = false): WriteResult
    {
        if ($this->closing) {
            return new WriteResult(WriteState::CLOSED, $this->connection->pendingWriteBytes());
        }
        if (!$this->options->compressionEnabled() || $this->outboundOpcode !== null) {
            throw new LogicException('Compressed messages require negotiated deflate and no unfinished message.');
        }
        $this->assertOutboundMessage($payload, $opcode === 0x1);
        $budget = $this->budget;
        $reservation = self::OUTBOUND_DEFLATE_WORKSPACE_BYTES + 4 * (strlen($payload) + 1_024);
        if ($budget !== null && !$budget->reserve($reservation)) {
            return $preferSmaller
                ? $this->sendFrame($opcode, $payload, false)
                : new WriteResult(WriteState::REJECTED_LIMIT, $this->connection->pendingWriteBytes());
        }

        try {
            return $this->writeCompressedFrame($opcode, $payload, $preferSmaller);
        } finally {
            $budget?->release($reservation);
        }
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function sendFrame(int $opcode, string $payload, bool $allowClosing, bool $final = true, bool $compressed = false): WriteResult
    {
        if ($this->closed || (!$allowClosing && $this->closing)) {
            return new WriteResult(WriteState::CLOSED, $this->connection->pendingWriteBytes());
        }

        $wire = $this->clientMode
            ? WebSocketWireCodec::clientFragment($opcode, $payload, $final, $compressed)
            : ($final && !$compressed ? WebSocketWireCodec::frame($opcode, $payload) : WebSocketWireCodec::serverFragment($opcode, $payload, $final, $compressed));
        $result = $this->connection->write($wire);
        if ($result->pressured()) {
            $this->connection->pauseReads();
        }

        return $result;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function writeCompressedFrame(int $opcode, string $payload, bool $preferSmaller): WriteResult
    {
        $encoded = WebSocketDeflate::encode($payload);
        if ($preferSmaller && strlen($encoded) >= strlen($payload)) {
            return $this->sendFrame($opcode, $payload, false);
        }
        if (strlen($encoded) > $this->options->maxFramePayloadBytes) {
            throw new InvalidArgumentException('Compressed WebSocket message exceeds the frame ceiling.');
        }

        return $this->sendFrame($opcode, $encoded, false, compressed: true);
    }
}
