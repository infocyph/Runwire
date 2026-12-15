<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\AdaptiveProtocolPolicy;

use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;

require_once __DIR__ . '/Support/Http2TestSupport.php';

it('serves a basic HTTP/2 exchange through the version-neutral transport contract', function (): void {
    runwireOwnedHttp2ConnectionTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase01(): void
{
    $seen = [];
    [$wire] = runwireH2Exchange(
        runwireH2ClientPrelude() . runwireH2Headers(1, '/hello'),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$seen): void {
            $seen = [
                $request->method,
                $request->target,
                $request->headers->first('host'),
                $request->version->value,
            ];
            $request->body->onEnd(static function () use ($writer): void {
                $writer->end('hello-h2');
            });
        },
    );

    $decoder = new Decoder();
    $headers = null;
    $data = '';
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->knownType() === FrameType::HEADERS) {
            $headers = $decoder->decode($frame->payload);
        }
        if ($frame->knownType() === FrameType::DATA) {
            $data .= $frame->payload;
        }
    }

    expect($seen)->toBe(['GET', '/hello', 'example.test', '2'])
        ->and($headers)->toContain([':status', '200'])
        ->and($data)->toBe('hello-h2');
}

it('keeps sibling streams independent when one stream exhausts its send window', function (): void {
    runwireOwnedHttp2ConnectionTestCase02();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase02(): void
{
    $settings = [\Infocyph\Runwire\Http\Http2\PeerSettings::INITIAL_WINDOW_SIZE => 5];
    [$wire] = runwireH2Exchange(
        runwireH2ClientPrelude($settings)
            . runwireH2Headers(1, '/slow')
            . runwireH2Headers(3, '/fast'),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $writer->end($request->target === '/slow' ? '1234567890' : 'abcdefghij');
        },
    );

    $payloads = [1 => '', 3 => ''];
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->knownType() === FrameType::DATA && isset($payloads[$frame->streamId])) {
            $payloads[$frame->streamId] .= $frame->payload;
        }
    }

    expect($payloads[1])->toBe('12345')->and($payloads[3])->toBe('abcde');
}

it('replenishes request flow-control credit only after body consumption', function (): void {
    runwireOwnedHttp2ConnectionTestCase03();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase03(): void
{
    $block = (new Encoder())->encode([
        [':method', 'POST'],
        [':scheme', 'https'],
        [':authority', 'example.test'],
        [':path', '/body'],
        ['content-length', '32000'],
    ]);
    $wire = runwireH2ClientPrelude()
        . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $block))
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0, 1, str_repeat('x', 16_000)))
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, str_repeat('y', 16_000)));

    $seen = 0;
    [$response] = runwireH2Exchange($wire, static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$seen): void {
        $request->body->onData(static function ($body) use (&$seen): void {
            $seen += strlen($body->read());
        });
        $request->body->onEnd(static function () use ($writer): void {
            $writer->end('ok');
        });
    });

    $updates = [];
    foreach (runwireH2Frames($response) as $frame) {
        if ($frame->knownType() === FrameType::WINDOW_UPDATE) {
            $updates[] = $frame->streamId;
        }
    }

    expect($seen)->toBe(32_000)->and($updates)->toContain(0)->and($updates)->toContain(1);
}

it('honors fragmented transport input while retaining protocol state', function (): void {
    runwireOwnedHttp2ConnectionTestCase04();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase04(): void
{
    [$server, $client] = runwireHttp2ConnectionTestSocketPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server, new ConnectionLimits(
        readChunkBytes: 1,
        maxReadBytesPerTick: 32,
        receiveLowWatermarkBytes: 64,
        receiveHighWatermarkBytes: 128,
        maxReceiveBufferBytes: 256,
        sendLowWatermarkBytes: 64,
        sendHighWatermarkBytes: 128,
        maxSendBufferBytes: 65_536,
        maxWriteBytesPerTick: 64,
    ));
    $seen = false;
    new Http2Connection($loop, $connection, new Http2Limits(), static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$seen): void {
        $seen = $request->target === '/fragmented';
        $request->body->onEnd(static function () use ($writer): void {
            $writer->end('ok');
        });
    });

    fwrite($client, runwireH2ClientPrelude() . runwireH2Headers(1, '/fragmented'));
    $loop->delay(0.8, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();
    fclose($client);

    expect($seen)->toBeTrue();
}


it('does not expose unexpected callback exception text in HTTP/2 GOAWAY debug data', function (): void {
    runwireOwnedHttp2ConnectionTestCase05();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase05(): void
{
    $secret = 'tenant-secret-' . bin2hex(random_bytes(4));
    $headers = (new Encoder())->encode([
        [':method', 'POST'],
        [':scheme', 'https'],
        [':authority', 'example.test'],
        [':path', '/callback-failure'],
    ]);
    $wire = runwireH2ClientPrelude()
        . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $headers))
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, 'x'));

    [$response] = runwireH2Exchange($wire, static function (HttpRequest $request) use ($secret): void {
        $request->body->onData(static function () use ($secret): void {
            throw new RuntimeException($secret);
        });
    });

    $debug = '';
    foreach (runwireH2Frames($response) as $frame) {
        if ($frame->knownType() === FrameType::GOAWAY) {
            $debug .= substr($frame->payload, 8);
        }
    }

    expect($debug)->not->toContain($secret);
}


