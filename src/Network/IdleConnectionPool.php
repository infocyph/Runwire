<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Enum\ConnectionState;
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
     * @throws \LogicException
     */
    public function close(): void
    {
        $this->assertProcessOwner();
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        foreach (array_keys($this->entries) as $id) {
            $this->discard($id);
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

        while (count($this->entries) >= $this->maxIdle) {
            $oldest = array_key_first($this->entries);
            if ($oldest === null) {
                break;
            }
            $this->discard($oldest);
        }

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
            $this->discard($id);
            $connection->abort();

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
            $connection = $this->release($id);
            if ($connection === null) {
                continue;
            }
            if ($connection->isPoolIdleSafe()) {
                return $connection;
            }
            $connection->abort();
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

    /**
     * @throws \LogicException
     */
    private function discard(int $id): void
    {
        $this->release($id)?->abort();
    }

    /**
     * @throws \LogicException
     */
    private function release(int $id): ?Connection
    {
        $entry = $this->entries[$id] ?? null;
        if ($entry === null) {
            return null;
        }
        unset($this->entries[$id]);
        if ($entry['timer'] !== null) {
            $this->loop->cancel($entry['timer']);
        }
        $connection = $entry['connection'];
        if ($entry['observer'] !== null) {
            $connection->unregisterCloseObserver($entry['observer']);
        }
        $connection->releaseCallbacks($this);

        return $connection->state() === ConnectionState::OPEN ? $connection : null;
    }
}
