<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\NativeHttpConnection;
use Infocyph\Runwire\Http\RequestBodyInterface;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Support/Http2TestSupport.php';

it('reports HTTP/1 upload pressure separately from HTTP/2 flow blocked output', function (bool $h2): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    Assert::assertCount(2, $pair);
    [$server, $client] = $pair;
    $connection = new Connection($loop, $server, negotiatedProtocol: $h2 ? 'h2' : null);
    $body = null;

    try {
        $session = NativeHttpConnection::attach(
            $loop,
            $connection,
            static function (HttpRequest $request, ResponseWriterInterface $writer) use ($h2, &$body): void {
                expect($request->target)->toBe('/pressure');
                $body = $request->body;
                if ($h2) {
                    expect($writer->start()->accepted())->toBeTrue()
                        ->and($writer->write('hello')->accepted())->toBeTrue();
                }
            },
            new Http1Limits(bodyLowWatermarkBytes: 1, bodyHighWatermarkBytes: 4, maxPendingBodyBytes: 16),
        );
        Assert::assertInstanceOf(NativeHttpConnection::class, $session);
        $wire = $h2
            ? runwireH2ClientPrelude([4 => 0]) . FrameWriter::encode(new Frame(FrameType::SETTINGS->value, 0x1, 0)) . runwireH2Headers(1, '/pressure', false)
            : "POST /pressure HTTP/1.1\r\nHost: x\r\nContent-Length: 8\r\n\r\nabcd";
        fwrite($client, $wire);
        expect($reactor->fireReadable($server))->toBeTrue();
        $snapshot = NativeHttpConnection::pressureSummary([1 => $session], [1 => $connection]);
        expect($snapshot['http1']['connections'])->toBe($h2 ? 0 : 1)
            ->and($snapshot['http2']['connections'])->toBe($h2 ? 1 : 0)
            ->and($snapshot['http1']['request_body_bytes'])->toBe($h2 ? 0 : 4)
            ->and($snapshot['http1']['pressured_request_bodies'])->toBe($h2 ? 0 : 1)
            ->and($snapshot['http1'])->not->toHaveKey('flow_blocked_streams')
            ->and($snapshot['http2']['response_stream_bytes'])->toBe($h2 ? 5 : 0)
            ->and($snapshot['http2']['flow_blocked_streams'])->toBe($h2 ? 1 : 0);

        if ($h2) {
            fwrite($client, FrameWriter::encode(FrameWriter::windowUpdate(1, 5)));
            expect($reactor->fireReadable($server))->toBeTrue();
        } else {
            Assert::assertInstanceOf(RequestBodyInterface::class, $body);
            expect($body->read(4))->toBe('abcd');
        }
        $relieved = NativeHttpConnection::pressureSummary([1 => $session], [1 => $connection]);
        expect($relieved['http1']['request_body_bytes'])->toBe(0)
            ->and($relieved['http1']['pressured_request_bodies'])->toBe(0)
            ->and($relieved['http2']['response_stream_bytes'])->toBe(0)
            ->and($relieved['http2']['flow_blocked_streams'])->toBe(0);
        $connection->abort();
        expect(NativeHttpConnection::pressureSummary([1 => $session], [1 => $connection]))
            ->toBe(NativeHttpConnection::pressureSummary([], []));
    } finally {
        $connection->abort();
        fclose($client);
    }
})->with([false, true]);
