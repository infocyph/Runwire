<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Fixtures;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use RuntimeException;

/** Fault injection for a native one-shot that rejects cancellation but still delivers. */
final class RejectDeferredRetirementLoop implements LoopInterface
{
    public ?int $deferredHandle = null;

    public bool $rejectRetirement = true;

    private readonly SelectLoop $loop;

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function __construct()
    {
        $this->loop = new SelectLoop();
    }

    /** @throws \RuntimeException */
    #[\Override]
    public function cancel(int $id): bool
    {
        if ($id === $this->deferredHandle && $this->rejectRetirement) {
            throw new RuntimeException('Injected deferred retirement rejection.');
        }

        return $this->loop->cancel($id);
    }

    /** @throws \OverflowException */
    #[\Override]
    public function defer(callable $callback): int
    {
        return $this->deferredHandle = $this->loop->defer($callback);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function delay(float $seconds, callable $callback): int
    {
        return $this->loop->delay($seconds, $callback);
    }

    #[\Override]
    public function now(): float
    {
        return $this->loop->now();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function onReadable(mixed $stream, callable $callback): int
    {
        return $this->loop->onReadable($stream, $callback);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function onWritable(mixed $stream, callable $callback): int
    {
        return $this->loop->onWritable($stream, $callback);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function repeat(float $interval, callable $callback): int
    {
        return $this->loop->repeat($interval, $callback);
    }

    /**
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function run(): void
    {
        $this->loop->run();
    }

    #[\Override]
    public function stop(): void
    {
        $this->loop->stop();
    }
}
