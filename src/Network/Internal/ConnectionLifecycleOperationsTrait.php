<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Loop\Internal\SelectPoll;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\RequestDeadline;
use LogicException;
use Throwable;

/** @internal State transition and resource cleanup mechanics for established streams. */
trait ConnectionLifecycleOperationsTrait
{
    /**
     * Retry native timer retirement from a failed connection admission on this loop.
     * @throws \Throwable
     */
    public static function recoverFailedAdmissions(LoopInterface $loop): void
    {
        ConnectionTimeouts::recoverFailedAdmissions($loop);
    }

    /**
     * Bind this established stream to one owner token and its earliest deadline.
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function bindOwner(CancellationToken $token, ?RequestDeadline $deadline = null): void
    {
        if ($this->state === ConnectionState::CLOSED || $this->scopeOwnership !== null) {
            throw new LogicException('Only one live owner may bind an established connection.');
        }

        $this->scopeOwnership = ConnectionScopeOwnership::attach($this, $this->loop, $token, $deadline);
        if ($this->state() === ConnectionState::CLOSED) {
            $this->scopeOwnership->dispose();
            $this->scopeOwnership = null;
        }
    }

    /** Identify an established stream already bound to the same owner token. */
    public function boundTo(CancellationToken $token): bool
    {
        return $this->scopeOwnership?->matches($token) ?? false;
    }

    /**
     * Enable or reset optional per-connection adaptation without changing hard limits.
     * @throws \LogicException
     */
    public function configureAdaptiveIo(bool $enabled): void
    {
        if ($this->state === ConnectionState::CLOSED) {
            throw new LogicException('Closed connections cannot configure adaptive I/O.');
        }

        $this->readWindow = AdaptiveIoWindow::create($enabled, $this->limits->readChunkBytes);
        $this->writeWindow = AdaptiveIoWindow::create($enabled, $this->limits->maxWriteBytesPerTick);
    }

    /**
     * Explicitly enable or disable native TCP keepalive on a live TCP connection.
     * Probe timing remains OS-owned; request and connection deadlines are unchanged.
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function configureTcpKeepalive(bool $enabled): void
    {
        if (!$this->tcpTransport || $this->state !== ConnectionState::OPEN || $this->peerReadClosed) {
            throw new LogicException('TCP keepalive requires a live open TCP connection.');
        }

        TcpSocketTuner::applyExplicitKeepalive($this->stream, $enabled);
    }

    /**
     * @internal Non-consuming, zero-time native readiness check for idle pool reuse.
     * Treat unread kernel data, EOF and unsupported descriptor probes as unsafe.
     */
    public function hasIdleReadiness(): bool
    {
        if (!is_resource($this->stream)) {
            return true;
        }
        $read = [$this->stream];
        $write = [];
        $warning = null;

        try {
            return SelectPoll::wait($read, $write, 0, 0, $warning) !== 0;
        } catch (\RuntimeException) {
            return true;
        }
    }

    /**
     * @internal Preserve the incoming EOF until a duplex relay drains the opposite direction.
     * This is permitted only for cleartext streams with no prior protocol owner.
     * @throws \LogicException
     */
    public function preservePeerEof(): void
    {
        if ($this->state !== ConnectionState::OPEN || $this->peerReadClosed || $this->encrypted) {
            throw new LogicException('Only live cleartext streams can retain peer EOF for duplex forwarding.');
        }

        $this->preservePeerEof = true;
    }

    /**
     * Bind a socket reservation separately from the replaceable connection's close observers.
     * @internal Used by the outbound dialer and verified TLS handoff.
     * @param Closure(): void $release
     * @throws \LogicException
     */
    public function retainDescriptorReservation(Closure $release): void
    {
        if ($this->state === ConnectionState::CLOSED || $this->descriptorRelease !== null) {
            throw new LogicException('Descriptor reservation requires an unreserved live connection.');
        }
        $this->descriptorRelease = $release;
    }

