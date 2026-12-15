<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\WebSocket\Internal\WebSocketFrame;
use Infocyph\Runwire\WebSocket\Internal\WebSocketFrameParser;
use Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException;
use Infocyph\Runwire\WebSocket\Internal\WebSocketWireCodec;
use InvalidArgumentException;
use OverflowException;
use Throwable;

/**
 * Owns one bounded native RFC 6455 WebSocket connection after HTTP/1 upgrade.
 */
final class WebSocketSession
{
    private const int MAX_DRAIN_OBSERVERS = 16;

    private readonly ?ByteBudget $budget;

    private readonly Connection $connection;

    private readonly LoopInterface $loop;

    private readonly WebSocketOptions $options;

    private readonly WebSocketFrameParser $parser;

    /** @var Closure(self, int, string): void|null */
    private ?Closure $closeCallback = null;

    private int $closeCode = 1006;

    private bool $closed = false;

    private string $closeReason = '';

    private bool $closeSent = false;

    private ?int $closeTimer = null;

    private bool $closing = false;

    /** @var list<Closure(self): void> */
    private array $drainCallbacks = [];

    private int $fragmentBudgetBytes = 0;

    private string $fragmentBuffer = '';

    private ?int $fragmentOpcode = null;

    private ?int $heartbeatTimer;

    private float $lastActivityAt;

    /** @var Closure(self, WebSocketMessage): void|null */
    private ?Closure $messageCallback = null;

    private bool $peerCloseReceived = false;

    private bool $pumpScheduled = false;

