<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;
use Infocyph\Runwire\Http\Client\ClientBodyReadyInterface;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Internal\Http2WebSocketTransport;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\Internal\ByteQueue;
use Infocyph\Runwire\Network\WriteResult;

/** @internal Bounded tunnel producer for the existing fair HTTP/2 upload scheduler. */
final class Http2WebSocketUpload implements ClientBodyReadyInterface
{
    private const int HIGH_WATER = 65_536;

    private const int LIMIT = 1_048_592;

    private const int LOW_WATER = 32_768;

    private readonly ByteQueue $queue;

    public ?Http2WebSocketTransport $transport = null;

    private ?int $drain = null;

    private bool $ending = false;

    private bool $pressured = false;

    /** @var (Closure():void)|null */
    private ?Closure $ready = null;

    /** Create a bounded upload queue using the connection byte budget. */
    public function __construct(private readonly LoopInterface $loop, ?ByteBudget $budget)
    {
        $this->queue = new ByteQueue($budget);
    }

    /** Count WebSocket frame bytes waiting for H2 upload credit. */
    public function bytes(): int
    {
        return $this->queue->bytes();
    }

    /** Complete only after END_STREAM has been requested and queued bytes are drained. */
    #[\Override]
    public function eof(): bool
    {
        return $this->ending && $this->queue->isEmpty();
    }

    /** Report the current stream-local upload watermarks. */
    public function pressured(): bool
    {
        return $this->pressured;
    }

    /** @throws \Throwable */
    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        $bytes = $this->queue->read($maxBytes);
        if ($this->pressured && $this->bytes() <= self::LOW_WATER) {
            $this->pressured = false;
            $this->drain ??= $this->loop->defer(function (int $handle): void {
                if ($this->drain === $handle) {
                    $this->drain = null;
                    $this->transport?->notifyOutboundDrain();
                }
            });
        }

        return $bytes;
    }

    /** @throws \Throwable */
    public function retire(): void
    {
        $this->ready = null;
        $this->ending = true;
        $this->queue->clear();
        $this->transport = null;
        if ($this->drain !== null) {
            $this->loop->cancel($this->drain);
            $this->drain = null;
        }
    }

    /** @return Closure():void */
    #[\Override]
    public function subscribeReadable(callable $ready): Closure
    {
        $this->ready = $ready(...);

        return function (): void {
            $this->ready = null;
        };
    }

    /** WebSocket close terminates the DATA stream without HTTP trailers. */
    #[\Override]
    public function trailers(): ?Headers
    {
        return null;
    }

    /** @throws \Throwable */
    public function write(string $bytes, bool $end): WriteResult
    {
        if ($this->ending) {
            return new WriteResult(WriteState::CLOSED, $this->bytes());
        }
        $length = strlen($bytes);
        if ($length > min(self::LIMIT - $this->bytes(), $this->queue->budgetAvailable())) {
            return new WriteResult(WriteState::REJECTED_LIMIT, $this->bytes());
        }
        $this->queue->append($bytes);
        $this->ending = $end;
        $this->pressured = $this->pressured || $this->bytes() >= self::HIGH_WATER;
        $this->ready?->__invoke();

        return new WriteResult($this->pressured ? WriteState::PRESSURED : WriteState::ACCEPTED, $this->bytes());
    }
}
