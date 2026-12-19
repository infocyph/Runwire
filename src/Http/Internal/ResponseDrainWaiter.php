<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Deferred;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use RuntimeException;
use WeakReference;

/** @internal Owns one drain wait and an exactly-once terminal notification per transfer. */
final class ResponseDrainWaiter
{
    private bool $terminal = false;

    private ?Deferred $waiting = null;

    /** Observe terminal ownership once for the lifetime of the transfer. */
    public function __construct(private readonly ResponseWriterInterface $writer)
    {
        $waiter = WeakReference::create($this);
        $this->writer->onTerminal(static function () use ($waiter): void {
            $waiter->get()?->wakeTerminal();
        });
    }

    /** @throws \Throwable */
    public function await(CoroutineScope $scope): void
    {
        $this->assertActive($scope);
        $deferred = $scope->deferred();
        $this->waiting = $deferred;

        try {
            $this->writer->onDrain(static function () use ($deferred): void {
                self::wake($deferred);
            });
            $deferred->future()->await();
            $this->assertActive($scope);
        } finally {
            $this->waiting = null;
        }
    }

    /** @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException */
    private static function wake(Deferred $deferred): void
    {
        if (!$deferred->future()->isComplete()) {
            $deferred->resolve(null);
        }
    }

    /** @throws \Throwable */
    private function assertActive(CoroutineScope $scope): void
    {
        $scope->cancellation()->throwIfCancelled();
        if ($this->terminal || $this->writer->isEnded()) {
            throw new RuntimeException('Response transfer became terminal while waiting for backpressure relief.');
        }
    }

    /** @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException */
    private function wakeTerminal(): void
    {
        $this->terminal = true;
        if ($this->waiting !== null) {
            self::wake($this->waiting);
        }
    }
}
