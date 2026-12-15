<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;

/** @internal Shared ownership of nonblocking TLS readiness and deadline handles. */
final class TlsHandshakeReadiness
{
    private bool $closed = false;

    private ?int $readWatcher = null;

    private ?int $timeoutTimer = null;

    private ?int $writeWatcher = null;

    /** Create a shared watch owner for a single event-loop lifetime. */
    public function __construct(private readonly LoopInterface $loop) {}

    /**
     * Revoke callback authority before retiring each registered handle.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->closed = true;
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            function (): void {
                $this->cancel($this->readWatcher);
            },
            function (): void {
                $this->cancel($this->writeWatcher);
            },
            function (): void {
                $this->cancel($this->timeoutTimer);
            },
        );
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param resource $stream
     * @param callable():void $onReady
     * @param callable():void $onTimeout
     * @throws \Throwable
     */
    public function start(
        mixed $stream,
        float $seconds,
        callable $onReady,
        callable $onTimeout,
        bool $watchWrite,
    ): void {
        if ($this->closed || $this->timeoutTimer !== null) {
            throw new \LogicException('TLS readiness ownership cannot be reused.');
        }

        try {
            $ready = function (mixed $stream, int $watcher) use ($onReady): void {
                unset($stream, $watcher);
                if (!$this->closed) {
                    $onReady();
                }
            };
            $this->timeoutTimer = $this->loop->delay($seconds, function (int $timer) use ($onTimeout): void {
                unset($timer);
                $this->timeoutTimer = null;
                if (!$this->closed) {
                    $onTimeout();
                }
            });
            $this->readWatcher = $this->loop->onReadable($stream, $ready);
            if ($watchWrite) {
                $this->writeWatcher = $this->loop->onWritable($stream, $ready);
            }
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, $this->close(...));

            throw $error;
        }
    }

    /** @param-out null $handle */
    private function cancel(?int &$handle): void
    {
        if ($handle !== null) {
            $this->loop->cancel($handle);
            $handle = null;
        }
    }
}
