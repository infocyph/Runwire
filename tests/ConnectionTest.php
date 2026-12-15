<?php

declare(strict_types=1);

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\Internal\ByteBudget;

/**
 * @return array{resource, resource}
 * @throws \Throwable
 */
function runwireConnectionPair(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    if (!isset($pair[0], $pair[1])) {
        throw new \RuntimeException('Unable to create a complete test socket pair.');
    }

    return [$pair[0], $pair[1]];
}

it('keeps callback ownership and original failure when a connection callback throws', function (): void {
    [$stream, $peer] = runwireConnectionPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $stream);
    $invoke = new ReflectionMethod(Connection::class, 'invoke');
    $error = new RuntimeException('primary connection callback failure');

    try {
        $invoke->invoke($connection, null);
        expect($connection->state())->toBe(ConnectionState::OPEN);

        expect(static fn(): mixed => $invoke->invoke(
            $connection,
            static function (Connection $current) use ($error): void {
                expect($current->state())->toBe(ConnectionState::OPEN);

                throw $error;
            },
        ))->toThrow(RuntimeException::class, 'primary connection callback failure');
        expect($connection->state())->toBe(ConnectionState::CLOSED);
    } finally {
        if ($connection->state() !== ConnectionState::CLOSED) {
            $connection->abort();
        }
        fclose($peer);
    }
});

it('bounds receive buffering and resumes below the low watermark', function (): void {
    [$server, $peer] = runwireConnectionPair();
    $loop = new SelectLoop();
    $limits = new ConnectionLimits(
        readChunkBytes: 1_024,
        maxReadBytesPerTick: 8_192,
        receiveLowWatermarkBytes: 2_048,
        receiveHighWatermarkBytes: 4_096,
        maxReceiveBufferBytes: 8_192,
        sendLowWatermarkBytes: 2_048,
        sendHighWatermarkBytes: 4_096,
        maxSendBufferBytes: 8_192,
        maxWriteBytesPerTick: 4_096,
    );
    $connection = new Connection($loop, $server, $limits);
    expect($connection->id())->toBe(get_resource_id($server));

    fwrite($peer, str_repeat('r', 8_192));
    $loop->delay(0.02, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();

    expect($connection->receivedBytes())->toBe(4_096)
        ->and($connection->isReadPressurePaused())->toBeTrue()
        ->and(strlen($connection->read(3_072)))->toBe(3_072)
        ->and($connection->isReadPressurePaused())->toBeFalse();

    $connection->abort();
    fclose($peer);
});

it('bounds the send queue and signals drain after pressure clears', function (): void {
    [$server, $peer] = runwireConnectionPair();
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $limits = new ConnectionLimits(
        readChunkBytes: 1_024,
        maxReadBytesPerTick: 4_096,
        receiveLowWatermarkBytes: 1_024,
        receiveHighWatermarkBytes: 2_048,
        maxReceiveBufferBytes: 4_096,
        sendLowWatermarkBytes: 4_096,
        sendHighWatermarkBytes: 8_192,
        maxSendBufferBytes: 65_536,
        maxWriteBytesPerTick: 4_096,
    );
    $connection = new Connection($loop, $server, $limits);
    $pressured = false;

    for ($i = 0; $i < 4_096; ++$i) {
        $result = $connection->write(str_repeat('w', 4_096));
        if ($result->state === WriteState::PRESSURED) {
            $pressured = true;
            break;
        }
        if ($result->state === WriteState::REJECTED_LIMIT) {
            break;
        }
    }

    expect($pressured)->toBeTrue()
        ->and($connection->pendingWriteBytes())->toBeLessThanOrEqual($limits->maxSendBufferBytes)
        ->and($connection->write(str_repeat('x', $limits->maxSendBufferBytes + 1))->state)->toBe(WriteState::REJECTED_LIMIT);

    $drained = false;
    $connection->onDrain(static function () use (&$drained, $loop): void {
        $drained = true;
        $loop->stop();
    });
    $loop->onReadable($peer, static function ($stream): void {
        do {
            $chunk = fread($stream, 65_536);
        } while ($chunk !== '' && $chunk !== false);
    });
    $loop->delay(1.0, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();

    expect($drained)->toBeTrue()->and($connection->isWritePressured())->toBeFalse();
    $connection->abort();
    fclose($peer);
});

it('delivers final bytes before peer EOF closes the connection', function (): void {
    [$server, $peer] = runwireConnectionPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $payload = '';
    $connection->onData(static function (Connection $connection) use (&$payload): void {
        $payload .= $connection->read();
    });

    fwrite($peer, 'final-bytes');
    stream_socket_shutdown($peer, STREAM_SHUT_WR);
    $loop->delay(0.2, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();

    expect($payload)->toBe('final-bytes')
        ->and($connection->state())->toBe(ConnectionState::CLOSED)
        ->and($connection->closeReason())->toBe(CloseReason::PEER_CLOSED);
    fclose($peer);
});

it('flushes a synchronous EOF response before closing', function (): void {
    [$server, $peer] = runwireConnectionPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $connection->onEof(static function (Connection $connection): void { $connection->write('bye'); });

    stream_socket_shutdown($peer, STREAM_SHUT_WR);
    $loop->delay(1.0, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();

    expect(stream_get_contents($peer))->toBe('bye')->and($connection->closeReason())->toBe(CloseReason::PEER_CLOSED);
    fclose($peer);
});

it('uses activity-aware idle deadlines without rescheduling on every I/O', function (): void {
    [$server, $peer] = runwireConnectionPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server, new ConnectionLimits(idleTimeoutSeconds: 0.06));
    $connection->onData(static function (Connection $connection): void {
        $connection->read();
    });

    $loop->delay(0.04, static function () use ($peer): void { fwrite($peer, 'keepalive'); });
    $loop->delay(0.075, static function () use ($connection, $loop): void {
        expect($connection->state())->toBe(ConnectionState::OPEN);
        $loop->stop();
    });
    $loop->run();

    $connection->abort();
    fclose($peer);
});


it('contains immediate peer-close write warnings and restores the caller error handler', function (): void {
    [$server, $peer] = runwireConnectionPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    fclose($peer);

    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, $message];

        return true;
    });

    try {
        $result = $connection->write('x');
        if ($connection->state() !== ConnectionState::CLOSED) {
            $loop->delay(0.05, static function () use ($loop): void {
    $loop->stop();
});
            $loop->run();
        }
        trigger_error('runwire-error-handler-restored', E_USER_WARNING);
    } finally {
        restore_error_handler();
    }

    expect($connection->state())->toBe(ConnectionState::CLOSED)
        ->and($connection->closeReason())->toBe(CloseReason::WRITE_ERROR)
        ->and($result->state)->toBeIn([WriteState::ACCEPTED, WriteState::PRESSURED, WriteState::CLOSED])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0][0])->toBe(E_USER_WARNING)
        ->and($warnings[0][1])->toBe('runwire-error-handler-restored');
});

