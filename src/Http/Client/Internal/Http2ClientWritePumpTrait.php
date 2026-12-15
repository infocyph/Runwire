<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use RuntimeException;

/** @internal Shared bounded H2 transport writes and producer admission. */
trait Http2ClientWritePumpTrait
{
    private ?int $pumpHandle = null;

    private bool $pumping = false;

    /**
     * Recheck settlement after invoking the caller-owned producer.
     * @throws \Throwable
     */
    private function produceUpload(): bool
    {
        $wire = $this->session->nextUpload();
        if ($this->isSettled()) {
            return false;
        }
        $this->queue($wire);

        return true;
    }

    /**
     * Drain a bounded turn of control/upload bytes without busy retry.
     * @throws \Throwable
     */
    private function pumpTransport(): void
    {
        if ($this->settled || $this->pumping || $this->pumpHandle !== null
            || ($this->outgoing === '' && !$this->session->hasUploads())) {
            return;
        }
        $this->pumping = true;

        try {
            for ($count = 0; $count < 8; ++$count) {
                if (!$this->writeNext()) {
                    return;
                }
            }
            if (!$this->isSettled() && !$this->connection->isWritePressured()
                && ($this->outgoing !== '' || $this->session->hasUploads())) {
                $this->pumpHandle = $this->loop->defer(function (int $handle): void {
                    if ($this->pumpHandle === $handle) {
                        $this->pumpHandle = null;
                        $this->pump();
                    }
                });
            }
        } finally {
            $this->pumping = false;
        }
    }

    /**
     * Move one bounded control or DATA segment when native write capacity exists.
     * @throws \Throwable
     */
    private function writeNext(): bool
    {
        if ($this->isSettled() || $this->connection->isWritePressured()) {
            return false;
        }
        $available = $this->connection->availableWriteBytes();
        if ($available <= 0) {
            return false;
        }
        if ($this->outgoing === '' && !$this->produceUpload()) {
            return false;
        }
        if ($this->outgoing === '') {
            return false;
        }
        $part = substr($this->outgoing, 0, min(8_192, $available));
        if (!$this->connection->write($part)->accepted()) {
            throw new RuntimeException('HTTP/2 outbound socket exceeded its write budget.');
        }
        $this->outgoing = substr($this->outgoing, strlen($part));

        return true;
    }
}
