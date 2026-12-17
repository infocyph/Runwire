<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2\Internal;

use Closure;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\WriteResult;
use LogicException;
use Throwable;
use WeakReference;

/** @internal RFC 8441 transport: one HTTP/2 stream, never a physical socket owner. */
final class Http2WebSocketTransport
{
    /** @var (Closure(string, bool):WriteResult)|null */
    private ?Closure $send;

    /** @var (Closure(CloseReason):void)|null */
    private ?Closure $reset;

    private bool $closed = false;

    private bool $endSent = false;

    private ?Closure $onClose = null;

    private ?Closure $onData = null;

    private ?Closure $onEof = null;

    private ?object $owner = null;

    private bool $paused = false;

    /**
     * @param callable(string,bool):WriteResult $send
     * @param callable(CloseReason):void $reset
     */
    public function __construct(
        private ?Http2Stream $stream,
        private readonly ?ByteBudget $budget,
        callable $send,
        callable $reset,
    ) {
        $this->send = $send(...);
        $this->reset = $reset(...);
    }

    /** Abort only the extended CONNECT stream. */
    public function abort(CloseReason $reason = CloseReason::LOCAL_ABORT): void
    {
        if ($this->closed) {
            return;
        }
        // The physical connection is never retired for a tunnel-local fault.
        ($this->reset)?->__invoke($reason);
    }

    /** Share the enclosing connection's existing aggregate memory budget. */
    public function bufferBudget(): ?ByteBudget
    {
        return $this->budget;
    }

    /** Queue END_STREAM behind accepted WebSocket bytes. */
    public function closeGracefully(): void
    {
        if ($this->closed || $this->endSent) {
            return;
        }
        $this->endSent = true;
        if ($this->send?->__invoke('', true)->accepted() !== true) {
            $this->abort();
        }
    }

    /** Notify EOF after a bounded parser turn, not before its last buffered frame. */
    public function finishReadTurn(): void
    {
        if (!$this->closed && $this->stream?->body->eof() === true && !$this->paused) {
            $eof = $this->onEof;
            $this->onEof = null;
            $eof?->__invoke();
            $this->closeGracefully();
        }
    }

    /**
     * @param callable():void $onData
     * @param callable():void $onDrain
     * @param callable():void $onEof
     * @throws \LogicException
     */
    public function handoffCallbacks(object $owner, callable $onData, callable $onDrain, callable $onEof): void
    {
        $stream = $this->stream;
        if ($this->owner !== null || $stream === null || $this->closed) {
            throw new LogicException('HTTP/2 WebSocket stream has no available callback ownership.');
        }
        $this->owner = $owner;
        $this->onData = $onData(...);
        $this->onEof = $onEof(...);
        $reference = WeakReference::create($this);
        $drain = $onDrain(...);
        $stream->drainCallback = static function () use ($reference, $drain): void {
            try {
                $drain();
            } catch (Throwable) {
                $reference->get()?->abort(CloseReason::WRITE_ERROR);
            }
        };
        $notify = static function () use ($reference): void {
            $reference->get()?->notifyData();
        };
        $stream->body->onData($notify);
        $stream->body->onEnd($notify);
    }

    /** Report stream-local write pressure. */
    public function isWritePressured(): bool
    {
        return $this->stream?->writePressured ?? false;
    }

    /** @param callable():void $callback */
    public function onClose(callable $callback): self
    {
        if ($this->closed) {
            $callback();
        } else {
            $this->onClose = $callback(...);
        }

        return $this;
    }

    /** Stop consuming this stream, withholding its receive credit. */
    public function pauseReads(): void
    {
        $this->paused = true;
    }

    /** Report bytes still owned by the stream scheduler. */
    public function pendingWriteBytes(): int
    {
        return $this->stream?->outbound->bytes() ?? 0;
    }

    /**
     * Read only this stream's body and release its own receive credit.
     * @throws \InvalidArgumentException
     */
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        return $this->paused || $this->closed ? '' : ($this->stream?->body->read($maxBytes) ?? '');
    }

    /** Report readable data, independently of the connection's other streams. */
    public function receivedBytes(): int
    {
        return $this->paused || $this->closed ? 0 : ($this->stream?->body->bufferedBytes() ?? 0);
    }

    /** Retire callbacks belonging to the exact WebSocket session. */
    public function releaseCallbacks(object $owner): void
    {
        if ($this->owner !== $owner) {
            return;
        }
        $this->owner = null;
        $this->onData = null;
        $this->onEof = null;
        if ($this->stream !== null) {
            $this->stream->drainCallback = null;
        }
    }

    /** Resume this stream without changing physical socket read admission. */
    public function resumeReads(): void
    {
        $this->paused = false;
        $this->notifyData();
    }

    /** Called by the HTTP/2 stream owner on RST, completion or connection loss. */
    public function retire(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $callback = $this->onClose;
        $this->onClose = null;
        $this->onData = null;
        $this->onEof = null;
        $this->owner = null;
        if ($this->stream !== null) {
            $this->stream->drainCallback = null;
        }

        $this->stream = null;
        $this->send = null;
        $this->reset = null;

        try {
            $callback?->__invoke();
        } catch (Throwable) {
            // A tunnel cleanup observer cannot fail a healthy HTTP/2 sibling.
        }
    }

    /** Admit bounded WebSocket wire bytes to the shared fair DATA scheduler. */
    public function write(string $data): WriteResult
    {
        if ($this->send === null || $this->closed || $this->endSent) {
            return new WriteResult(WriteState::CLOSED, $this->pendingWriteBytes());
        }

        return ($this->send)($data, false);
    }

    private function notifyData(): void
    {
        if (!$this->closed && !$this->paused) {
            try {
                ($this->onData)?->__invoke();
            } catch (Throwable) {
                $this->abort();
            }
        }
    }
}
