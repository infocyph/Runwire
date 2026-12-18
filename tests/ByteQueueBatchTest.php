<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\Internal\ByteQueue;

it('coalesces short queued heads without releasing capacity until actual bytes are consumed', function (): void {
    $budget = new ByteBudget(65_536);
    $queue = new ByteQueue($budget);
    for ($i = 0; $i < 32; ++$i) {
        $queue->append('abc');
    }
    $queue->discard(1);
    $before = $budget->used();
    expect($queue->frontBatch(128))->toBe('bc' . str_repeat('abc', 15))
        ->and($queue->frontBatch(5))->toBe('bcabc')
        ->and($budget->used())->toBe($before);
    $queue->discard(4);
    expect($queue->frontBatch(6))->toBe('cabcab')
        ->and($budget->used())->toBe($before - 4);
    $queue->clear();
    $large = str_repeat('x', 2_048);
    $queue->append($large);
    $queue->append('tail');
    expect($queue->frontBatch(16_384))->toBe($large);
    $queue->clear();
    expect($budget->used())->toBe(0);
});

it('preserves actual socket wire order across batched queued chunks and partial write turns', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new \RuntimeException('Socket pair unavailable.');
    }
    [$stream, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $budget = new ByteBudget(4_096);
    $connection = new Connection($loop, $stream, new ConnectionLimits(maxWriteBytesPerTick: 16), bufferBudget: $budget);
    $expected = str_repeat('x', 20) . str_repeat('abc', 32);
    $received = '';
    $watchdog = $loop->delay(2.0, $loop->stop(...));
    $reader = $loop->onReadable($peer, static function () use ($loop, $peer, &$received, $expected): void {
        $received .= (string) fread($peer, 11);
        if (strlen($received) >= strlen($expected)) {
            $loop->stop();
        }
    });
    try {
        expect($connection->write(str_repeat('x', 20))->accepted())->toBeTrue();
        for ($i = 0; $i < 32; ++$i) {
            expect($connection->write('abc')->accepted())->toBeTrue();
        }
        $loop->run();
        expect($received)->toBe($expected)
            ->and($connection->bytesWritten())->toBe(strlen($expected))
            ->and($connection->pendingWriteBytes())->toBe(0)
            ->and($budget->used())->toBe(0);
    } finally {
        $loop->cancel($watchdog);
        $loop->cancel($reader);
        $connection->abort();
        fclose($peer);
    }
});
