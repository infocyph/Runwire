<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Deferred;
use Infocyph\Runwire\Http\RequestBodyInterface;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use RuntimeException;
use WeakReference;

/** @internal Adapts one incremental body consumer to a scoped, nonpolling read loop. */
final class BodyReader
{
    private bool $closed = false;

    private bool $observing = false;

    private ?Deferred $waiting = null;

    /** Bind one coroutine scope and its borrowed body. */
    public function __construct(
        private readonly CoroutineScope $scope,
        private readonly RequestBodyInterface $body,
    ) {}

    /**
     * Wake and retire a waiter whose transfer owner has become terminal.
     * @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException
     */
    public function close(): void
    {
        $this->closed = true;
        $this->wake();
    }

    /**
     * Attach a weak terminal wakeup to a writer borrowing this reader.
     * @throws \Throwable
     */
    public function closeWhen(ResponseWriterInterface $writer): void
    {
        $reader = WeakReference::create($this);
        $writer->onTerminal(static function () use ($reader): void {
            $reader->get()?->close();
        });
    }

    /**
     * Return a nonempty slice, or null after successful EOF.
     * @throws \Throwable
     */
    public function read(int $maxBytes): ?string
    {
        while (true) {
            $this->assertActive();
            $part = $this->body->read($maxBytes);
            $this->assertActive();
            if (strlen($part) > $maxBytes) {
                throw new RuntimeException('HTTP body exceeded the requested read size.');
            }
            if ($part !== '') {
                return $part;
            }
            if ($this->body->eof()) {
                return null;
            }

            $this->wait();
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \RuntimeException
     */
    private function assertActive(): void
    {
        $this->scope->cancellation()->throwIfCancelled();
        if ($this->closed || ($this->body instanceof StreamingRequestBody && $this->body->cancelled())) {
            throw new RuntimeException('HTTP body transfer closed while waiting for input.');
        }
    }

    /** @throws \Throwable */
    private function wait(): void
    {
        $deferred = $this->scope->deferred();
        $this->waiting = $deferred;

        try {
            if (!$this->observing) {
                $reader = WeakReference::create($this);
                $ready = static function () use ($reader): void {
                    $reader->get()?->wake();
                };
                if ($this->body instanceof StreamingRequestBody) {
                    $this->body->observeCancel(static function () use ($reader): void {
                        $reader->get()?->close();
                    });
                }
                $this->body->onData($ready);
                $this->body->onEnd($ready);
                $this->observing = true;
            }

            $deferred->future()->await();
        } finally {
            $this->waiting = null;
        }
    }

    /** @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException */
    private function wake(): void
    {
        if ($this->waiting !== null && !$this->waiting->future()->isComplete()) {
            $this->waiting->resolve(null);
        }
    }
}
