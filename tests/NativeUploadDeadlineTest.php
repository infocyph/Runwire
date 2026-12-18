<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Http1\Http1Connection;
use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Http\RequestBodyInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Support/Http2TestSupport.php';

it('bounds native upload lifetime even while application data continues arriving', function (bool $h2): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    Assert::assertCount(2, $pair);
    [$server, $client] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $received = 0;
    $cancelled = false;
    $handler = static function (HttpRequest $request) use (&$received, &$cancelled, $loop): void {
        Assert::assertInstanceOf(StreamingRequestBody::class, $request->body);
        $request->body->onData(static function (RequestBodyInterface $body) use (&$received): void {
            $received += strlen($body->read());
        });
        $request->body->onCancel(static function () use (&$cancelled, $loop): void {
            $cancelled = true;
            $loop->stop();
        });
    };
    $http = $h2
        ? new Http2Connection($loop, $connection, new Http2Limits(), $handler)
        : new Http1Connection($loop, $connection, new Http1Limits(), $handler);
    $http->configureUploadDeadline(new RequestExecutionPolicy(maxExecutionSeconds: 0.2));
    $headers = $h2
        ? runwireH2ClientPrelude() . FrameWriter::encode(new Frame(FrameType::SETTINGS->value, 0x1, 0)) . runwireH2Headers(1, '/upload', false)
        : "POST /upload HTTP/1.1\r\nHost: example.test\r\nContent-Length: 100\r\n\r\n";
    $chunk = $h2 ? FrameWriter::encode(new Frame(FrameType::DATA->value, 0, 1, 'x')) : 'x';

    try {
        fwrite($client, $headers . $chunk);
        $sender = $loop->repeat(0.02, static function () use ($client, $chunk): void {
            fwrite($client, $chunk);
        });
        $watchdog = $loop->delay(1.0, $loop->stop(...));
        $loop->run();
        $loop->cancel($sender);
        $loop->cancel($watchdog);
        expect($cancelled)->toBeTrue()
            ->and($received)->toBeGreaterThan(0)->toBeLessThan(100);
        if ($http instanceof Http2Connection) {
            expect($http->activeStreams())->toBe(0);
        } else {
            stream_set_blocking($client, false);
            expect(stream_get_contents($client))->toContain('408');
        }
    } finally {
        $connection->abort();
        fclose($client);
    }
})->with(['HTTP/1' => [false], 'HTTP/2' => [true]]);
