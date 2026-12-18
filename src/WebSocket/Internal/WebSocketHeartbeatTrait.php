<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Throwable;

/** @internal Owns the shared session's monotonic liveness timer and activity state. */
trait WebSocketHeartbeatTrait
{
    private ?int $heartbeatTimer = null;

    private float $lastActivityAt;

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function heartbeat(): void
    {
        if ($this->closed || $this->closing) {
            return;
        }

        $idle = $this->loop->now() - $this->lastActivityAt;
        $remaining = $this->options->idleTimeoutSeconds - $idle;
        if ($remaining <= 0.0) {
            $this->close(1001, 'idle timeout');

            return;
        }

        $untilPing = $this->options->heartbeatIntervalSeconds - $idle;
        if ($untilPing <= 0.0 && !$this->ping()->accepted()) {
            $this->connection->abort(CloseReason::WRITE_ERROR);

            return;
        }
        $this->scheduleHeartbeat(min($remaining, $untilPing > 0.0 ? $untilPing : $this->options->heartbeatIntervalSeconds));
    }

    /** @throws \Throwable */
    private function retireHeartbeat(): void
    {
        $this->cancelTimer($this->heartbeatTimer);
        $this->heartbeatTimer = null;
    }

    /**
     * Arm one monotonic liveness check; no timer churn on inbound frames.
     * @throws \Throwable
     */
    private function scheduleHeartbeat(float $seconds): void
    {
        if ($this->isClosing()) {
            return;
        }
        $this->heartbeatTimer = $this->loop->delay(max(0.000_001, $seconds), function (int $handle): void {
            if ($this->heartbeatTimer !== $handle) {
                return;
            }
            $this->heartbeatTimer = null;

            try {
                $this->heartbeat();
            } catch (Throwable $error) {
                ConnectionCallbackDispatcher::retire($error, fn() => $this->connection->abort(CloseReason::LOCAL_ABORT));

                throw $error;
            }
        });
    }
}
