<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Internal\AdaptiveIoWindow;
use Infocyph\Runwire\Network\Internal\ByteBudget;

it('adapts only unconstrained attempts inside the configured ceiling', function (): void {
    expect(AdaptiveIoWindow::create(false, 16_384))->toBeNull();
    $window = AdaptiveIoWindow::create(true, 16_384);
    \PHPUnit\Framework\Assert::assertInstanceOf(AdaptiveIoWindow::class, $window);
    expect($window->bytes())->toBe(4_096);
    $window->observe(1_024, 1_024);
    expect($window->bytes())->toBe(4_096);
    $window->observe(4_096, 4_096);
    $window->observe(8_192, 8_192);
    expect($window->bytes())->toBe(16_384);
    $window->observe(16_384, 16_384);
    expect($window->bytes())->toBe(16_384);
    $window->observe(16_384, 0);
    $window->observe(8_192, 1);
    $window->observe(4_096, 0);
    expect($window->bytes())->toBe(4_096);
});

it('preserves exact byte order and shared accounting in adaptive mode', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $loop = new SelectLoop();
    $budget = new ByteBudget(32_768);
    $limits = new ConnectionLimits(
        readChunkBytes: 16_384,
        maxReadBytesPerTick: 16_384,
        receiveLowWatermarkBytes: 4_096,
        receiveHighWatermarkBytes: 16_384,
        maxReceiveBufferBytes: 32_768,
        sendLowWatermarkBytes: 4_096,
        sendHighWatermarkBytes: 16_384,
        maxSendBufferBytes: 32_768,
        maxWriteBytesPerTick: 16_384,
    );
    $connection = new Connection($loop, $stream, $limits, bufferBudget: $budget);
    $connection->configureAdaptiveIo(true);
    $payload = str_repeat('abcd', 4_096);
    $received = '';
    $connection->onData(static function (Connection $connection) use (&$received, $loop): void {
        $received .= $connection->read();
        $loop->stop();
    });
    $watchdog = $loop->delay(1.0, $loop->stop(...));

    try {
        expect(fwrite($peer, $payload))->toBe(strlen($payload));
        $loop->run();
        expect($received)->toBe($payload)
            ->and($budget->used())->toBe(0);
        $connection->onDrain(static function () use ($loop): void {
            $loop->stop();
        });
        expect($connection->write($payload)->accepted())->toBeTrue();
        $loop->run();
        stream_set_timeout($peer, 1);
        expect(stream_get_contents($peer, strlen($payload)))->toBe($payload)
            ->and($connection->bytesWritten())->toBe(strlen($payload))
            ->and($budget->used())->toBe(0);
    } finally {
        $loop->cancel($watchdog);
        $connection->abort();
        fclose($peer);
    }
});
