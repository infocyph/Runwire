<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Support/Http2TestSupport.php';

it('preserves the upload idle deadline when DATA delivers no application bytes', function (string $payload, int $flags): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    Assert::assertCount(2, $pair);
    [$server, $client] = $pair;
    $connection = new Connection($loop, $server);

    try {
        $http = new Http2Connection($loop, $connection, new Http2Limits(), static function (): void {});
        fwrite($client, runwireH2ClientPrelude() . FrameWriter::encode(new Frame(FrameType::SETTINGS->value, 0x1, 0)) . runwireH2Headers(1, '/upload', false));
        expect($reactor->fireReadable($server))->toBeTrue()
            ->and($http->activeStreams())->toBe(1);

        // The fake native reactor fires timers in registration order. A
        // deadline incorrectly renewed by empty DATA moves behind the marker.
        $marker = false;
        $sentinel = $loop->delay(120.0, static function () use (&$marker): void {
            $marker = true;
        });
        fwrite($client, FrameWriter::encode(new Frame(FrameType::DATA->value, $flags, 1, $payload)));
        expect($reactor->fireReadable($server))->toBeTrue()
            ->and($http->activeStreams())->toBe(1);
        expect($reactor->fireNextTimer())->toBeTrue()
            ->and($marker)->toBeFalse()
            ->and($http->activeStreams())->toBe(0);
        $loop->cancel($sentinel);
    } finally {
        $connection->abort();
        fclose($client);
    }

    expect($loop->diagnostics()->timersActive)->toBe(0);
})->with([
    'empty data' => ['', 0],
    'padding only' => ["\x02\x00\x00", 0x8],
]);

it('retires the idle deadline when an asynchronously ended HTTP/2 response closes its stream', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    Assert::assertCount(2, $pair);
    [$server, $client] = $pair;
    $connection = new Connection($loop, $server);
    $response = null;

    try {
        $http = new Http2Connection($loop, $connection, new Http2Limits(), static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$response): void {
            expect($request->target)->toBe('/async');
            $response = $writer;
        });
        fwrite($client, runwireH2ClientPrelude() . FrameWriter::encode(new Frame(FrameType::SETTINGS->value, 0x1, 0)) . runwireH2Headers(1, '/async'));
        expect($reactor->fireReadable($server))->toBeTrue()
            ->and($http->activeStreams())->toBe(1);
        Assert::assertInstanceOf(ResponseWriterInterface::class, $response);
        expect($response->start()->accepted())->toBeTrue()
            ->and($response->end('ok')->accepted())->toBeTrue()
            ->and($http->activeStreams())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $connection->abort();
        fclose($client);
    }
});

it('fails closed when the mandatory graceful drain deadline cannot be registered', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    Assert::assertCount(2, $pair);
    [$server, $client] = $pair;
    $connection = new Connection($loop, $server);

    try {
        $http = new Http2Connection($loop, $connection, new Http2Limits(), static function (): void {});
        fwrite($client, runwireH2ClientPrelude() . FrameWriter::encode(new Frame(FrameType::SETTINGS->value, 0x1, 0)) . runwireH2Headers(1, '/active'));
        expect($reactor->fireReadable($server))->toBeTrue()
            ->and($http->activeStreams())->toBe(1);
        $reactor->rejectNextAfter = true;
        expect($http->drain(...))->toThrow(\RuntimeException::class, 'Injected host timer rejection')
            ->and($connection->state())->toBe(\Infocyph\Runwire\Network\Enum\ConnectionState::CLOSED)
            ->and($http->activeStreams())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $connection->abort();
        fclose($client);
    }
});

it('renews the HTTP/2 idle deadline only when response credit enables DATA progress', function (bool $queued): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    Assert::assertCount(2, $pair);
    [$server, $client] = $pair;
    $connection = new Connection($loop, $server);

    try {
        $http = new Http2Connection($loop, $connection, new Http2Limits(), static function (HttpRequest $request, ResponseWriterInterface $writer) use ($queued): void {
            expect($request->target)->toBe('/credit');
            if ($queued) {
                expect($writer->start()->accepted())->toBeTrue()
                    ->and($writer->write('hello')->accepted())->toBeTrue();
            }
        });
        fwrite($client, runwireH2ClientPrelude([4 => 0]) . FrameWriter::encode(new Frame(FrameType::SETTINGS->value, 0x1, 0)) . runwireH2Headers(1, '/credit', false));
        expect($reactor->fireReadable($server))->toBeTrue()
            ->and($http->activeStreams())->toBe(1);

        $marker = false;
        $sentinel = $loop->delay(120.0, static function () use (&$marker): void {
            $marker = true;
        });
        fwrite($client, FrameWriter::encode(FrameWriter::windowUpdate(1, 5)));
        expect($reactor->fireReadable($server))->toBeTrue()
            ->and($reactor->fireNextTimer())->toBeTrue()
            ->and($marker)->toBe($queued)
            ->and($http->activeStreams())->toBe($queued ? 1 : 0);
        if (!$queued) {
            $loop->cancel($sentinel);
        }
    } finally {
        $connection->abort();
        fclose($client);
    }

    expect($loop->diagnostics()->timersActive)->toBe(0);
})->with([false, true]);
