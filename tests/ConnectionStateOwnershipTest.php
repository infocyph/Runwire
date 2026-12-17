<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

require_once __DIR__ . '/Support/SocketFixture.php';

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\ConnectionFactory;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use LogicException;
use RuntimeException;
use stdClass;


it('supports a real local half-close while still accepting inbound data', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$client, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = ConnectionFactory::accepted($loop, $client);
    $data = [];
    $closes = [];
    $connection->onData(function ($stream) use (&$data): void {
        $data[] = $stream->read();
        $stream->closeGracefully();
    });
    $connection->onClose(function (Connection $connection, CloseReason $reason) use (&$closes): void {
        expect($connection->state())->toBe(ConnectionState::CLOSED);
        $closes[] = $reason;
    });
    $connection->shutdownWrite();
    $connection->pauseReads();
    expect($connection->isReadPaused())->toBeTrue();
    $connection->resumeReads();
    expect($connection->isReadPaused())->toBeFalse();
    expect($connection->state())->toBe(ConnectionState::HALF_CLOSED)
        ->and($connection->write('prohibited')->state)->toBe(WriteState::CLOSED)
        ->and(fn() => $connection->shutdownWrite())->toThrow(LogicException::class);
    expect(fread($peer, 1))->toBe('');
    fwrite($peer, 'response');
    $loop->delay(0.05, static function () use ($loop): void {
        $loop->stop();
    });
    $loop->run();

    expect($data)->toBe(['response'])
        ->and($connection->state())->toBe(ConnectionState::CLOSED)
        ->and($closes)->toBe([CloseReason::LOCAL_GRACEFUL])
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    $connection->abort();
    fclose($peer);
});

it('rejects local half-close after draining or closing without double-close events', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$client, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = ConnectionFactory::accepted($loop, $client);
    $closed = 0;
    $connection->onClose(function () use (&$closed): void {
        ++$closed;
    });
    $connection->closeGracefully();
    expect($connection->state())->toBe(ConnectionState::CLOSED)
        ->and(fn() => $connection->shutdownWrite())->toThrow(LogicException::class);
    $connection->closeGracefully();
    $connection->abort();
    expect($closed)->toBe(1);
    fclose($peer);
});

it('delivers unread bounded bytes to a new protocol callback owner once', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$client, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = ConnectionFactory::accepted($loop, $client);
    $old = [];
    $new = [];
    $owner = new stdClass();
    $connection->onData(function ($stream) use (&$old, &$new, $owner): void {
        $old[] = $stream->read(4);
        $stream->handoffCallbacks(
            $owner,
            function ($stream) use (&$new): void {
                $new[] = $stream->read();
            },
            static function (): void {},
            static function (): void {},
        );
    });
    fwrite($peer, 'initrest');
    $loop->delay(0.05, static function () use ($loop): void {
        $loop->stop();
    });
    $loop->run();

    expect($old)->toBe(['init'])
        ->and($new)->toBe(['rest'])
        ->and($connection->receivedBytes())->toBe(0);
    expect(fn() => $connection->releaseCallbacks(new stdClass()))->toThrow(LogicException::class);
    $connection->releaseCallbacks($owner);
    $connection->abort();
    fclose($peer);
    expect($loop->diagnostics()->readWatchers)->toBe(0);
});

it('rolls back earlier connection timers if subsequent timer or watcher admission fails', function (bool $rejectWatcher): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;

    try {
        $reactor->rejectAfterIn = $rejectWatcher ? 0 : 2;
        $reactor->rejectNextAdd = $rejectWatcher;
        $reactor->rejectClearCount = 1;
        expect(fn() => new Connection($loop, $stream, new ConnectionLimits(idleTimeoutSeconds: 30.0, lifetimeTimeoutSeconds: 60.0)))
            ->toThrow(RuntimeException::class, $rejectWatcher
                ? 'Swoole/OpenSwoole failed to register a Runwire stream watcher.'
                : 'Injected host timer rejection.');
        expect($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
        $connection = new Connection($loop, $stream);
        $connection->abort();
        expect($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        \Infocyph\Runwire\Tests\Support\closeSocket($stream);
        fclose($peer);
    }
})->with([false, true]);

it('fences new connection admission after persistent native timer cleanup rejection until explicit loop recovery', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $limits = new ConnectionLimits(idleTimeoutSeconds: 30.0, lifetimeTimeoutSeconds: 60.0);

    try {
        $reactor->rejectAfterIn = 2;
        $reactor->rejectClearCount = 10;
        expect(fn() => new Connection($loop, $stream, $limits))->toThrow(RuntimeException::class, 'Injected host timer rejection.');
        expect($loop->diagnostics()->timersActive)->toBe(1)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
        expect(fn() => new Connection($loop, $stream))->toThrow(RuntimeException::class, 'Swoole/OpenSwoole failed to clear an active Runwire timer.');
        expect($loop->diagnostics()->timersActive)->toBe(1)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);

        $reactor->rejectClearCount = 0;
        Connection::recoverFailedAdmissions($loop);
        expect($loop->diagnostics()->timersActive)->toBe(0);
        $connection = new Connection($loop, $stream, $limits);
        $connection->abort();
        expect($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $reactor->rejectClearCount = 0;
        Connection::recoverFailedAdmissions($loop);
        \Infocyph\Runwire\Tests\Support\closeSocket($stream);
        fclose($peer);
    }
});

it('drains buffered encrypted transport data without another native readiness notification', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $connection = new Connection($loop, $stream, new ConnectionLimits(readChunkBytes: 4, maxReadBytesPerTick: 8), encrypted: true);
    $received = [];

    try {
        $connection->onData(static function (Connection $owner) use (&$received): void {
            $received[] = $owner->read();
            if (count($received) === 3) {
                $owner->abort();
            }
        });
        // Simulate bytes already held by a TLS stream with no additional native event.
        $connection->pauseReads();
        fwrite($peer, 'abcdefghijklmno!qr');
        $connection->resumeReads();
        $loop->run();

        expect($received)->toBe(['abcdefgh', 'ijklmno!', 'qr'])
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($connection->state())->toBe(ConnectionState::CLOSED);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('retires the initial encrypted read continuation on close before delivery', function (): void {
    $loop = new SelectLoop();
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $connection = new Connection($loop, $stream, encrypted: true);

    try {
        expect($loop->diagnostics()->deferredBacklog)->toBe(1)
            ->and($loop->diagnostics()->readWatchers)->toBe(1);
        $connection->abort();
        expect($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('rolls back an encrypted read continuation when either registration fails', function (bool $rejectWatcher): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;

    try {
        $reactor->rejectNextAdd = $rejectWatcher;
        $reactor->rejectNextDefer = !$rejectWatcher;
        expect(fn() => new Connection($loop, $stream, encrypted: true))->toThrow(RuntimeException::class, $rejectWatcher
            ? 'Swoole/OpenSwoole failed to register a Runwire stream watcher.'
            : 'Injected host defer rejection.');
        expect($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        $connection = new Connection($loop, $stream, encrypted: true);
        $connection->abort();
        expect($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        \Infocyph\Runwire\Tests\Support\closeSocket($stream);
        fclose($peer);
    }
})->with([true, false]);
