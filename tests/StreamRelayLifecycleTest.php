<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\StreamRelay;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;


it('cancels both relay directions exactly once without leaked cancellation subscriptions', function (): void {
    $leftPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $rightPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($leftPair);
    \PHPUnit\Framework\Assert::assertIsArray($rightPair);
    expect($leftPair)->toHaveCount(2)->toHaveCount(2);
    [$leftSocket, $leftPeer] = $leftPair;
    [$rightSocket, $rightPeer] = $rightPair;
    $loop = new SelectLoop();
    $source = new CancellationSource();
    $left = new Connection($loop, $leftSocket);
    $right = new Connection($loop, $rightSocket);
    $relay = new StreamRelay($loop, $left, $right, cancellation: $source->token());

    try {
        $relay->start();
        expect($source->token()->subscriptionCount())->toBe(1)
            ->and($relay->isClosed())->toBeFalse();
        $source->cancel(CancellationReason::HOST_CANCELLED);
        $relay->close();
        expect($relay->isClosed())->toBeTrue()
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $source->dispose();
        $relay->close();
        fclose($leftPeer);
        fclose($rightPeer);
    }
});

it('aborts a relay on its monotonic deadline without leaving reactor timers', function (): void {
    $leftPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $rightPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($leftPair);
    \PHPUnit\Framework\Assert::assertIsArray($rightPair);
    expect($leftPair)->toHaveCount(2)->toHaveCount(2);
    [$leftSocket, $leftPeer] = $leftPair;
    [$rightSocket, $rightPeer] = $rightPair;
    $loop = new SelectLoop();
    $left = new Connection($loop, $leftSocket);
    $right = new Connection($loop, $rightSocket);
    $relay = new StreamRelay(
        $loop,
        $left,
        $right,
        deadline: RequestDeadline::afterSeconds(0.03, hrtime(true)),
    );
    $right->onClose(static function () use ($loop): void {
        $loop->stop();
    });
    $watchdog = $loop->delay(0.5, static function () use ($loop): void {
        $loop->stop();
    });

    try {
        $relay->start();
        $loop->run();
        expect($relay->isClosed())->toBeTrue();
    } finally {
        $relay->close();
        $loop->cancel($watchdog);
        fclose($leftPeer);
        fclose($rightPeer);
    }

    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('retires both relay endpoints when native deadline cancellation fails and retries the retained timer', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $leftPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $rightPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($leftPair);
    \PHPUnit\Framework\Assert::assertIsArray($rightPair);
    [$leftSocket, $leftPeer] = $leftPair;
    [$rightSocket, $rightPeer] = $rightPair;
    $left = new Connection($loop, $leftSocket);
    $right = new Connection($loop, $rightSocket);
    $relay = new StreamRelay($loop, $left, $right, deadline: RequestDeadline::afterSeconds(30.0, hrtime(true)));
    $closed = \Infocyph\Runwire\Network\Enum\ConnectionState::CLOSED;

    try {
        $relay->start();
        $reactor->rejectClearCount = 1;
        expect($relay->close(...))->toThrow(\RuntimeException::class)
            ->and($relay->isClosed())->toBeTrue()
            ->and($left->state())->toBe($closed)
            ->and($right->state())->toBe($closed)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $relay->close();
        expect($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $reactor->rejectClearCount = 0;
        $relay->close();
        fclose($leftPeer);
        fclose($rightPeer);
    }
});

it('aborts both relay endpoints when initial lifecycle timer admission is rejected', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $leftPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $rightPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($leftPair);
    \PHPUnit\Framework\Assert::assertIsArray($rightPair);
    [$leftSocket, $leftPeer] = $leftPair;
    [$rightSocket, $rightPeer] = $rightPair;
    $left = new Connection($loop, $leftSocket);
    $right = new Connection($loop, $rightSocket);
    $relay = new StreamRelay($loop, $left, $right, deadline: RequestDeadline::afterSeconds(30.0, hrtime(true)));

    try {
        $reactor->rejectNextAfter = true;
        expect($relay->start(...))->toThrow(\RuntimeException::class, 'Injected host timer rejection.')
            ->and($relay->isClosed())->toBeTrue()
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $relay->close();
        fclose($leftPeer);
        fclose($rightPeer);
    }
});

it('owns at most one forwarding continuation per direction and revokes it on close', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $leftPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $rightPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($leftPair);
    \PHPUnit\Framework\Assert::assertIsArray($rightPair);
    [$leftSocket, $leftPeer] = $leftPair;
    [$rightSocket, $rightPeer] = $rightPair;
    $left = new Connection($loop, $leftSocket);
    $right = new Connection($loop, $rightSocket);
    $relay = new StreamRelay($loop, $left, $right, 1, 1);

    try {
        $relay->start();
        expect(fwrite($leftPeer, 'abcd'))->toBe(4);
        $queued = $reactor->readableCallback($leftSocket);
        \PHPUnit\Framework\Assert::assertInstanceOf(\Closure::class, $queued);
        $queued();
        $queued();
        expect($relay->transferredBytes()['toRight'])->toBe(1)
            ->and($loop->diagnostics()->deferredBacklog)->toBe(1);
        $relay->close();
        expect($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($left->callbacksOwnedBy($relay))->toBeFalse()
            ->and($right->callbacksOwnedBy($relay))->toBeFalse();
        $queued();
        expect($relay->transferredBytes()['toRight'])->toBe(1);
    } finally {
        $relay->close();
        fclose($leftPeer);
        fclose($rightPeer);
    }
});
