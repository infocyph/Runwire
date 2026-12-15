<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Supervisor\Internal\ChildRecord;
use Infocyph\Runwire\Supervisor\Internal\ReadinessChannel;
use Infocyph\Runwire\Supervisor\Internal\ShutdownCoordinator;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use PHPUnit\Framework\Assert;
use RuntimeException;

it('retires every child handle despite independent cancellation failures and retries by record identity', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $owner = new ShutdownCoordinator($loop);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $record = new ChildRecord(
        group: WorkerGroup::callbacks('retirement', 1, static function (): void {}),
        slot: 0,
        pid: 123,
        generation: 1,
        restartCount: 0,
        startedAtNs: 0,
        readyStream: $stream,
        readyWatcherId: $loop->onReadable($stream, static function (): void {}),
        readyTimerId: $loop->delay(10.0, static function (): void {}),
        killTimerId: $loop->delay(10.0, static function (): void {}),
        lifecycleBuffer: 'partial',
    );

    try {
        $reactor->rejectDeleteIn = 1;
        $reactor->rejectClearCount = 1;
        $failure = $owner->retireChild($record);
        expect($failure)->toBeInstanceOf(RuntimeException::class)
            ->and($record->readyStream)->toBeNull()
            ->and($record->lifecycleBuffer)->toBe('')
            ->and($record->killTimerId)->toBeNull()
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        expect($owner->retryRetired($failure))->toBe($failure)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $owner->retryRetired(null);
        fclose($peer);
    }
});

it('retires the signal wake channel and restores signal handlers despite rejected watcher deletion', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $bridge = new \Infocyph\Runwire\Supervisor\Internal\SignalBridge($loop);
    $previous = pcntl_signal_get_handler(SIGCHLD);
    $async = pcntl_async_signals();
    $bridge->open(static function (): void {});
    try {
        $reactor->rejectDeleteIn = 1;
        expect($bridge->close(...))->toThrow(RuntimeException::class)
            ->and(pcntl_signal_get_handler(SIGCHLD))->toBe($previous)
            ->and(pcntl_async_signals())->toBe($async)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
        $bridge->close();
    } finally {
        $bridge->close();
    }
});

it('bounds partial child lifecycle frames and never dispatches an oversized suffix', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $record = new ChildRecord(
        group: WorkerGroup::callbacks('frame-limit', 1, static function (): void {}),
        slot: 0,
        pid: 123,
        generation: 1,
        restartCount: 0,
        startedAtNs: 0,
        readyStream: $stream,
        readyWatcherId: 0,
        readyTimerId: 0,
    );
    $messages = [];
    $receive = static function (string $message) use (&$messages): void {
        $messages[] = $message;
    };

    try {
        expect(fwrite($peer, str_repeat('x', 6_145)))->toBe(6_145);
        ReadinessChannel::readMessages($record, $stream, $receive);
        expect($messages)->toBe([])
            ->and($record->lifecycleBuffer)->toBe('')
            ->and($record->discardingLifecycleFrame)->toBeTrue();
        expect(fwrite($peer, "R\nH\n"))->toBe(4);
        ReadinessChannel::readMessages($record, $stream, $receive);
        expect($messages)->toBe(['H'])
            ->and($record->discardingLifecycleFrame)->toBeFalse();
        $frame = str_repeat('m', 6_144);
        expect(fwrite($peer, $frame . "\n"))->toBe(6_145);
        ReadinessChannel::readMessages($record, $stream, $receive);
        expect($messages)->toBe(['H', $frame]);
    } finally {
        fclose($stream);
        fclose($peer);
    }
});

it('revokes the shutdown reap callback before a rejected timer cancellation', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $owner = new ShutdownCoordinator($loop);
    $record = new ChildRecord(
        group: WorkerGroup::callbacks('reap-fence', 1, static function (): void {}),
        slot: 0,
        pid: 123,
        generation: 1,
        restartCount: 0,
        startedAtNs: 0,
        readyStream: null,
        readyWatcherId: 0,
        readyTimerId: 0,
    );
    $reaps = [];
    $reap = static function () use (&$reaps): void {
        $reaps[] = true;
    };

    try {
        $owner->begin([$record->pid => $record], false, $reap);
        $reactor->rejectClearCount = 1;
        expect($owner->cancel(...))->toThrow(RuntimeException::class)
            ->and($reactor->fireNextTimer())->toBeTrue()
            ->and($reaps)->toBe([])
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $owner->cancel();
        expect($loop->diagnostics()->timersActive)->toBe(0);
        $owner->begin([$record->pid => $record], true, $reap);
        expect($reactor->fireNextTimer())->toBeTrue()
            ->and($reaps)->toBe([true]);
    } finally {
        $owner->cancel();
    }
});
