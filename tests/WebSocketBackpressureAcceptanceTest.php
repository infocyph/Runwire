<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;


it('bounds outgoing WebSocket messages behind a stalled peer and resumes under drain pressure', function (bool $abortOnDrain): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    expect($pair)->toHaveCount(2);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);

    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, new ConnectionLimits(
        sendLowWatermarkBytes: 1_024,
        sendHighWatermarkBytes: 2_048,
        maxSendBufferBytes: 4_096,
        maxWriteBytesPerTick: 1_024,
    ));
    $session = new WebSocketSession($loop, $connection, new WebSocketOptions(
        maxFramePayloadBytes: 2_048,
        maxMessageBytes: 4_096,
        maxBufferedBytes: 8_192,
        heartbeatIntervalSeconds: 1.0,
        idleTimeoutSeconds: 2.0,
    ));
    $pressured = false;
    $rejected = false;
    $drained = false;
    $secondDrained = false;
    $wire = '';
    $watcher = null;
    $stop = null;

    try {
        for ($i = 0; $i < 8_192; ++$i) {
            $result = $session->sendText(str_repeat('x', 512));
            $pressured = $pressured || $result->pressured();
            if (!$result->accepted()) {
                $rejected = true;
                break;
            }
        }

        expect($pressured)->toBeTrue()
            ->and($rejected)->toBeTrue()
            ->and($connection->pendingWriteBytes())->toBeLessThanOrEqual(4_096);

        $session->onDrain(static function (WebSocketSession $owner) use (&$drained, $abortOnDrain, $connection): void {
            $drained = !$owner->isClosed();
            if ($abortOnDrain) {
                $connection->abort();
            }
        });
        $session->onDrain(static function () use (&$secondDrained): void {
            $secondDrained = true;
        });
        $watcher = $loop->onReadable($peer, static function ($stream) use (&$wire): void {
            while (($part = fread($stream, 65_536)) !== false && $part !== '') {
                $wire .= $part;
            }
        });
        $stop = $loop->delay(0.2, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();

        expect($drained)->toBeTrue()
            ->and($secondDrained)->toBe(!$abortOnDrain)
            ->and(strlen($wire))->toBeGreaterThan(0)
            ->and($connection->pendingWriteBytes())->toBeLessThanOrEqual(4_096);
    } finally {
        if (is_int($watcher)) {
            $loop->cancel($watcher);
        }
        if (is_int($stop)) {
            $loop->cancel($stop);
        }
        $connection->abort();
        fclose($peer);
    }

    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([false, true]);

it('terminates a WebSocket whose close frame exceeds the transport budget', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, new ConnectionLimits(
        sendLowWatermarkBytes: 1,
        sendHighWatermarkBytes: 2,
        maxSendBufferBytes: 3,
    ));
    try {
        $session = new WebSocketSession($loop, $connection);
        expect($session->close()->accepted())->toBeFalse()
            ->and($session->isClosed())->toBeTrue()
            ->and($session->close()->accepted())->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('releases transport ownership and heartbeat when initial WebSocket bytes exceed capacity', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, new ConnectionLimits());
    $options = new WebSocketOptions(maxFramePayloadBytes: 16, maxMessageBytes: 32, maxBufferedBytes: 32);
    try {
        expect(fn() => new WebSocketSession($loop, $connection, $options, initialBytes: str_repeat('x', 33)))
            ->toThrow(\Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException::class);
        expect($connection->closeReason())->not->toBeNull()
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('does not retain new message and drain observers after WebSocket closure', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, new ConnectionLimits());
    try {
        $session = new WebSocketSession($loop, $connection);
        $connection->abort();
        $marker = new \stdClass();
        $observer = static function () use ($marker): void {
            $marker->called = true;
        };
        $reference = \WeakReference::create($marker);
        $session->onMessage($observer)->onDrain($observer);
        unset($observer, $marker);
        expect($reference->get() === null)->toBeTrue();
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('aborts upgraded WebSocket transport when the host rejects initial deferred delivery', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket, new ConnectionLimits());
    try {
        $reactor->rejectNextDefer = true;
        $reactor->rejectClearCount = 2;
        expect(fn() => new WebSocketSession($loop, $connection, initialBytes: 'x'))
            ->toThrow(\RuntimeException::class, 'Injected host defer rejection.');
        expect($connection->closeReason())->not->toBeNull()
            ->and($reactor->rejectClearCount)->toBe(2)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('retires the liveness timer as soon as the close handshake starts', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket);
    try {
        $session = new WebSocketSession($loop, $connection);
        expect($loop->diagnostics()->timersActive)->toBe(1)
            ->and($session->close()->accepted())->toBeTrue()
            ->and($session->isClosing())->toBeTrue()
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $connection->abort();
        expect($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('does not send periodic pings while valid inbound traffic is recent', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket);
    stream_set_blocking($peer, false);
    try {
        $session = new WebSocketSession($loop, $connection, new WebSocketOptions(heartbeatIntervalSeconds: 30.0, idleTimeoutSeconds: 60.0));
        expect($session->isClosed())->toBeFalse()
            ->and($reactor->fireNextTimer())->toBeTrue()
            ->and($loop->diagnostics()->timersActive)->toBe(1)
            ->and(fread($peer, 128))->toBe('');
        $connection->abort();
        expect($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('releases WebSocket callbacks and queued pump when native heartbeat retirement is rejected', function (int $rejections): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket);
    $calls = 0;
    $session = new WebSocketSession($loop, $connection, initialBytes: 'x');
    $marker = new \stdClass();
    $reference = \WeakReference::create($marker);
    $session->onMessage(static function () use ($marker): void {
        $marker->called = true;
    });
    $session->onClose(static function () use (&$calls): void {
        ++$calls;
    });
    unset($marker);

    try {
        $reactor->rejectClearCount = $rejections;
        if ($rejections > 1) {
            expect(fn() => $connection->abort())->toThrow(\RuntimeException::class);
            expect($loop->diagnostics()->timersActive)->toBe(1);
        } else {
            $connection->abort();
        }
        expect($session->isClosed())->toBeTrue()
            ->and($calls)->toBe(1)
            ->and($reference->get())->toBeNull()
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0);

        $reactor->rejectClearCount = 0;
        $session->close();
        expect($loop->diagnostics()->timersActive)->toBe(0)
            ->and($calls)->toBe(1);
    } finally {
        $reactor->rejectClearCount = 0;
        $connection->abort();
        $session->close();
        fclose($peer);
    }
})->with([1, 2]);

it('preserves the WebSocket close-deadline failure when transport retirement also fails', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket);
    $session = new WebSocketSession($loop, $connection);
    try {
        $reactor->rejectNextAfter = true;
        $reactor->rejectDeleteCount = 1;
        expect(fn() => $session->close())->toThrow(\RuntimeException::class, 'Injected host timer rejection.')
            ->and($session->isClosed())->toBeTrue()
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        $session->close();
        $connection->abort();
        expect($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $reactor->rejectDeleteCount = 0;
        $connection->abort();
        $session->close();
        fclose($peer);
    }
});

it('retires a failed deferred WebSocket continuation without losing its initiating exception', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket);
    $session = new WebSocketSession($loop, $connection, new WebSocketOptions(maxFramesPerTurn: 1), clientMode: true, initialBytes: "\x81\x01x\x81\x01y");
    $calls = 0;
    $session->onMessage(static function () use ($reactor): void {
        $reactor->rejectNextDefer = true;
        $reactor->rejectDeleteCount = 1;
    });
    $session->onClose(static function () use (&$calls): void {
        ++$calls;
    });

    try {
        expect($loop->run(...))->toThrow(\RuntimeException::class, 'Injected host defer rejection.')
            ->and($session->isClosed())->toBeTrue()
            ->and($calls)->toBe(1)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
        $connection->abort();
        $session->close();
        expect($calls)->toBe(1)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $reactor->rejectDeleteCount = 0;
        $connection->abort();
        $session->close();
        fclose($peer);
    }
});

it('revokes an admitted WebSocket pump even when native one-shot retirement is rejected', function (bool $retry): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $loop = new \Infocyph\Runwire\Tests\Fixtures\RejectDeferredRetirementLoop();
    $connection = new Connection($loop, $socket);
    $session = new WebSocketSession($loop, $connection, clientMode: true, initialBytes: "\x81\x01x");
    $reference = \WeakReference::create($session);
    $calls = 0;
    $session->onMessage(static function (): void {
        throw new \RuntimeException('Stale WebSocket frame was delivered.');
    });
    $session->onClose(static function () use (&$calls): void {
        ++$calls;
    });

    try {
        expect($connection->abort(...))->toThrow(\RuntimeException::class, 'Injected deferred retirement rejection.')
            ->and($session->isClosed())->toBeTrue()
            ->and($calls)->toBe(1);
        if ($retry) {
            $loop->rejectRetirement = false;
            $session->close();
        }
        unset($session);
        expect($reference->get())->toBeNull();
        $loop->run();
        expect($calls)->toBe(1);
    } finally {
        $loop->rejectRetirement = false;
        $connection->abort();
        fclose($peer);
    }
})->with([false, true]);
