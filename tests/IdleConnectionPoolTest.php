<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\BoundedConnectionPool;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialEndpoint;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\IdleConnectionPool;
use Infocyph\Runwire\Network\PoolIsolationKey;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use RuntimeException;
use Throwable;


it('never reuses a stream under a different tenant scope and closes overflow victims', function (): void {
    $loop = new SelectLoop();
    $pool = new IdleConnectionPool($loop, maxIdle: 1, idleTtlSeconds: 1.0);
    $origin = DialEndpoint::parse('unix:///tmp/runwire-pool-a.sock');
    $a = new PoolIsolationKey($origin, 'worker-a');
    $b = new PoolIsolationKey($origin, 'worker-b');
    $first = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $second = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($first);
    \PHPUnit\Framework\Assert::assertIsArray($second);
    \PHPUnit\Framework\Assert::assertCount(2, $first);
    \PHPUnit\Framework\Assert::assertCount(2, $second);
    [$sockA, $peerA] = $first;
    [$sockB, $peerB] = $second;
    $firstConnection = new Connection($loop, $sockA);
    $secondConnection = new Connection($loop, $sockB);

    try {
        expect($pool->store($a, $firstConnection))->toBeTrue()
            ->and($pool->count())->toBe(1)
            ->and($pool->take($b))->toBeNull()
            ->and($pool->count())->toBe(1);
        expect($pool->store($b, $secondConnection))->toBeTrue()
            ->and($firstConnection->state())->toBe(ConnectionState::CLOSED)
            ->and($pool->count())->toBe(1)
            ->and($pool->take($a))->toBeNull()
            ->and($pool->take($b))->toBe($secondConnection)
            ->and($pool->count())->toBe(0)
            ->and($secondConnection->isPoolIdleSafe())->toBeTrue();
    } finally {
        $pool->close();
        $firstConnection->abort();
        $secondConnection->abort();
        fclose($peerA);
        fclose($peerB);
    }

    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('refuses to retain a plaintext socket under a TLS and ALPN identity', function (): void {
    $loop = new SelectLoop();
    $pool = new IdleConnectionPool($loop, 1);
    $key = new PoolIsolationKey(
        DialEndpoint::parse('tcp://127.0.0.1:443'),
        'worker-a',
        new \Infocyph\Runwire\Network\TlsClientOptions('localhost', alpnProtocols: ['http/1.1']),
        tlsPolicyIdentity: 'trust-revision-1',
        negotiatedAlpn: 'http/1.1',
    );
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    expect($pair)->toHaveCount(2);
    [$socket, $peer] = $pair;
    $connection = new Connection($loop, $socket);

    try {
        expect($key->acceptsTransport($connection))->toBeFalse()
            ->and($pool->store($key, $connection))->toBeFalse()
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and($pool->count())->toBe(0);
    } finally {
        $pool->close();
        $connection->abort();
        fclose($peer);
    }
});

it('evicts idle sockets on unsolicited response bytes or deadline without stale reuse', function (): void {
    $loop = new SelectLoop();
    $pool = new IdleConnectionPool($loop, maxIdle: 2, idleTtlSeconds: 0.03);
    $key = new PoolIsolationKey(DialEndpoint::parse('unix:///tmp/runwire-pool-b.sock'), 'worker-a');
    $first = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $second = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($first);
    \PHPUnit\Framework\Assert::assertIsArray($second);
    \PHPUnit\Framework\Assert::assertCount(2, $first);
    \PHPUnit\Framework\Assert::assertCount(2, $second);
    [$sockA, $peerA] = $first;
    [$sockB, $peerB] = $second;
    $firstConnection = new Connection($loop, $sockA);
    $secondConnection = new Connection($loop, $sockB);
    $watchdog = $loop->delay(0.08, static function () use ($loop): void {
        $loop->stop();
    });

    try {
        expect($pool->store($key, $firstConnection))->toBeTrue();
        fwrite($peerA, 'unsolicited-next-response');
        $loop->run();
        expect($pool->count())->toBe(0)
            ->and($firstConnection->state())->toBe(ConnectionState::CLOSED)
            ->and($pool->take($key))->toBeNull();
        expect($pool->store($key, $secondConnection))->toBeTrue();
        $loop->delay(0.045, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
        expect($secondConnection->state())->toBe(ConnectionState::CLOSED)
            ->and($pool->take($key))->toBeNull();
    } finally {
        $loop->cancel($watchdog);
        $pool->close();
        $firstConnection->abort();
        $secondConnection->abort();
        fclose($peerA);
        fclose($peerB);
    }

    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('does not borrow an expired idle connection before its timer has been dispatched', function (): void {
    $loop = new SelectLoop();
    $pool = new IdleConnectionPool($loop, maxIdle: 1, idleTtlSeconds: 0.001);
    $key = new PoolIsolationKey(DialEndpoint::parse('unix:///tmp/runwire-idle-expiry.sock'), 'worker');
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $connection = new Connection($loop, $socket);

    try {
        expect($pool->store($key, $connection))->toBeTrue();
        usleep(5_000);
        expect($pool->take($key))->toBeNull()
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and($pool->count())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $pool->close();
        $connection->abort();
        fclose($peer);
    }
});

it('closes every idle socket even when native expiry cancellation rejects retirement', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pool = new IdleConnectionPool($loop, 2);
    $key = new PoolIsolationKey(DialEndpoint::parse('unix:///tmp/runwire-idle-retirement.sock'), 'worker');
    $first = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $second = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($first);
    \PHPUnit\Framework\Assert::assertIsArray($second);
    [$socketA, $peerA] = $first;
    [$socketB, $peerB] = $second;
    $a = new Connection($loop, $socketA);
    $b = new Connection($loop, $socketB);

    try {
        expect($pool->store($key, $a))->toBeTrue()->and($pool->store($key, $b))->toBeTrue();
        $reactor->rejectClearCount = 3;
        expect($pool->close(...))->toThrow(RuntimeException::class)
            ->and($pool->count())->toBe(0)
            ->and($a->state())->toBe(ConnectionState::CLOSED)
            ->and($b->state())->toBe(ConnectionState::CLOSED)
            ->and($pool->retirementPending())->toBeTrue()
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $pool->close();
        expect($pool->retirementPending())->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $reactor->rejectClearCount = 0;
        $pool->close();
        $a->abort();
        $b->abort();
        fclose($peerA);
        fclose($peerB);
    }
});

it('rejects idle sockets with kernel-readable data or EOF before native event dispatch', function (bool $eof): void {
    $loop = new SelectLoop();
    $pool = new IdleConnectionPool($loop, 1);
    $key = new PoolIsolationKey(DialEndpoint::parse('unix:///tmp/runwire-pool-pending-read.sock'), 'worker');
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $connection = new Connection($loop, $stream);

    try {
        expect($pool->store($key, $connection))->toBeTrue();
        if ($eof) {
            stream_socket_shutdown($peer, STREAM_SHUT_WR);
        } else {
            expect(fwrite($peer, 'unsolicited'))->toBe(11);
        }
        // Deliberately do not drive the loop: logical buffered bytes alone
        // cannot prove that this transport is still safe to borrow.
        expect($connection->receivedBytes())->toBe(0)
            ->and($pool->take($key))->toBeNull()
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and($pool->count())->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $pool->close();
        $connection->abort();
        fclose($peer);
    }
})->with([false, true]);

it('keeps rejected admitted socket retirement within active capacity and resumes FIFO after explicit recovery', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pool = new BoundedConnectionPool($loop, maxActive: 1, maxWaiting: 2);
    $key = new PoolIsolationKey(DialEndpoint::parse('unix:///tmp/runwire-pool-retire.sock'), 'worker');
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $connection = new Connection($loop, $stream, new \Infocyph\Runwire\Network\ConnectionLimits(idleTimeoutSeconds: 30.0));
    $connection->onData(static function (): void {});
    $granted = [];

    try {
        $lease = $pool->acquire($key, static function (): void {});
        $waiting = $pool->acquire($key, static function (int $id, ?Connection $socket, ?Throwable $error) use (&$granted): void {
            expect($socket)->toBeNull()->and($error)->toBeNull();
            $granted[] = $id;
        });
        $reactor->rejectClearCount = 10;
        expect(fn() => $pool->release($lease, $connection))->toThrow(RuntimeException::class);
        expect($pool->retirementPending())->toBeTrue()
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and($pool->waitingCount())->toBe(1)
            ->and($granted)->toBe([]);
        $reactor->rejectClearCount = 0;
        $pool->recoverRetirement();
        expect($pool->retirementPending())->toBeFalse()
            ->and($granted)->toBe([$waiting])
            ->and($pool->release($waiting))->toBeTrue()
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $reactor->rejectClearCount = 0;
        $pool->close();
        $connection->abort();
        fclose($peer);
    }
});
