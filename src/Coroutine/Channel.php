<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine;

use Infocyph\Runwire\Coroutine\Exception\ChannelClosedException;
use Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException;
use Infocyph\Runwire\Coroutine\Internal\ChannelSelectionWaiter;
use Infocyph\Runwire\Coroutine\Internal\ChannelSendWaiter;
use Infocyph\Runwire\Coroutine\Internal\FiberScheduler;
use Infocyph\Runwire\Coroutine\Internal\PrimitiveWaiter;
use InvalidArgumentException;
use SplQueue;

/** Provides bounded or rendezvous message passing between coroutines. */
final class Channel
{
    /** @var SplQueue<mixed> */
    private readonly SplQueue $buffer;

    private bool $closed = false;

    private int $nextWaiterId = 1;

    /** @var array<int, PrimitiveWaiter|ChannelSelectionWaiter> */
    private array $receivers = [];

    /** @var array<int, ChannelSendWaiter|ChannelSelectionWaiter> */
    private array $senders = [];

    /**
     * Creates a channel with the requested buffer capacity and waiter limit.
     *
     * @internal
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly FiberScheduler $scheduler,
        private readonly int $capacity,
        private readonly int $maxWaiters,
    ) {
        if ($capacity < 0) {
            throw new InvalidArgumentException('Coroutine channel capacity must be non-negative.');
        }

        $this->buffer = new SplQueue();
    }

    /** Returns the maximum number of values that may be buffered. */
    public function capacity(): int
    {
        return $this->capacity;
    }

    /**
     * Closes the channel and wakes blocked senders and receivers.
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    public function close(): bool
    {
        if ($this->closed) {
            return false;
        }

        $this->closed = true;
        $this->drainBufferedReceivers();
        $this->rejectSenders();
        $this->rejectReceivers();

        return true;
    }

    /** Reports whether the channel has been closed. */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Receives the next available value, suspending when necessary.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\ChannelClosedException
     * @throws \Throwable
     */
    public function receive(): mixed
    {
        $cancellation = $this->scheduler->currentCancellation();
        $cancellation->throwIfCancelled();

        $value = null;
        if ($this->receiveAvailable($value)) {
            return $value;
        }

        $this->assertWaiterCapacity();
        if ($this->nextWaiterId === PHP_INT_MAX) {
            throw new CoroutineOverflowException('Coroutine primitive waiter handle space is exhausted.');
        }

        $id = $this->nextWaiterId++;
        $waiter = new PrimitiveWaiter($this->scheduler->deferred(), $cancellation);
        $this->receivers[$id] = $waiter;

        try {
            return $waiter->deferred->future()->awaitCommitted();
        } finally {
            unset($this->receivers[$id]);
        }
    }

    /**
     * Register one already validated, non-ready selection case.
     * @internal
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     * @throws \Infocyph\Runwire\Coroutine\Exception\ChannelClosedException
     */
    public function registerSelection(ChannelSelectionWaiter $waiter, bool $sending): int
    {
        if ($this->closed) {
            throw new ChannelClosedException('Cannot register a selection on a closed channel.');
        }
        $this->assertWaiterCapacity();
        if ($this->nextWaiterId === PHP_INT_MAX) {
            throw new CoroutineOverflowException('Coroutine primitive waiter handle space is exhausted.');
        }
        $id = $this->nextWaiterId++;
        if ($sending) {
            $this->senders[$id] = $waiter;
        } else {
            $this->receivers[$id] = $waiter;
        }

        return $id;
    }

    /** @internal Remove only the selection's own registration. */
    public function removeSelection(int $id, bool $sending): void
    {
        if ($sending) {
            unset($this->senders[$id]);
        } else {
            unset($this->receivers[$id]);
        }
    }

    /**
     * Sends a value, suspending until capacity or a receiver is available when necessary.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Coroutine\Exception\ChannelClosedException
     * @throws \Throwable
     */
    public function send(mixed $value): void
    {
        $cancellation = $this->scheduler->currentCancellation();
        $cancellation->throwIfCancelled();
        if ($this->sendAvailable($value)) {
            return;
        }

        $this->assertWaiterCapacity();
        if ($this->nextWaiterId === PHP_INT_MAX) {
            throw new CoroutineOverflowException('Coroutine primitive waiter handle space is exhausted.');
        }

        $id = $this->nextWaiterId++;
        $waiter = new ChannelSendWaiter($this->scheduler->deferred(), $cancellation, $value);
        $this->senders[$id] = $waiter;

        try {
            $waiter->deferred->future()->awaitCommitted();
        } finally {
            unset($this->senders[$id]);
        }
    }

    /** Returns the number of values currently buffered. */
    public function size(): int
    {
        return $this->buffer->count();
    }

