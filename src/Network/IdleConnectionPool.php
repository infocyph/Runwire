<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\PoolTransportIdentity;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Experimental bounded store of already verified and completely quiescent
 * idle connections. It does not open sockets, handle waiters, or decide when
 * an HTTP response is complete; an active pool remains a separate 3.0 task.
 */
final class IdleConnectionPool
{
    private readonly int $ownerPid;

    private bool $closed = false;

    /** @var array<int, array{key:string, connection:Connection, observer:?int, timer:?int, expires:float}> */
    private array $entries = [];

    private int $nextId = 1;

    /** @var array<int, Connection> */
    private array $retiringConnections = [];

    /** @var array<int, int> */
    private array $retiringTimers = [];

    /**
     * Set finite idle retention and hard connection admission limit.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly int $maxIdle = 16,
        private readonly float $idleTtlSeconds = 30.0,
    ) {
        if ($maxIdle < 1 || $maxIdle > 65_536
            || !is_finite($idleTtlSeconds) || $idleTtlSeconds <= 0) {
            throw new InvalidArgumentException('Idle connection retention limits must be positive and finite.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Unable to establish idle connection pool process ownership.');
        }
        $this->ownerPid = $pid;
    }

    /**
     * Close the store and all borrowed-but-not-yet-issued idle sockets.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertProcessOwner();
        $this->closed = true;
        $failure = null;
        foreach (array_keys($this->entries) as $id) {
            $failure = ConnectionCallbackDispatcher::retire($failure, function () use ($id): void {
                $this->discard($id);
            });
        }
        $failure = ConnectionCallbackDispatcher::retire($failure, $this->recoverRetirement(...));
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Number of connections retained in the pool.
     * @throws \LogicException
     */
    public function count(): int
    {
        $this->assertProcessOwner();

        return count($this->entries);
    }