it('ends an empty implicit response on HEADERS without an empty DATA frame', function (): void {
    runwireOwnedHttp2ConnectionTestCase06();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase06(): void
{
    [$wire] = runwireH2Exchange(
        runwireH2ClientPrelude() . runwireH2Headers(1, '/empty'),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->target)->toBe('/empty');
            $writer->end();
        },
    );

    $responseHeaders = [];
    $dataFrames = [];
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->streamId !== 1) {
            continue;
        }
        if ($frame->knownType() === FrameType::HEADERS) {
            $responseHeaders[] = $frame;
        }
        if ($frame->knownType() === FrameType::DATA) {
            $dataFrames[] = $frame;
        }
    }

    expect($responseHeaders)->toHaveCount(1)
        ->and($responseHeaders[0]->hasFlag(0x4))->toBeTrue()
        ->and($responseHeaders[0]->hasFlag(0x1))->toBeTrue()
        ->and($dataFrames)->toBe([]);
}

it('keeps the 1 KiB response path correct outside the tiny one-shot budget', function (): void {
    runwireOwnedHttp2ConnectionTestCase07();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase07(): void
{
    $body = str_repeat('x', 1_024);
    [$wire] = runwireH2Exchange(
        runwireH2ClientPrelude() . runwireH2Headers(1, '/one-kib'),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($body): void {
            expect($request->target)->toBe('/one-kib');
            $writer->end($body);
        },
    );

    $decoded = '';
    $ended = false;
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->streamId !== 1 || $frame->knownType() !== FrameType::DATA) {
            continue;
        }
        $decoded .= $frame->payload;
        $ended = $ended || $frame->hasFlag(0x1);
    }

    expect($decoded)->toBe($body)
        ->and($ended)->toBeTrue();
}


it('rotates gracefully when the HTTP2 stream churn ceiling is reached', function (): void {
    runwireOwnedHttp2ConnectionTestCase08();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase08(): void
{
    $handled = [];
    [$wire] = runwireH2Exchange(
        runwireH2ClientPrelude()
            . runwireH2Headers(1, '/one')
            . runwireH2Headers(3, '/two')
            . runwireH2Headers(5, '/beyond'),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$handled): void {
            $handled[] = $request->target;
            $writer->end('ok');
        },
        new Http2Limits(maxStreamsPerConnection: 2),
    );

    $goAway = [];
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->knownType() !== FrameType::GOAWAY) {
            continue;
        }

        /** @var array{last: int, error: int}|false $decoded */
        $decoded = unpack('Nlast/Nerror', substr($frame->payload, 0, 8));
        \PHPUnit\Framework\Assert::assertIsArray($decoded);
        $goAway[] = [
            'last' => $decoded['last'] & 0x7FFF_FFFF,
            'error' => $decoded['error'],
        ];
    }

    expect($handled)->toBe(['/one', '/two'])
        ->and($goAway)->not->toBe([])
        ->and($goAway[0])->toBe([
            'last' => 3,
            'error' => ErrorCode::NO_ERROR->value,
        ]);
}


it('feeds sustained H2 multiplex load into the adaptive response strategy', function (): void {
    runwireOwnedHttp2ConnectionTestCase09();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase09(): void
{
    $wire = runwireH2ClientPrelude();
    for ($index = 0; $index < 32; ++$index) {
        $wire .= runwireH2Headers(($index * 2) + 1, '/adaptive-' . $index, false);
    }

    $writers = [];
    [$response, $http2] = runwireH2Exchange(
        $wire,
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$writers): void {
            expect($request->version->value)->toBe('2');
            $writers[] = $writer;
            if (count($writers) !== 32) {
                return;
            }

            foreach (array_slice($writers, 0, 3) as $candidate) {
                $candidate->end('ok');
            }
        },
        new Http2Limits(adaptive: new AdaptiveProtocolPolicy(lowWatermarkBasisPoints: 1_000, highWatermarkBasisPoints: 3_000)),
    );

    $property = new ReflectionProperty(Http2Connection::class, 'output');
    $scheduler = $property->getValue($http2);
    \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Http\Http2\Internal\ResponseScheduler::class, $scheduler);

    $ended = 0;
    foreach (runwireH2Frames($response) as $frame) {
        if ($frame->knownType() === FrameType::DATA && $frame->hasFlag(0x1)) {
            ++$ended;
        }
    }

    expect($scheduler->adaptiveState()->value)->toBe('throughput')
        ->and($http2->activeStreams())->toBe(32)
        ->and($ended)->toBe(3);
}


