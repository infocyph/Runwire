<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

use Closure;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** @internal Owns bounded buffered or explicitly streamed message assembly. */
trait WebSocketMessageStreamTrait
{
    /** @var Closure(self,string,bool,bool):void|null */
    private ?Closure $chunkCallback = null;

    private int $fragmentBudgetBytes = 0;

    private string $fragmentBuffer = '';

    private ?int $fragmentOpcode = null;

    private ?WebSocketDeflate $inflater = null;

    /** @var Closure(self, WebSocketMessage): void|null */
    private ?Closure $messageCallback = null;

    private int $outboundBytes = 0;

    private ?int $outboundOpcode = null;

    private string $outboundTail = '';

    private int $streamBytes = 0;

    private string $streamTail = '';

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

    private function clearFragment(): void
    {
        if ($this->fragmentBudgetBytes > 0) {
            $this->budget?->release($this->fragmentBudgetBytes);
        }
        $this->fragmentBudgetBytes = 0;
        $this->fragmentBuffer = '';
        $this->fragmentOpcode = null;
        $this->inflater = null;
        $this->streamBytes = 0;
        $this->streamTail = '';
    }

    private function commitOutboundFragment(int $opcode, int $length, string $tail, bool $final): void
    {
        $this->outboundOpcode = $final ? null : $opcode;
        $this->outboundBytes = $final ? 0 : $this->outboundBytes + $length;
        $this->outboundTail = $final ? '' : $tail;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     */
    private function decodeFrame(WebSocketFrame|WebSocketCompressedFrame $frame): string
    {
        if ($frame instanceof WebSocketCompressedFrame) {
            $this->inflater = new WebSocketDeflate(
                $this->options->maxMessageBytes,
                $this->options->maxMessageBytes + $this->options->maxFramePayloadBytes,
                $this->budget,
            );
        }
        $payload = $this->inflater === null
            ? $frame->payload
            : $this->inflater->decode($frame->payload, $frame->fin);
        if ($frame->fin) {
            $this->inflater = null;
        }

        return $payload;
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

    /**
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     * @throws \Throwable
     */
    private function deliverChunk(int $opcode, string $payload, bool $final): void
    {
        if (strlen($payload) > $this->options->maxMessageBytes - $this->streamBytes) {
            throw new WebSocketProtocolException(1009, 'Streamed WebSocket message exceeds the configured ceiling.');
        }
        if ($opcode === 0x1) {
            try {
                $this->streamTail = WebSocketUtf8Stream::tail($this->streamTail, $payload, $final);
            } catch (InvalidArgumentException) {
                throw new WebSocketProtocolException(1007, 'Streamed WebSocket text contains invalid UTF-8.');
            }
        }
        $this->streamBytes += strlen($payload);
        if ($final) {
            $this->clearFragment();
        }

        try {
            $this->chunkCallback?->__invoke($this, $payload, $opcode === 0x2, $final);
        } catch (Throwable) {
            $this->protocolFailure(1011, 'message handler failed');
        }
    }

    /**
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     * @throws \Throwable
     */
    private function handleContinuation(WebSocketFrame|WebSocketCompressedFrame $frame): void
    {
        if ($this->fragmentOpcode === null) {
            throw new WebSocketProtocolException(1002, 'Unexpected WebSocket continuation frame.');
        }

        $opcode = $this->fragmentOpcode;
        $decoded = $this->decodeFrame($frame);
        if ($this->chunkCallback !== null) {
            $this->deliverChunk($opcode, $decoded, $frame->fin);

            return;
        }
        $this->appendFragment($decoded);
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
    private function handleDataFrame(WebSocketFrame|WebSocketCompressedFrame $frame): void
    {
        if ($this->fragmentOpcode !== null) {
            throw new WebSocketProtocolException(1002, 'New WebSocket data frame arrived during fragmentation.');
        }

        $decoded = $this->decodeFrame($frame);
        if ($this->chunkCallback !== null) {
            $this->fragmentOpcode = $frame->opcode;
            $this->deliverChunk($frame->opcode, $decoded, $frame->fin);

            return;
        }

        if ($frame->fin) {
            $this->deliver($frame->opcode, $decoded);

            return;
        }

        $this->fragmentOpcode = $frame->opcode;
        $this->appendFragment($decoded);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function writeMessageFragment(string $payload, bool $binary, bool $final): WriteResult
    {
        if ($this->closed || $this->closing) {
            return new WriteResult(WriteState::CLOSED, $this->connection->pendingWriteBytes());
        }
        $opcode = $binary ? 0x2 : 0x1;
        if ($this->outboundOpcode !== null && $this->outboundOpcode !== $opcode) {
            throw new LogicException('WebSocket continuation must retain its original message type.');
        }
        $length = strlen($payload);
        if ($length > $this->options->maxFramePayloadBytes || $length > $this->options->maxMessageBytes - $this->outboundBytes) {
            throw new InvalidArgumentException('Outbound WebSocket fragment exceeds the configured ceiling.');
        }
        $tail = $binary ? '' : WebSocketUtf8Stream::tail($this->outboundTail, $payload, $final);
        $result = $this->sendFrame($this->outboundOpcode === null ? $opcode : 0x0, $payload, false, $final);
        if ($result->accepted() && !$this->isClosing()) {
            $this->commitOutboundFragment($opcode, $length, $tail, $final);
        }

        return $result;
    }
}