    /**
     * Retry rejected native ownership without closing live idle entries.
     * @throws \Throwable
     */
    public function recoverRetirement(): void
    {
        $this->assertProcessOwner();
        $failure = null;
        foreach ($this->retiringTimers as $id => $timer) {
            $error = $this->retireTimer($id, $timer);
            $failure ??= $error;
        }
        foreach ($this->retiringConnections as $id => $connection) {
            $error = $this->retireConnection($id, $connection);
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Report unresolved native retirement, excluding live idle entries.
     * @throws \LogicException
     */
    public function retirementPending(): bool
    {
        $this->assertProcessOwner();

        return $this->retiringTimers !== [] || $this->retiringConnections !== [];
    }

    /**
     * Retain an already verified stream only when its previous protocol owner
     * has released every callback/byte. Failure closes the offered socket.
     * @throws \Throwable
     * @phpstan-impure
     */
    public function store(PoolIsolationKey $key, Connection $connection): bool
    {
        $this->assertProcessOwner();
        if ($this->closed || !$connection->isPoolIdleSafe() || !$key->acceptsTransport($connection)) {
            $connection->abort();

            return false;
        }
        if ($this->nextId === PHP_INT_MAX) {
            $connection->abort();

            return false;
        }

        try {
            if (!$this->makeRoom()) {
                $connection->abort();

                return false;
            }
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, $connection->abort(...));

            throw $error;
        }

        PoolTransportIdentity::bind($connection, $key->id());
        $id = $this->nextId++;
        $this->entries[$id] = [
            'key' => $key->id(),
            'connection' => $connection,
            'observer' => null,
            'timer' => null,
            'expires' => $this->loop->now() + $this->idleTtlSeconds,
        ];

        try {
            $connection->handoffCallbacks(
                $this,
                function () use ($id): void {
                    $this->discard($id);
                },
                function () use ($id): void {
                    $this->discard($id);
                },
                function () use ($id): void {
                    $this->discard($id);
                },
            );
            if (!array_key_exists($id, $this->entries)) {
                return false;
            }

            $observer = $connection->registerCloseObserver(function () use ($id): void {
                $this->discard($id);
            });
            $entry = $this->entries[$id] ?? null;
            if ($entry === null) {
                return false;
            }

            $entry['observer'] = $observer;
            $this->entries[$id] = $entry;
            $timer = $this->loop->delay($this->idleTtlSeconds, function () use ($id): void {
                $this->discard($id);
            });
            $entry = $this->entries[$id] ?? null;
            if ($entry === null) {
                $this->loop->cancel($timer);

                return false;
            }

            $entry['timer'] = $timer;
            $this->entries[$id] = $entry;
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire(
                $error,
                function () use ($id): void {
                    $this->discard($id);
                },
                $connection->abort(...),
            );

            throw $error;
        }

        return true;
    }

    /**
     * Borrow one healthy, identity-matched connection; never hand back stale
     * or unverified buffer state even when the peer wrote during idle time.
     * @throws \LogicException
     * @phpstan-impure
     * @throws \Throwable
     */
    public function take(PoolIsolationKey $key): ?Connection
    {
        $this->assertProcessOwner();
        if ($this->closed) {
            return null;
        }

        $identity = $key->id();
        $now = $this->loop->now();
        foreach ($this->entries as $id => $entry) {
            if ($entry['expires'] <= $now) {
                $this->discard($id);

                continue;
            }
            if ($entry['key'] !== $identity) {
                continue;
            }
            $connection = $this->borrow($id);
            if ($connection !== null) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * @throws \LogicException
     */
    private function assertProcessOwner(): void
    {
        if (getmypid() !== $this->ownerPid) {
            throw new LogicException('Idle pools cannot be used by a forked child; create a pool after forking.');
        }
    }

    /** @throws \Throwable */
    private function borrow(int $id): ?Connection
    {
        $connection = $this->release($id);
        if ($connection === null) {
            return null;
        }
        if ($connection->isPoolIdleSafe() && !$connection->hasIdleReadiness()) {
            return $connection;
        }
        $failure = $this->retireConnection($id, $connection);
        if ($failure !== null) {
            throw $failure;
        }

        return null;
    }

    /** @throws \Throwable */
    private function discard(int $id): void
    {
        $connection = $this->release($id);
        if ($connection === null) {
            return;
        }
        $failure = $this->retireConnection($id, $connection);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Retired entries consume the same finite ownership quota as live idle entries.
     * @throws \Throwable
     */
    private function makeRoom(): bool
    {
        while (count($this->entries) + count($this->retiringTimers + $this->retiringConnections) >= $this->maxIdle) {
            $oldest = array_key_first($this->entries);
            if ($oldest === null) {
                return false;
            }
            $this->discard($oldest);
        }

        return true;
    }

    /** @throws \Throwable */
    private function release(int $id): ?Connection
    {
        $entry = $this->entries[$id] ?? null;
        if ($entry === null) {
            return null;
        }
        unset($this->entries[$id]);
        $connection = $entry['connection'];
        $failure = $entry['timer'] === null ? null : $this->retireTimer($id, $entry['timer']);
        if ($entry['observer'] !== null) {
            $connection->unregisterCloseObserver($entry['observer']);
        }
        if ($connection->callbacksOwnedBy($this)) {
            $connection->releaseCallbacks($this);
        }
        if ($failure !== null) {
            $this->retireConnection($id, $connection);

            throw $failure;
        }

        return $connection;
    }

    /** Retain failed socket retirement for a later explicit close. */
    private function retireConnection(int $id, Connection $connection): ?Throwable
    {
        try {
            $connection->abort();
            unset($this->retiringConnections[$id]);
        } catch (Throwable $error) {
            $this->retiringConnections[$id] = $connection;

            return $error;
        }

        return null;
    }

    /** Preserve rejected native timers independently of socket retirement. */
    private function retireTimer(int $id, int $timer): ?Throwable
    {
        try {
            $this->loop->cancel($timer);
            unset($this->retiringTimers[$id]);
        } catch (Throwable $error) {
            $this->retiringTimers[$id] = $timer;

            return $error;
        }

        return null;
    }
}