    /**
     * Half-close the local write direction while keeping inbound reads active.
     *
     * Pending writes must be drained explicitly before half-closing.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function shutdownWrite(): void
    {
        if ($this->state !== ConnectionState::OPEN) {
            throw new \LogicException('Only open connections can half-close the local write direction.');
        }
        if ($this->encrypted) {
            throw new LogicException('Raw TCP half-close cannot represent an authenticated TLS close_notify.');
        }
        if (!$this->sendBuffer->isEmpty()) {
            throw new \LogicException('Pending writes must drain before half-closing the local write direction.');
        }
        if (!is_resource($this->stream) || !stream_socket_shutdown($this->stream, STREAM_SHUT_WR)) {
            $this->finalize(CloseReason::WRITE_ERROR);

            return;
        }

        $this->state = ConnectionState::HALF_CLOSED;
    }

    /**
     * Queue a local half-close after all accepted bytes have reached the socket.
     * Future application writes are rejected while the pending FIN drains.
     * @param null|callable():void $onHalfClosed
     * @throws \LogicException
     * @throws \Throwable
     */
    public function shutdownWriteAfterDrain(?callable $onHalfClosed = null): void
    {
        if ($this->state !== ConnectionState::OPEN || $this->encrypted || $this->writeShutdownPending) {
            throw new LogicException('Only one pending cleartext stream half-close is allowed.');
        }

        $this->writeShutdownPending = true;
        $this->writeShutdownCallback = $onHalfClosed === null ? null : Closure::fromCallable($onHalfClosed);
        $this->finishPendingWriteShutdown();
    }

    /**
     * Explicitly rebind a live connection to a different cancellation owner.
     * Existing ownership is preserved if registration of a new owner fails before closing the stream.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function transferOwner(CancellationToken $token, ?RequestDeadline $deadline = null): void
    {
        if ($this->state === ConnectionState::CLOSED || $this->scopeOwnership === null) {
            throw new LogicException('Only a live, previously owned connection can be transferred.');
        }

        $token->throwIfCancelled();
        $previous = $this->scopeOwnership;
        $next = ConnectionScopeOwnership::attach($this, $this->loop, $token, $deadline);
        if ($this->state() === ConnectionState::CLOSED) {
            $next->dispose();

            return;
        }

        $this->scopeOwnership = $next;
        $previous->dispose();
    }

    /**
     * Write bytes immediately when possible or queue them within configured bounds.
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function write(string $data): WriteResult
    {
        if ($this->state !== ConnectionState::OPEN || $this->writeShutdownPending) {
            return new WriteResult(WriteState::CLOSED, $this->sendBuffer->bytes());
        }
        if ($data === '') {
            return $this->writeResult();
        }

        $length = strlen($data);
        if ($length > $this->limits->maxSendBufferBytes - $this->sendBuffer->bytes()) {
            ++$this->rejectedWrites;

            return new WriteResult(WriteState::REJECTED_LIMIT, $this->sendBuffer->bytes());
        }

        if ($this->sendBuffer->isEmpty()) {
            $result = $this->writeImmediately($data, $length);
            if ($result !== null) {
                return $result;
            }
        }

        if (strlen($data) > $this->sendBuffer->budgetAvailable()) {
            $this->finalize(CloseReason::WRITE_ERROR);

            return new WriteResult(WriteState::CLOSED, $this->sendBuffer->bytes());
        }

        $this->sendBuffer->append($data);
        $this->syncWriteWatcher();
        $this->updateWritePressure();

        return $this->writeResult();
    }

    /**
     * Preserve caller stream ownership and independently retire timers on admission failure.
     * @throws \Throwable
     */
    private function admitReadWatcher(): void
    {
        try {
            $this->syncReadWatcher();
        } catch (Throwable $error) {
            $this->state = ConnectionState::CLOSED;
            $this->stream = null;
            $this->timeouts?->retireFailedAdmission();

            throw $error;
        }
    }

    /**
     * @throws \Throwable
     */
    private function beginDrain(CloseReason $reason): void
    {
        if ($this->state !== ConnectionState::OPEN && $this->state !== ConnectionState::HALF_CLOSED) {
            return;
        }

        $this->state = ConnectionState::DRAINING;
        $this->drainReason = $reason;
        $this->manualReadPause = true;
        $this->syncReadWatcher();
        if ($this->sendBuffer->isEmpty()) {
            $this->finalize($reason);
        }
    }

