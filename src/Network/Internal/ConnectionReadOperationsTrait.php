<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\ConnectionState;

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
        $this->readAvailable($stream, $received, $sawEof);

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
    }

    /**
     * @param resource $stream
     * @throws \Throwable
     */
    private function readAvailable(mixed $stream, bool &$received, bool &$sawEof): void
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

                return;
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
    }

    private function syncReadWatcher(): void
    {
        $stream = $this->stream;
        $shouldWatch = ($this->state === ConnectionState::OPEN || $this->state === ConnectionState::HALF_CLOSED)
            && !$this->manualReadPause
            && !$this->pressureReadPause
            && !$this->peerReadClosed
            && is_resource($stream);

        if ($shouldWatch) {
            $this->readWatcher ??= $this->loop->onReadable(
                $stream,
                function (): void {
                    $this->handleReadable();
                },
            );

            return;
        }
        $this->cancelWatcher($this->readWatcher);
        $this->readWatcher = null;
    }
}
