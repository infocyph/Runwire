<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http2ConnectedExchange;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use RuntimeException;
use Throwable;


it('reclaims an idle H2 request socket and cancellation observer on explicit host cancellation', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    expect($pair)->toHaveCount(2);
    [$outbound, $silentPeer] = $pair;
    $loop = new SelectLoop();
    $source = new CancellationSource();
    $connection = new Connection($loop, $outbound, negotiatedProtocol: 'h2', encrypted: true);
    $calls = 0;
    $error = null;
    $exchange = new Http2ConnectedExchange(
        $loop,
        $connection,
        new ClientRequest('GET', 'https://localhost/wait', cancellation: $source->token()),
        static function (): void {},
        static function (): void {},
        static function (?Connection $returned, ?Throwable $failure) use (&$calls, &$error, $loop): void {
            expect($returned)->toBeNull();
            ++$calls;
            $error = $failure;
            $loop->stop();
        },
    );
    $cancel = $loop->delay(0.02, static function () use ($source): void {
        $source->cancel(CancellationReason::HOST_CANCELLED);
    });
    try {
        $exchange->start();
        $loop->run();
        $exchange->close();
        \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $error);
        expect($calls)->toBe(1)
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($connection->isPoolIdleSafe())->toBeFalse();
    } finally {
        $loop->cancel($cancel);
        $exchange->close();
        $connection->abort();
        $source->dispose();
        fclose($silentPeer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('enforces a monotonic response deadline against a silent H2 peer without orphaned watchers', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    expect($pair)->toHaveCount(2);
    [$outbound, $silentPeer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $outbound, negotiatedProtocol: 'h2', encrypted: true);
    $calls = 0;
    $error = null;
    $exchange = new Http2ConnectedExchange(
        $loop,
        $connection,
        new ClientRequest(
            'GET',
            'https://localhost/silent',
            deadline: RequestDeadline::afterSeconds(0.03, hrtime(true)),
        ),
        static function (): void {},
        static function (): void {},
        static function (?Connection $returned, ?Throwable $failure) use (&$calls, &$error, $loop): void {
            expect($returned)->toBeNull();
            ++$calls;
            $error = $failure;
            $loop->stop();
        },
    );
    try {
        $exchange->start();
        $loop->run();
        \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
        expect($calls)->toBe(1)
            ->and($error->getMessage())->toContain('deadline expired');
    } finally {
        $exchange->close();
        $connection->abort();
        fclose($silentPeer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('settles one-shot H2 once despite transient or persistent deadline retirement rejection', function (bool $persistent, bool $cancelled): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    $source = new CancellationSource();
    $results = [];
    $exchange = new Http2ConnectedExchange(
        $loop, $connection,
        new ClientRequest('GET', 'https://example.test/', cancellation: $source->token()),
        static function (): void {},
        static function (): void {},
        static function (?Connection $returned, ?Throwable $error) use (&$results): void {
            $results[] = [$returned, $error];
        },
    );

    try {
        $exchange->start();
        $settings = FrameWriter::encode(FrameWriter::settings());
        expect(fwrite($peer, $settings))->toBe(strlen($settings))
            ->and($reactor->fireReadable($socket))->toBeTrue();
        $reactor->rejectClearCount = $persistent ? 2 : 1;
        if ($cancelled) {
            expect($source->cancel(CancellationReason::HOST_CANCELLED))->toBeTrue();
        } else {
            $head = (new Encoder())->encode([[':status', '204']]);
            $wire = FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x5, 1, $head));
            expect(fwrite($peer, $wire))->toBe(strlen($wire))
                ->and($reactor->fireReadable($socket))->toBeTrue();
        }
        expect($results)->toHaveCount(1)
            ->and($results[0][0])->toBeNull()
            ->and($results[0][1])->toBeInstanceOf($cancelled ? CancelledException::class : RuntimeException::class)
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe($persistent ? 1 : 0);
        $exchange->close();
        expect($results)->toHaveCount(1)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $reactor->rejectClearCount = 0;
        $exchange->close();
        $connection->abort();
        $source->dispose();
        fclose($peer);
    }
})->with([[false, false], [false, true], [true, false], [true, true]]);

it('coalesces one-shot H2 read continuations and retires the exact handle before completing', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    $calls = 0;
    $exchange = new Http2ConnectedExchange(
        $loop, $connection, new ClientRequest('GET', 'https://example.test/'),
        static function (): void {},
        static function (): void {},
        static function () use (&$calls): void { ++$calls; },
    );

    try {
        $exchange->start();
        $extension = FrameWriter::encode(new Frame(0xfa, 0, 0));
        $wire = FrameWriter::encode(FrameWriter::settings()) . str_repeat($extension, 257);
        expect(fwrite($peer, $wire))->toBe(strlen($wire))
            ->and($reactor->fireReadable($socket))->toBeTrue()
            ->and($loop->diagnostics()->deferredBacklog)->toBe(1);
        expect(fwrite($peer, $extension))->toBe(strlen($extension))
            ->and($reactor->fireReadable($socket))->toBeTrue()
            ->and($loop->diagnostics()->deferredBacklog)->toBe(1);
        $exchange->close();
        expect($calls)->toBe(1)
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $exchange->close();
        $connection->abort();
        fclose($peer);
    }
});
