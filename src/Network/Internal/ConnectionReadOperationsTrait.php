<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Throwable;

/** @internal Owns the transport's bounded read delivery and watcher lifecycle. */
trait ConnectionReadOperationsTrait
{
    /**
     * Reader callbacks can synchronously close the transport.
     *
     * @throws \Throwable
     */
    private function handleReadable(): void
    {
        if (($this->state !== ConnectionState::OPEN && $this->state !== ConnectionState::HALF_CLOSED)
            || $this->isReadPaused() || $this->peerReadClosed) {
            return;
        }

        $stream = $this->stream;
        if (!is_resource($stream)) {
            $this->finalize(CloseReason::READ_ERROR);

            return;
        }

        $received = false;
        $sawEof = false;
        $readBudgetExhausted = $this->readAvailable($stream, $received, $sawEof);

        if ($received && !$this->isClosedState()) {
            $this->invoke($this->dataCallback);
        }
        if ($sawEof && !$this->isClosedState()) {
            if ($this->encrypted && $this->strictTlsPeerEof) {
                // The PHP stream API cannot authenticate close_notify on bare EOF.
                $this->finalize(CloseReason::TLS_UNVERIFIED_EOF);
            } else {
                $this->markPeerEof();
            }
        }
        if ($this->encrypted && $readBudgetExhausted) {
            $this->scheduleTlsRead();
        }
    }

    /**
     * @param resource $stream
     * @throws \Throwable
     */
    private function readAvailable(mixed $stream, bool &$received, bool &$sawEof): bool
    {
        $readThisTick = 0;

        while ($readThisTick < $this->limits->maxReadBytesPerTick) {
            $capacity = min(
                $this->limits->maxReceiveBufferBytes - $this->receiveBuffer->bytes(),
                $this->receiveBuffer->budgetAvailable(),
            );
            if ($capacity <= 0) {
                $this->pauseForPressure();

                break;
            }

            $length = max(1, min(
                $this->readWindow?->bytes() ?? $this->limits->readChunkBytes,
                $this->limits->maxReadBytesPerTick - $readThisTick,
                $capacity,
            ));
            $chunk = $this->encrypted ? TlsStreamReader::read($stream, $length) : fread($stream, $length);
            if ($chunk === false) {
                $this->finalize(CloseReason::READ_ERROR);

                return false;
            }
            $this->readWindow?->observe($length, strlen($chunk));
            if ($chunk === '') {
                $sawEof = feof($stream);

                break;
            }

            $bytes = strlen($chunk);
            $this->receiveBuffer->append($chunk);
            $this->bytesRead += $bytes;
            $readThisTick += $bytes;
            $received = true;
            $this->timeouts?->touch();

            if ($this->receiveBuffer->bytes() >= $this->limits->receiveHighWatermarkBytes) {
                $this->pauseForPressure();

                break;
            }
        }

        return $readThisTick >= $this->limits->maxReadBytesPerTick;
    }

    /** Retire the native watcher only after cancellation completes. */
    private function retireReadWatcher(): void
    {
        $this->cancelWatcher($this->readWatcher);
        $this->readWatcher = null;
    }

    /** Retain rejected retirement for explicit cleanup retry. */
    private function retireTlsRead(): void
    {
        $this->cancelWatcher($this->tlsReadContinuation);
        $this->tlsReadContinuation = null;
    }

    /**
     * OpenSSL may already hold application records outside socket readiness
     * after handshake or a bounded read turn. Probe once, never poll empty reads.
     * @throws \Throwable
     */
    private function scheduleTlsRead(): void
    {
        if ($this->tlsReadContinuation !== null
            || $this->isReadPaused() || $this->peerReadClosed
            || ($this->state !== ConnectionState::OPEN && $this->state !== ConnectionState::HALF_CLOSED)) {
            return;
        }
        $this->tlsReadContinuation = $this->loop->defer(function (int $id): void {
            if ($this->tlsReadContinuation !== $id) {
                return;
            }
            $this->tlsReadContinuation = null;
            $this->handleReadable();
        });
    }

    /** @throws \Throwable */
    private function syncReadWatcher(): void
    {
        $stream = $this->stream;
        $shouldWatch = ($this->state === ConnectionState::OPEN || $this->state === ConnectionState::HALF_CLOSED)
            && !$this->manualReadPause
            && !$this->pressureReadPause
            && !$this->peerReadClosed
            && is_resource($stream);

        if ($shouldWatch) {
            if ($this->readWatcher !== null) {
                return;
            }
            if ($this->encrypted) {
                $this->scheduleTlsRead();
            }

            try {
                $this->readWatcher = $this->loop->onReadable(
                    $stream,
                    function (): void {
                        $this->handleReadable();
                    },
                );
            } catch (Throwable $failure) {
                ConnectionCallbackDispatcher::retire($failure, $this->retireTlsRead(...));

                throw $failure;
            }

            return;
        }
        if ($this->tlsReadContinuation === null) {
            $this->retireReadWatcher();

            return;
        }
        $failure = ConnectionCallbackDispatcher::retire(null, $this->retireTlsRead(...), $this->retireReadWatcher(...));
        if ($failure !== null) {
            throw $failure;
        }
    }
}