it('contains buffered peer-close write warnings', function (): void {
    [$server, $peer] = runwireConnectionPair();
    $loop = new SelectLoop();
    $connection = new Connection(
        $loop,
        $server,
        new ConnectionLimits(maxWriteBytesPerTick: 1),
    );

    $result = $connection->write(str_repeat('x', 4_096));
    expect($result->accepted())->toBeTrue()
        ->and($connection->pendingWriteBytes())->toBeGreaterThan(0);

    $connection->pauseReads();
    fclose($peer);
    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, $message];

        return true;
    });

    try {
        $loop->delay(0.1, static function () use ($loop): void {
    $loop->stop();
});
        $loop->run();
    } finally {
        restore_error_handler();
    }

    expect($connection->state())->toBe(ConnectionState::CLOSED)
        ->and($connection->closeReason())->toBe(CloseReason::WRITE_ERROR)
        ->and($warnings)->toBe([]);
});

it('fails closed on shared receive exhaustion without stranding an empty paused connection', function (): void {
    [$firstStream, $firstPeer] = runwireConnectionPair();
    [$secondStream, $secondPeer] = runwireConnectionPair();
    $loop = new SelectLoop();
    $budget = new ByteBudget(128);
    $first = new Connection($loop, $firstStream, bufferBudget: $budget);
    $second = new Connection($loop, $secondStream, bufferBudget: $budget);

    try {
        $first->onData(static function () use ($loop): void {
            $loop->stop();
        });
        expect(fwrite($firstPeer, str_repeat('a', 128)))->toBe(128);
        $loop->run();
        expect($first->receivedBytes())->toBe(128)
            ->and($budget->used())->toBe(128);
        $second->onClose(static function () use ($loop): void {
            $loop->stop();
        });
        expect(fwrite($secondPeer, 'b'))->toBe(1);
        $loop->run();
        expect($second->state())->toBe(ConnectionState::CLOSED)
            ->and($second->closeReason())->toBe(CloseReason::READ_ERROR)
            ->and($first->receivedBytes())->toBe(128)
            ->and($budget->used())->toBe(128);
        expect($first->read())->toBe(str_repeat('a', 128))
            ->and($budget->used())->toBe(0);
    } finally {
        $first->abort();
        $second->abort();
        fclose($firstPeer);
        fclose($secondPeer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0);
});

it('rolls back earlier connection timers if subsequent timer or watcher admission fails', function (bool $rejectWatcher): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    [$stream, $peer] = runwireConnectionPair();

    try {
        $reactor->rejectAfterIn = $rejectWatcher ? 0 : 2;
        $reactor->rejectNextAdd = $rejectWatcher;
        $reactor->rejectClearCount = 1;
        expect(fn() => new Connection($loop, $stream, new ConnectionLimits(idleTimeoutSeconds: 30.0, lifetimeTimeoutSeconds: 60.0)))
            ->toThrow(RuntimeException::class, $rejectWatcher
                ? 'Swoole/OpenSwoole failed to register a Runwire stream watcher.'
                : 'Injected host timer rejection.');
        expect($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and(is_resource($stream))->toBeTrue();
        $connection = new Connection($loop, $stream);
        $connection->abort();
        expect($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        fclose($peer);
    }
})->with([false, true]);