    /**
     * @throws \Throwable
     */
    private function finalize(CloseReason $reason): void
    {
        if ($this->state === ConnectionState::CLOSED) {
            return;
        }

        $this->state = ConnectionState::CLOSED;
        $this->closeReason = $reason;
        $failure = $this->retireLoopResources();

        $stream = $this->stream;
        $this->stream = null;

        try {
            if (is_resource($stream)) {
                fclose($stream);
            }
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        $this->receiveBuffer->clear();
        $this->sendBuffer->clear();
        $this->writeShutdownCallback = null;
        $this->writeShutdownPending = false;

        // Closing the native stream makes a rejected watcher inert. Retry
        // retirement without withholding close notification or descriptor release.
        if ($failure !== null) {
            $this->retireLoopResources();
        }
        $release = $this->descriptorRelease;
        $this->descriptorRelease = null;
        if ($release !== null) {
            $failure = ConnectionCallbackDispatcher::retire($failure, $release);
        }
        $callbacks = $this->closeCallbacks;
        $this->closeCallbacks = [];
        $failure = ConnectionCallbackDispatcher::retire(
            $failure,
            fn() => ConnectionCallbackDispatcher::dispatch(array_values($callbacks), $this, $reason),
        );
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function finishPendingWriteShutdown(): void
    {
        if (!$this->writeShutdownPending || !$this->sendBuffer->isEmpty()
            || $this->state !== ConnectionState::OPEN) {
            return;
        }

        $callback = $this->writeShutdownCallback;
        $this->writeShutdownCallback = null;
        $this->writeShutdownPending = false;
        $this->shutdownWrite();
        if ($this->state === ConnectionState::HALF_CLOSED) {
            $callback?->__invoke();
        }
    }

    /**
     * @throws \Throwable
     */
    private function markPeerEof(): void
    {
        if ($this->state === ConnectionState::CLOSED || $this->peerReadClosed) {
            return;
        }

        $this->peerReadClosed = true;
        $this->syncReadWatcher();
        $this->invoke($this->eofCallback);
        if ($this->state() === ConnectionState::CLOSED || $this->preservePeerEof) {
            return;
        }
        if ($this->state === ConnectionState::OPEN) {
            $this->beginDrain(CloseReason::PEER_CLOSED);
        } elseif ($this->state === ConnectionState::HALF_CLOSED) {
            $this->finalize(CloseReason::PEER_CLOSED);
        }
    }

    /**
     * Local pressure can be resumed by consumption; an empty queue cannot
     * release bytes owned by another connection. Reject overload rather than
     * permanently disarm a reader with no local progress path.
     * @throws \Throwable
     */
    private function pauseForPressure(): void
    {
        if (!$this->pressureReadPause) {
            ++$this->backpressureEvents;
        }
        if ($this->receiveBuffer->isEmpty()) {
            $this->finalize(CloseReason::READ_ERROR);

            return;
        }
        $this->pressureReadPause = true;
        $this->syncReadWatcher();
    }

    /**
     * Transfer an existing reservation across the raw socket's verified TLS upgrade.
     * @param resource $stream
     * @param callable(?self, ?Throwable): void $completion
     * @return callable(?self, ?Throwable): void
     * @throws \Throwable
     */
    private function retireForTlsUpgrade(mixed $stream, callable $completion): callable
    {
        $release = $this->descriptorRelease;
        $this->descriptorRelease = null;
        $this->stream = null;

        try {
            $this->finalize(CloseReason::LOCAL_GRACEFUL);
        } catch (Throwable $error) {
            fclose($stream);
            $release?->__invoke();

            throw $error;
        }
        if ($release === null) {
            return $completion;
        }

        return static function (?self $connection, ?Throwable $error) use ($release, $completion): void {
            if ($connection === null) {
                $release();
            } else {
                $connection->retainDescriptorReservation($release);
            }
            $completion($connection, $error);
        };
    }

    private function retireLoopResources(): ?Throwable
    {
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            function (): void {
                $this->scopeOwnership?->dispose();
                $this->scopeOwnership = null;
            },
            $this->retireReadWatcher(...),
            function (): void {
                $this->cancelWatcher($this->writeWatcher);
                $this->writeWatcher = null;
            },
            function (): void {
                $this->timeouts?->cancel();
            },
        );

        return $this->tlsReadContinuation === null
            ? $failure
            : ConnectionCallbackDispatcher::retire($failure, $this->retireTlsRead(...));
    }
}