    /**
     * @internal WebSocket sessions are created by the HTTP/1 upgrade owner.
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
        $this->budget = $connection->bufferBudget();
        $this->connection = $connection;
        $this->loop = self::retainLoop($loop);
        $this->options = self::retainOptions($options);
        $this->parser = new WebSocketFrameParser($this->options, $this->budget, expectMasked: !$this->clientMode);
        $this->lastActivityAt = $this->loop->now();
        $this->heartbeatTimer = null;

        $connection->handoffCallbacks(
            $this,
            function (): void {
                $this->schedulePump();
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

            $this->scheduleHeartbeat($this->options->heartbeatIntervalSeconds);

            $this->parser->append($initialBytes);
            if ($initialBytes !== '' || $connection->receivedBytes() > 0) {
                $this->schedulePump();
            }
        } catch (Throwable $error) {
            $connection->abort(CloseReason::LOCAL_ABORT);

            throw $error;
        }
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

    /**
     * Ask an upgraded session to stop accepting application work during worker drain.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function drain(): void
    {
        if ($this->closed || $this->closing) {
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
     *
     * @param callable(self, WebSocketMessage): void $callback
     */
    public function onMessage(callable $callback): self
    {
        if (!$this->closed) {
            $this->messageCallback = $callback(...);
        }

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
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function sendBinary(string $payload): WriteResult
    {
        $this->assertOutboundMessage($payload, false);

        return $this->sendApplicationFrame(0x2, $payload);
    }

    /**
     * Send one bounded UTF-8 text message.
     * @throws \InvalidArgumentException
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

    private static function retainLoop(LoopInterface $loop): LoopInterface
    {
        return $loop;
    }

    private static function retainOptions(WebSocketOptions $options): WebSocketOptions
    {
        return $options;
    }

    /**
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     */
    private function appendFragment(string $payload): void
    {
        $length = strlen($payload);
        if (strlen($this->fragmentBuffer) + $length > $this->options->maxMessageBytes) {
            throw new WebSocketProtocolException(1009, 'Fragmented WebSocket message exceeds the configured ceiling.');
        }
        if ($this->budget !== null && !$this->budget->reserve($length)) {
            throw new WebSocketProtocolException(1009, 'WebSocket worker byte budget is exhausted by fragmented input.');
        }

        $this->fragmentBudgetBytes += $length;
        $this->fragmentBuffer .= $payload;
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

    private function cancelTimer(?int $timer): void
    {
        if ($timer !== null) {
            $this->loop->cancel($timer);
        }
    }

    private function clearFragment(): void
    {
        if ($this->fragmentBudgetBytes > 0) {
            $this->budget?->release($this->fragmentBudgetBytes);
        }
        $this->fragmentBudgetBytes = 0;
        $this->fragmentBuffer = '';
        $this->fragmentOpcode = null;
    }

    /**
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     * @throws \Throwable
     */
    private function deliver(int $opcode, string $payload): void
    {
        if ($opcode === 0x1 && !WebSocketWireCodec::validUtf8($payload)) {
            throw new WebSocketProtocolException(1007, 'WebSocket text message contains invalid UTF-8.');
        }
        if (strlen($payload) > $this->options->maxMessageBytes) {
            throw new WebSocketProtocolException(1009, 'WebSocket message exceeds the configured ceiling.');
        }
        if ($this->messageCallback === null) {
            throw new WebSocketProtocolException(1008, 'WebSocket message arrived before a message handler was registered.');
        }

        try {
            ($this->messageCallback)($this, new WebSocketMessage($payload, $opcode === 0x2));
        } catch (Throwable) {
            $this->protocolFailure(1011, 'message handler failed');
        }
    }

    private function dispatchFrame(WebSocketFrame $frame): void
    {
        if ($this->closeSent && $frame->opcode < 0x8) {
            return;
        }
        $this->lastActivityAt = $this->loop->now();

        match ($frame->opcode) {
            0x0 => $this->handleContinuation($frame),
            0x1, 0x2 => $this->handleDataFrame($frame),
            0x8 => $this->handlePeerClose($frame->payload),
            0x9 => $this->handlePing($frame->payload),
            0xA => null,
            default => throw new WebSocketProtocolException(1002, 'Unsupported WebSocket opcode.'),
        };
    }

    private function finishClosed(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closing = true;
        $this->retireHeartbeat();
        $this->cancelTimer($this->closeTimer);
        $this->closeTimer = null;
        $this->clearFragment();
        $this->parser->discardBuffered();

        try {
            $this->connection->releaseCallbacks($this);
        } catch (Throwable) {
            // Connection teardown owns callback release if the transport already discarded them.
        }

        $callback = $this->closeCallback;
        $this->closeCallback = null;
        $this->messageCallback = null;
        $this->drainCallbacks = [];

        try {
            $callback?->__invoke($this, $this->closeCode, $this->closeReason);
        } catch (Throwable) {
            // Close observers are isolated from transport teardown.
        }
    }

    /**
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     * @throws \Throwable
     */
    private function handleContinuation(WebSocketFrame $frame): void
    {
        if ($this->fragmentOpcode === null) {
            throw new WebSocketProtocolException(1002, 'Unexpected WebSocket continuation frame.');
        }

        $opcode = $this->fragmentOpcode;
        $this->appendFragment($frame->payload);
        if (!$frame->fin) {
            return;
        }

        $payload = $this->fragmentBuffer;
        $this->clearFragment();
        $this->deliver($opcode, $payload);
    }

    /**
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     * @throws \Throwable
     */
    private function handleDataFrame(WebSocketFrame $frame): void
    {
        if ($this->fragmentOpcode !== null) {
            throw new WebSocketProtocolException(1002, 'New WebSocket data frame arrived during fragmentation.');
        }

        if ($frame->fin) {
            $this->deliver($frame->opcode, $frame->payload);

            return;
        }

        $this->fragmentOpcode = $frame->opcode;
        $this->appendFragment($frame->payload);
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

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function heartbeat(): void
    {
        if ($this->closed || $this->closing) {
            return;
        }

        $idle = $this->loop->now() - $this->lastActivityAt;
        $remaining = $this->options->idleTimeoutSeconds - $idle;
        if ($remaining <= 0.0) {
            $this->close(1001, 'idle timeout');

            return;
        }

        $untilPing = $this->options->heartbeatIntervalSeconds - $idle;
        if ($untilPing <= 0.0 && !$this->ping()->accepted()) {
            $this->connection->abort(CloseReason::WRITE_ERROR);

            return;
        }
        $this->scheduleHeartbeat(min($remaining, $untilPing > 0.0 ? $untilPing : $this->options->heartbeatIntervalSeconds));
    }

    private function retireHeartbeat(): void
    {
        $handle = $this->heartbeatTimer;
        $this->heartbeatTimer = null;
        $this->cancelTimer($handle);
    }

    /**
     * Arm one monotonic liveness check; no timer churn on inbound frames.
     * @throws \Throwable
     */
    private function scheduleHeartbeat(float $seconds): void
    {
        if ($this->isClosing()) {
            return;
        }
        $this->heartbeatTimer = $this->loop->delay(max(0.000_001, $seconds), function (int $handle): void {
            if ($this->heartbeatTimer !== $handle) {
                return;
            }
            $this->heartbeatTimer = null;
            try {
                $this->heartbeat();
            } catch (Throwable $error) {
                $this->connection->abort(CloseReason::LOCAL_ABORT);

                throw $error;
            }
        });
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
        if ($this->drainCallbacks === []) {
            return;
        }

        $callbacks = $this->drainCallbacks;
        $this->drainCallbacks = [];
        foreach ($callbacks as $callback) {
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

    /**
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function pump(): void
    {
        $this->pumpScheduled = false;
        if ($this->closed) {
            return;
        }

        try {
            $available = $this->connection->receivedBytes();
            if ($available > 0) {
                $this->parser->append($this->connection->read(min(
                    $available,
                    $this->options->maxReadBytesPerTurn,
                )));
            }

            $processed = 0;
            while ($processed < $this->options->maxFramesPerTurn && !$this->connection->isWritePressured()) {
                $frames = $this->parser->parse(1);
                if ($frames === []) {
                    break;
                }

                $this->dispatchFrame($frames[0]);
                ++$processed;
                if ($this->isClosed()) {
                    return;
                }
            }

            if (
                !$this->connection->isWritePressured()
                && (
                    $this->connection->receivedBytes() > 0
                    || $processed === $this->options->maxFramesPerTurn
                )
            ) {
                $this->schedulePump();
            }
        } catch (WebSocketProtocolException $error) {
            $this->protocolFailure($error->closeCode, $error->getMessage());
        }
    }

    private function schedulePump(): void
    {
        if ($this->closed || $this->pumpScheduled) {
            return;
        }

        $this->loop->defer(function (): void {
            $this->pump();
        });
        $this->pumpScheduled = true;
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function sendApplicationFrame(int $opcode, string $payload): WriteResult
    {
        if ($this->closed || $this->closing) {
            return new WriteResult(WriteState::CLOSED, $this->connection->pendingWriteBytes());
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
        } catch (Throwable $error) {
            $this->connection->abort(CloseReason::LOCAL_ABORT);

            throw $error;
        }

        $result = $this->sendFrame(0x8, $payload, true);
        if (!$result->accepted()) {
            $this->connection->abort(CloseReason::LOCAL_ABORT);

            return $result;
        }

        try {
            $this->closeTimer ??= $this->loop->delay(
                $this->options->closeTimeoutSeconds,
                function (): void {
                    if (!$this->closed) {
                        $this->connection->abort(CloseReason::LOCAL_ABORT);
                    }
                },
            );
        } catch (Throwable $error) {
            // Without the deadline, a closing peer could retain the connection indefinitely.
            $this->connection->abort(CloseReason::LOCAL_ABORT);

            throw $error;
        }

        if ($this->peerCloseReceived) {
            $this->connection->closeGracefully();
        }

        return $result;
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function sendFrame(int $opcode, string $payload, bool $allowClosing): WriteResult
    {
        if ($this->closed || (!$allowClosing && $this->closing)) {
            return new WriteResult(WriteState::CLOSED, $this->connection->pendingWriteBytes());
        }

        $wire = $this->clientMode
            ? WebSocketWireCodec::clientFrame($opcode, $payload)
            : WebSocketWireCodec::frame($opcode, $payload);
        $result = $this->connection->write($wire);
        if ($result->pressured()) {
            $this->connection->pauseReads();
        }

        return $result;
    }
}
