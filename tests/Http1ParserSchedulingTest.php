<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Http1\Http1Connection;
use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use PHPUnit\Framework\Assert;

it('retains one HTTP parser continuation when native readiness arrives before deferred dispatch', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    Assert::assertCount(2, $pair);
    [$server, $client] = $pair;
    $connection = new Connection($loop, $server);
    $calls = 0;

    try {
        new Http1Connection($loop, $connection, new Http1Limits(maxParserStepsPerTick: 1), static function () use (&$calls): void {
            ++$calls;
        });
        fwrite($client, "GET /first HTTP/1.1\r\n");
        expect($reactor->fireReadable($server))->toBeTrue()
            ->and($loop->diagnostics()->deferredBacklog)->toBe(1);
        fwrite($client, "Host: x\r\n\r\n");
        expect($reactor->fireReadable($server))->toBeTrue()
            ->and($loop->diagnostics()->deferredBacklog)->toBe(1)
            ->and($calls)->toBe(0);
        $connection->abort();
        expect($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $connection->abort();
        fclose($client);
    }
});

it('services a sibling connection before a bounded pipeline finishes and preserves response order', function (): void {
    $loop = new SelectLoop();
    $loop->configureTickBudgets(deferred: 1);
    $pipeline = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $sibling = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pipeline);
    Assert::assertIsArray($sibling);
    Assert::assertCount(2, $pipeline);
    Assert::assertCount(2, $sibling);
    [$server, $client] = $pipeline;
    [$otherServer, $otherClient] = $sibling;
    $connection = new Connection($loop, $server);
    $other = new Connection($loop, $otherServer);
    $seen = [];
    $siblingAt = null;
    $wire = '';
    for ($i = 0; $i < 32; ++$i) {
        $wire .= "GET /{$i} HTTP/1.1\r\nHost: x\r\n\r\n";
    }

    try {
        new Http1Connection($loop, $connection, new Http1Limits(maxKeepAliveRequests: 32, maxParserStepsPerTick: 1), static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$seen): void {
            $seen[] = $request->target;
            $writer->end($request->target);
        });
        new Http1Connection($loop, $other, new Http1Limits(), static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$seen, &$siblingAt): void {
            $siblingAt = count($seen);
            $writer->end($request->target);
        });
        fwrite($client, $wire);
        fwrite($otherClient, "GET /sibling HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        $watchdog = $loop->delay(2.0, $loop->stop(...));
        $loop->run();
        $loop->cancel($watchdog);
        stream_set_blocking($client, false);
        stream_set_blocking($otherClient, false);
        $response = stream_get_contents($client);
        $otherResponse = stream_get_contents($otherClient);
        Assert::assertIsString($response);
        Assert::assertIsString($otherResponse);
        Assert::assertIsInt($siblingAt);
        expect($siblingAt)->toBeLessThan(32)
            ->and($seen)->toBe(array_map(static fn (int $index): string => '/' . $index, range(0, 31)))
            ->and(substr_count($response, 'HTTP/1.1 200 OK'))->toBe(32)
            ->and($response)->toEndWith("\r\n\r\n/31")
            ->and($otherResponse)->toEndWith("\r\n\r\n/sibling");
    } finally {
        $connection->abort();
        $other->abort();
        fclose($client);
        fclose($otherClient);
    }

    expect($loop->diagnostics()->deferredBacklog)->toBe(0);
});
