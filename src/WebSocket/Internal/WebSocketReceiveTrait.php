<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

use Infocyph\Runwire\Http\Http2\Internal\Http2WebSocketTransport;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Throwable;
use WeakReference;

/** @internal Owns bounded inbound frame dispatch and deferred read admission. */
trait WebSocketReceiveTrait
{
    private ?int $pumpHandle = null;

    /** @throws \Throwable */
    private function dispatchAvailableFrames(): void
    {
        $processed = 0;
        $compressedTurn = false;
        while ($processed < $this->options->maxFramesPerTurn && !$this->connection->isWritePressured()) {
            $frames = $this->parser->parse(1);
            if ($frames === []) {
                break;
            }

            $frame = $frames[0];
            $compressedTurn = $frame instanceof WebSocketCompressedFrame || ($frame->opcode === 0x0 && $this->inflater !== null);
            $this->dispatchFrame($frame);
            ++$processed;
            if ($this->isClosed()) {
                return;
            }
            if ($compressedTurn) {
                break;
            }
        }

        if (!$this->connection->isWritePressured() && $this->hasPendingFrames($processed, $compressedTurn)) {
            $this->schedulePump();
        }
    }

    private function dispatchFrame(WebSocketFrame|WebSocketCompressedFrame $frame): void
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

    private function hasPendingFrames(int $processed, bool $compressedTurn): bool
    {
        return $this->connection->receivedBytes() > 0
            || $processed === $this->options->maxFramesPerTurn
            || ($compressedTurn && $this->parser->bufferedBytes() > 0);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function pump(): void
    {
        $this->pumpHandle = null;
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

            $this->dispatchAvailableFrames();
            if ($this->connection instanceof Http2WebSocketTransport && $this->pumpHandle === null
                && !$this->connection->isWritePressured()) {
                $this->connection->finishReadTurn();
            }
        } catch (WebSocketProtocolException $error) {
            $this->protocolFailure($error->closeCode, $error->getMessage());
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, fn() => $this->connection->abort(CloseReason::LOCAL_ABORT));
            if ($this->connection instanceof Http2WebSocketTransport) {
                return;
            }

            throw $error;
        }
    }

    /**
     * A peer can send its close acknowledgement and EOF in the same read.
     * Consume one bounded protocol turn before transport retirement in that case.
     * @throws \Throwable
     */
    private function receiveReady(): void
    {
        if (!$this->closeSent) {
            $this->schedulePump();

            return;
        }

        try {
            $this->cancelTimer($this->pumpHandle);
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, fn() => $this->connection->abort(CloseReason::LOCAL_ABORT));
            if ($this->connection instanceof Http2WebSocketTransport) {
                return;
            }

            throw $error;
        }

        $this->pump();
    }

    private function schedulePump(): void
    {
        if ($this->closed || $this->pumpHandle !== null) {
            return;
        }

        $owner = WeakReference::create($this);
        $this->pumpHandle = $this->loop->defer(static function (int $handle) use ($owner): void {
            $session = $owner->get();
            if ($session !== null && $session->pumpHandle === $handle) {
                $session->pump();
            }
        });
    }
}