    /**
     * Attempt one selection case without yielding or registering a waiter.
     * @internal
     * @throws \Infocyph\Runwire\Coroutine\Exception\ChannelClosedException
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    public function trySelection(ChannelSelectionWaiter $waiter, bool $sending): bool
    {
        $value = null;
        if ($sending ? !$this->sendAvailable($waiter->value) : !$this->receiveAvailable($value)) {
            return false;
        }
        self::deliver($waiter, $value);

        return true;
    }

    /** @internal Selection never registers on another scheduler. */
    public function usesScheduler(FiberScheduler $scheduler): bool
    {
        return $this->scheduler === $scheduler;
    }

    /**
     * Deliver ordinary values unchanged; selection cases share one committed result.
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    private static function deliver(PrimitiveWaiter|ChannelSendWaiter|ChannelSelectionWaiter $waiter, mixed $value): void
    {
        $waiter->deferred->resolve($waiter instanceof ChannelSelectionWaiter
            ? ['index' => $waiter->index, 'value' => $value]
            : $value);
    }

    private static function eligible(PrimitiveWaiter|ChannelSendWaiter|ChannelSelectionWaiter $waiter): bool
    {
        return !$waiter->cancellation->isCancelled()
            && (!$waiter instanceof ChannelSelectionWaiter || !$waiter->deferred->future()->isComplete());
    }

    /**
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     */
    private function assertWaiterCapacity(): void
    {
        if (count($this->senders) + count($this->receivers) >= $this->maxWaiters) {
            throw new CoroutineOverflowException('Coroutine channel waiter limit exceeded.');
        }
    }

    /**
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    private function drainBufferedReceivers(): void
    {
        while (!$this->buffer->isEmpty()) {
            $receiver = $this->takeReceiver();
            if ($receiver === null) {
                return;
            }

            self::deliver($receiver, $this->buffer->dequeue());
        }
    }

    /**
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    private function promoteSender(): void
    {
        if ($this->closed || $this->capacity === 0) {
            return;
        }

        $sender = $this->takeSender();
        if ($sender === null) {
            return;
        }

        $this->buffer->enqueue($sender->value);
        self::deliver($sender, null);
    }

    /**
     * Try a receive without suspending, preserving null/false values.
     * @throws \Infocyph\Runwire\Coroutine\Exception\ChannelClosedException
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    private function receiveAvailable(mixed &$value): bool
    {
        if (!$this->buffer->isEmpty()) {
            $value = $this->buffer->dequeue();
            $this->promoteSender();

            return true;
        }
        $sender = $this->takeSender();
        if ($sender !== null) {
            $value = $sender->value;
            self::deliver($sender, null);

            return true;
        }
        if ($this->closed) {
            throw new ChannelClosedException('Cannot receive from a closed and drained coroutine channel.');
        }

        return false;
    }

    /**
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    private function rejectReceivers(): void
    {
        $waiters = $this->receivers;
        $this->receivers = [];

        foreach ($waiters as $waiter) {
            if (self::eligible($waiter)) {
                $waiter->deferred->reject(
                    new ChannelClosedException('Coroutine channel closed before a value was received.'),
                );
            }
        }
    }

    /**
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    private function rejectSenders(): void
    {
        $waiters = $this->senders;
        $this->senders = [];

        foreach ($waiters as $waiter) {
            if (self::eligible($waiter)) {
                $waiter->deferred->reject(new ChannelClosedException('Coroutine channel closed before send completed.'));
            }
        }
    }

    /**
     * Try a send without suspending.
     * @throws \Infocyph\Runwire\Coroutine\Exception\ChannelClosedException
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    private function sendAvailable(mixed $value): bool
    {
        if ($this->closed) {
            throw new ChannelClosedException('Cannot send to a closed coroutine channel.');
        }
        $receiver = $this->takeReceiver();
        if ($receiver !== null) {
            self::deliver($receiver, $value);

            return true;
        }
        if ($this->capacity > $this->buffer->count()) {
            $this->buffer->enqueue($value);

            return true;
        }

        return false;
    }

    private function takeReceiver(): PrimitiveWaiter|ChannelSelectionWaiter|null
    {
        while ($this->receivers !== []) {
            $id = array_key_first($this->receivers);
            $waiter = $this->receivers[$id];
            unset($this->receivers[$id]);
            if (self::eligible($waiter)) {
                return $waiter;
            }
        }

        return null;
    }

    private function takeSender(): ChannelSendWaiter|ChannelSelectionWaiter|null
    {
        while ($this->senders !== []) {
            $id = array_key_first($this->senders);
            $waiter = $this->senders[$id];
            unset($this->senders[$id]);
            if (self::eligible($waiter)) {
                return $waiter;
            }
        }

        return null;
    }
}
