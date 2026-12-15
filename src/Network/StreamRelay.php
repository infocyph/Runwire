<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\RequestDeadline;
use InvalidArgumentException;
use Throwable;

/**
 * Bounded full-duplex relay between two exclusively owned stream connections.
 *
 * Each direction forwards at most one tick budget without copying the whole
 * inbound buffer. Downstream write pressure suspends upstream transport reads.
 * Cleartext TCP/Unix peers independently propagate write FIN once their
 * forwarded data drains; TLS cannot use raw TCP half-close.
 */
final class StreamRelay
{
    private bool $closed = false;

    private bool $closing = false;

    /** @var array<int, int> */
    private array $continuations = [];

    private ?int $deadlineTimer = null;

    private bool $forwardingLeft = false;

    private bool $forwardingRight = false;

    private bool $leftEofForwarded = false;

    private bool $rightEofForwarded = false;

    private bool $started = false;

    private ?CancellationSubscription $subscription = null;

    private int $toLeftBytes = 0;

    private int $toRightBytes = 0;

    /**
     * Validate exclusive endpoints and bounded per-tick forwarding budgets.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $left,
        private readonly Connection $right,
        private readonly int $chunkBytes = 16_384,
        private readonly int $maxBytesPerTick = 65_536,
        private readonly ?CancellationToken $cancellation = null,
        private readonly ?RequestDeadline $deadline = null,
    ) {
        if ($left === $right || $chunkBytes < 1 || $chunkBytes > 65_536
            || $maxBytesPerTick < $chunkBytes || $maxBytesPerTick > 1_048_576) {
            throw new InvalidArgumentException('Invalid bounded stream relay endpoints or forwarding limits.');
        }
    }

    /**
     * Abort both connections and release their reactor handles exactly once.
     * @throws \Throwable
     */
    public function close(): void
    {
        if ($this->closing) {
            return;
        }
        $this->closed = true;
        $this->closing = true;

        try {
            $failure = ConnectionCallbackDispatcher::retire(
                null,
                function (): void {
                    $this->subscription?->unsubscribe();
                    $this->subscription = null;
                },
                function (): void {
                    if ($this->deadlineTimer !== null) {
                        $this->loop->cancel($this->deadlineTimer);
                        $this->deadlineTimer = null;
                    }
                },
                fn() => $this->cancelContinuation(1),
                fn() => $this->cancelContinuation(0),
                fn() => $this->retireEndpoint($this->left),
                fn() => $this->retireEndpoint($this->right),
            );
        } finally {
            $this->closing = false;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Whether both relay directions have been terminated. */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Take ownership of both established connections and begin forwarding.
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function start(): void
    {
        if ($this->started || $this->closed) {
            throw new InvalidArgumentException('Stream relay can only be started once while open.');
        }
        $this->started = true;

        try {
            if (!$this->armLifecycle()) {
                return;
            }
            if (!$this->left->isEncrypted() && !$this->right->isEncrypted()) {
                $this->left->preservePeerEof();
                $this->right->preservePeerEof();
            }
            $this->left->handoffCallbacks(
                $this,
                function (): void {
                    $this->forward(true);
                },
                function (): void {
                    $this->resume(false);
                },
                function (): void {
                    $this->onEof(true);
                },
            );
            $this->right->handoffCallbacks(
                $this,
                function (): void {
                    $this->forward(false);
                },
                function (): void {
                    $this->resume(true);
                },
                function (): void {
                    $this->onEof(false);
                },
            );
            $this->left->onClose(function (): void {
                $this->close();
            });
            $this->right->onClose(function (): void {
                $this->close();
            });
        } catch (Throwable $error) {
            try {
                $this->close();
            } finally {
                throw $error;
            }
        }
    }

    /** @return array{toLeft:int,toRight:int} Exact accepted relay bytes per direction. */
    public function transferredBytes(): array
    {
        return ['toLeft' => $this->toLeftBytes, 'toRight' => $this->toRightBytes];
    }

    /**
     * @throws \Throwable
     */
    private function armLifecycle(): bool
    {
        $token = $this->cancellation;
        if ($token !== null && $token->isCancelled()) {
            $this->close();

            return false;
        }

        $tokenDeadline = $token?->deadline();
        $timeout = min(
            $this->deadline?->remainingSeconds() ?? INF,
            $tokenDeadline?->remainingSeconds() ?? INF,
        );
        if ($timeout <= 0) {
            $this->close();

            return false;
        }
        if (is_finite($timeout)) {
            $this->deadlineTimer = $this->loop->delay($timeout, function (): void {
                $this->close();
            });
        }

        $subscription = $token?->onCancel(function (): void {
            $this->close();
        });
        if ($this->closed) {
            $subscription?->unsubscribe();

            return false;
        }
        $this->subscription = $subscription;

        return true;
    }

    /**
     * Retain a rejected handle for another explicit close attempt.
     * @throws \Throwable
     */
    private function cancelContinuation(int $direction): void
    {
        $handle = $this->continuations[$direction] ?? null;
        if ($handle !== null) {
            $this->loop->cancel($handle);
            unset($this->continuations[$direction]);
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function completeDirection(bool $fromLeft): void
    {
        if ($this->closed || ($fromLeft ? $this->leftEofForwarded : $this->rightEofForwarded)) {
            return;
        }
        $source = $fromLeft ? $this->left : $this->right;
        if (!$source->peerReadClosed() || $source->receivedBytes() > 0) {
            return;
        }
        if ($fromLeft) {
            $this->leftEofForwarded = true;
        } else {
            $this->rightEofForwarded = true;
        }
        $destination = $fromLeft ? $this->right : $this->left;
        $destination->shutdownWriteAfterDrain(function (): void {
            $this->finishIfFullyDrained();
        });
        $this->finishIfFullyDrained();
    }

    /**
     * @throws \Throwable
     */
    private function finishIfFullyDrained(): void
    {
        if ($this->left->peerReadClosed() && $this->right->peerReadClosed()
            && $this->left->state() === ConnectionState::HALF_CLOSED
            && $this->right->state() === ConnectionState::HALF_CLOSED) {
            $this->close();
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function forward(bool $fromLeft): void
    {
        if ($this->closed || isset($this->continuations[$fromLeft ? 1 : 0])
            || ($fromLeft ? $this->forwardingLeft : $this->forwardingRight)) {
            return;
        }
        if ($fromLeft) {
            $this->forwardingLeft = true;
        } else {
            $this->forwardingRight = true;
        }

        try {
            $this->transfer($fromLeft);
        } catch (Throwable $error) {
            try {
                $this->close();
            } finally {
                throw $error;
            }
        } finally {
            if ($fromLeft) {
                $this->forwardingLeft = false;
            } else {
                $this->forwardingRight = false;
            }
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function manageReadPressure(Connection $source, Connection $destination, bool $fromLeft): void
    {
        if ($source->peerReadClosed() && $source->receivedBytes() === 0) {
            $this->completeDirection($fromLeft);

            return;
        }
        if ($destination->isWritePressured() || $destination->availableWriteBytes() === 0) {
            $source->pauseReads();

            return;
        }
        if ($source->receivedBytes() > 0) {
            $source->pauseReads();
            $this->scheduleContinuation($fromLeft);

            return;
        }
        $source->resumeReads();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function moveChunk(Connection $source, Connection $destination, bool $fromLeft, int $remaining): int
    {
        $available = min($destination->availableWriteBytes(), $remaining, $this->chunkBytes);
        if ($available === 0) {
            return 0;
        }
        $bytes = $source->read($available);
        if ($bytes === '') {
            return 0;
        }
        if (!$destination->write($bytes)->accepted()) {
            $this->close();

            return 0;
        }
        $length = strlen($bytes);
        if ($fromLeft) {
            $this->toRightBytes += $length;
        } else {
            $this->toLeftBytes += $length;
        }

        return $length;
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function onEof(bool $fromLeft): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->left->isEncrypted() || $this->right->isEncrypted()) {
            // Encrypted peers require authenticated close_notify, not raw FIN.
            $this->close();

            return;
        }
        $this->forward($fromLeft);
        $this->completeDirection($fromLeft);
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function resume(bool $fromLeft): void
    {
        if ($this->closed) {
            return;
        }
        $this->forward($fromLeft);
    }

    /** @throws \Throwable */
    private function retireEndpoint(Connection $connection): void
    {
        try {
            if ($connection->callbacksOwnedBy($this)) {
                $connection->releaseCallbacks($this);
            }
        } finally {
            $connection->abort();
        }
    }

    /** @throws \Throwable */
    private function scheduleContinuation(bool $fromLeft): void
    {
        $direction = $fromLeft ? 1 : 0;
        if (isset($this->continuations[$direction])) {
            return;
        }
        $this->continuations[$direction] = $this->loop->defer(function (int $id) use ($direction, $fromLeft): void {
            if (($this->continuations[$direction] ?? null) !== $id) {
                return;
            }
            unset($this->continuations[$direction]);
            $this->forward($fromLeft);
        });
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function transfer(bool $fromLeft): void
    {
        $source = $fromLeft ? $this->left : $this->right;
        $destination = $fromLeft ? $this->right : $this->left;
        $remaining = $this->maxBytesPerTick;

        while (!$this->closed && $source->receivedBytes() > 0 && $remaining > 0) {
            $moved = $this->moveChunk($source, $destination, $fromLeft, $remaining);
            if ($moved === 0) {
                break;
            }
            $remaining -= $moved;
        }
        if (!$this->closed) {
            $this->manageReadPressure($source, $destination, $fromLeft);
        }
    }
}