it('finishes accepted fragmented HTTP2 headers across drain and refuses later streams', function (): void {
    runwireOwnedHttp2ConnectionTestCase10();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase10(): void
{
    [$server, $client] = runwireHttp2ConnectionTestSocketPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $requests = [];
    $http2 = new Http2Connection($loop, $connection, new Http2Limits(), static function (HttpRequest $request, ResponseWriterInterface $writer) use ($loop, &$requests): void {
        $requests[] = $request->target;
        $loop->delay(0.02, static function () use ($writer): void {
    $writer->end('accepted-h2');
});
    });
    $block = (new Encoder())->encode([
        [':method', 'GET'], [':scheme', 'https'], [':authority', 'example.test'], [':path', '/first'],
    ]);

    try {
        fwrite($client, runwireH2ClientPrelude() . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x1, 1, substr($block, 0, 1))));
        $loop->delay(0.01, static function () use ($http2): void {
    $http2->drain();
});
        $loop->delay(0.02, static function () use ($client, $block): void {
            fwrite($client, FrameWriter::encode(new Frame(FrameType::CONTINUATION->value, 0x4, 1, substr($block, 1))) . runwireH2Headers(3, '/later'));
        });
        $loop->delay(0.08, static function () use ($loop): void {
    $loop->stop();
});
        $loop->run();
        stream_set_blocking($client, false);
        $wire = stream_get_contents($client);
        if ($wire === false) {
            throw new \RuntimeException('Unable to read the independent HTTP/2 test response.');
        }
        $frames = runwireH2Frames($wire);
        $data = '';
        $boundary = null;
        $refused = null;
        foreach ($frames as $frame) {
            if ($frame->knownType() === FrameType::DATA) {
                $data .= $frame->payload;
            }
            if ($frame->knownType() === FrameType::GOAWAY) {
                $boundary = runwireH2ConnectionInteger(substr($frame->payload, 0, 4));
            }
            if ($frame->knownType() === FrameType::RST_STREAM && $frame->streamId === 3) {
                $refused = runwireH2ConnectionInteger($frame->payload);
            }
        }

        expect($data)->toBe('accepted-h2')
            ->and($requests)->toBe(['/first'])
            ->and($boundary)->toBe(1)
            ->and($refused)->toBe(ErrorCode::REFUSED_STREAM->value);
    } finally {
        fclose($client);
    }
}

/**
 * @return array{resource, resource}
 * @throws \RuntimeException
 */
function runwireHttp2ConnectionTestSocketPair(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false || !isset($pair[0], $pair[1])) {
        throw new \RuntimeException('Unable to create a complete test socket pair.');
    }

    return [$pair[0], $pair[1]];
}

/**
 *
 * @throws \PHPUnit\Framework\Exception
  * @throws \PHPUnit\Framework\ExpectationFailedException
 */
function runwireH2ConnectionInteger(string $payload): int
{
    $decoded = unpack('Nvalue', $payload);
    \PHPUnit\Framework\Assert::assertIsArray($decoded);
    \PHPUnit\Framework\Assert::assertIsInt($decoded['value']);

    return $decoded['value'];
}

it('continues budget-limited HTTP/2 output without waiting for a new peer event', function (): void {
    $large = str_repeat('a', 32_769);
    $small = str_repeat('b', 16_384);
    [$wire] = runwireH2Exchange(
        runwireH2ClientPrelude() . runwireH2Headers(1, '/large') . runwireH2Headers(3, '/small'),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($large, $small): void {
            $writer->end($request->target === '/large' ? $large : $small);
        },
        new Http2Limits(maxFramesPerFlush: 1),
    );
    $payloads = [1 => '', 3 => ''];
    $completed = [];
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->knownType() !== FrameType::DATA || !isset($payloads[$frame->streamId])) {
            continue;
        }
        $payloads[$frame->streamId] .= $frame->payload;
        if ($frame->hasFlag(0x1)) {
            $completed[] = $frame->streamId;
        }
    }
    expect($payloads)->toBe([1 => $large, 3 => $small])
        ->and($completed)->toBe([3, 1]);
});

it('stops budget-limited DATA delivery when peer flow credit is exhausted', function (): void {
    $settings = [\Infocyph\Runwire\Http\Http2\PeerSettings::INITIAL_WINDOW_SIZE => 5];
    [$wire] = runwireH2Exchange(
        runwireH2ClientPrelude($settings) . runwireH2Headers(1),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            unset($request);
            $writer->end('1234567890');
        },
        new Http2Limits(maxFramesPerFlush: 1),
    );
    $data = '';
    $ended = false;
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->knownType() === FrameType::DATA && $frame->streamId === 1) {
            $data .= $frame->payload;
            $ended = $ended || $frame->hasFlag(0x1);
        }
    }
    expect($data)->toBe('12345')->and($ended)->toBeFalse();
});

it('retires the idle deadline when an asynchronously ended HTTP/2 response closes its stream', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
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
        \PHPUnit\Framework\Assert::assertInstanceOf(ResponseWriterInterface::class, $response);
        expect($response->start()->accepted())->toBeTrue()
            ->and($response->end('ok')->accepted())->toBeTrue()
            ->and($http->activeStreams())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $connection->abort();
        fclose($client);
    }
});
