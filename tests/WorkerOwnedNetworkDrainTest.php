<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\BoundedConnectionPool;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\DialEndpoint;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\PoolIsolationKey;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use LogicException;
use RuntimeException;
use Throwable;

it('retires owned pool waiters on stop without duplicate completion', function (): void {
    $loop = new SelectLoop();
    $context = new WorkerContext('owned-network', 0, 1, posix_getpid(), posix_getpid());
    $pool = new BoundedConnectionPool($loop, 1, 2);
    $key = new PoolIsolationKey(DialEndpoint::parse('tcp://127.0.0.1:9001'), 'worker');
    $closed = [];

    try {
        $context->ownPool($pool);
        $id = $pool->acquire($key, static function (): void {});
        $pool->acquire($key, static function (int $waiterId, mixed $connection, ?Throwable $error) use (&$closed): void {
            expect($connection)->toBeNull();
            $closed[] = [$waiterId, $error];
        });
        expect($pool->waitingCount())->toBe(1);

        $context->requestStop();
        $context->requestStop();
        $context->close();
        expect($closed)->toHaveCount(1)
            ->and($closed[0][1])->toBeInstanceOf(RuntimeException::class)
            ->and($pool->waitingCount())->toBe(0)
            ->and($pool->release($id))->toBeTrue()
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
        expect(static fn() => $context->ownPool($pool))->toThrow(LogicException::class);
    } finally {
        $context->close();
        $pool->close();
    }
});

it('settles every pool waiter despite persistent timer rejection and retries retained worker ownership', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $worker = new WorkerContext('pool-retirement', 0, 1, posix_getpid(), posix_getpid());
    $pool = new BoundedConnectionPool($loop, 1, 2);
    $key = new PoolIsolationKey(DialEndpoint::parse('tcp://127.0.0.1:9001'), 'worker');
    $results = [];

    try {
        $worker->ownPool($pool);
        $lease = $pool->acquire($key, static function (): void {});
        $receive = static function (int $id, mixed $connection, ?Throwable $error) use (&$results): void {
            expect($connection)->toBeNull()->and($error)->toBeInstanceOf(RuntimeException::class);
            $results[] = $id;
        };
        $first = $pool->acquire($key, $receive);
        $second = $pool->acquire($key, $receive);
        $reactor->rejectClearCount = 3;
        expect($worker->close(...))->toThrow(RuntimeException::class, 'Worker pool retirement remains unresolved')
            ->and($results)->toBe([$first, $second])
            ->and($pool->waitingCount())->toBe(0)
            ->and($pool->retirementPending())->toBeTrue()
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $worker->close();
        expect($pool->retirementPending())->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($results)->toBe([$first, $second])
            ->and($pool->release($lease))->toBeTrue();
    } finally {
        $reactor->rejectClearCount = 0;
        $worker->close();
        $pool->close();
    }
});

it('retains established worker connection retirement until native timer cancellation succeeds', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $worker = new WorkerContext('connection-retirement', 0, 1, posix_getpid(), posix_getpid());
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $connection = new Connection($loop, $stream, new ConnectionLimits(lifetimeTimeoutSeconds: 30.0));
    $notifications = 0;
    $connection->onClose(static function () use (&$notifications): void {
        ++$notifications;
    });

    try {
        $worker->ownConnection($connection);
        $reactor->rejectClearCount = 3;
        expect($worker->close(...))->toThrow(RuntimeException::class, 'Worker connection retirement remains unresolved')
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and(fread($peer, 1))->toBe('')
            ->and($notifications)->toBe(1)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(1);

        $worker->close();
        expect($loop->diagnostics()->timersActive)->toBe(0)
            ->and($notifications)->toBe(1);
    } finally {
        $reactor->rejectClearCount = 0;
        $worker->close();
        $connection->abort();
        fclose($peer);
    }
});

it('retires independent periodic, connection and pool owners together despite persistent backend rejection', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $worker = new WorkerContext('combined-retirement', 0, 1, posix_getpid(), posix_getpid());
    $pool = new BoundedConnectionPool($loop, 1, 1);
    $key = new PoolIsolationKey(DialEndpoint::parse('tcp://127.0.0.1:9001'), 'worker');
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $connection = new Connection($loop, $stream, new ConnectionLimits(lifetimeTimeoutSeconds: 30.0));
    $periodic = 0;
    $closed = 0;
    $settled = [];

    try {
        $worker->attachLoop($loop);
        $worker->every('shutdown-fault', 30.0, static function () use (&$periodic): void {
            ++$periodic;
        });
        $worker->ownConnection($connection);
        $connection->onClose(static function () use (&$closed): void {
            ++$closed;
        });
        $worker->ownPool($pool);
        $lease = $pool->acquire($key, static function (): void {});
        $waiter = $pool->acquire($key, static function (int $id, mixed $connection, ?Throwable $error) use (&$settled): void {
            expect($connection)->toBeNull()->and($error)->toBeInstanceOf(RuntimeException::class);
            $settled[] = $id;
        });

        expect($loop->diagnostics()->timersActive)->toBe(3);
        $reactor->rejectClearCount = 10;
        expect($worker->close(...))->toThrow(RuntimeException::class)
            ->and($worker->acceptingBackgroundWork())->toBeFalse()
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and(fread($peer, 1))->toBe('')
            ->and($closed)->toBe(1)
            ->and($settled)->toBe([$waiter])
            ->and($pool->waitingCount())->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(3);
        expect($reactor->fireNextTimer())->toBeTrue()->and($periodic)->toBe(0);
        $reactor->rejectClearCount = 0;
        $worker->close();
        expect($loop->diagnostics()->timersActive)->toBe(0)
            ->and($closed)->toBe(1)
            ->and($settled)->toBe([$waiter])
            ->and($pool->release($lease))->toBeTrue();
    } finally {
        $reactor->rejectClearCount = 0;
        $worker->close();
        $connection->abort();
        $pool->close();
        fclose($peer);
    }
});
