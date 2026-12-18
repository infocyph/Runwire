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

it('replenishes request flow-control credit only after body consumption', function (bool $padded): void {
    runwireOwnedHttp2ConnectionTestCase03($padded);
})->with([false, true]);

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase03(bool $padded): void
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
        . FrameWriter::encode(new Frame(FrameType::DATA->value, $padded ? 0x8 : 0, 1, $padded ? "\x02" . str_repeat('x', 16_000) . "\0\0" : str_repeat('x', 16_000)))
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


it('does not expose unexpected callback exception text in HTTP/2 GOAWAY debug data', function (bool $typed): void {
    runwireOwnedHttp2ConnectionTestCase05($typed);
})->with([false, true]);

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ConnectionTestCase05(bool $typed): void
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

    [$response] = runwireH2Exchange($wire, static function (HttpRequest $request) use ($secret, $typed): void {
        $request->body->onData(static function () use ($secret, $typed): void {
            throw $typed
                ? new \Infocyph\Runwire\Http\Http2\Internal\ConnectionError(ErrorCode::INTERNAL_ERROR, $secret)
                : new RuntimeException($secret);
        });
    });

    $debug = '';
    foreach (runwireH2Frames($response) as $frame) {
        if ($frame->knownType() === FrameType::GOAWAY) {
            $debug .= substr($frame->payload, 8);
        }
    }

    expect($debug)->toBe(ErrorCode::INTERNAL_ERROR->name)->not->toContain($secret);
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

it('emits provisional HTTP/2 headers without END_STREAM before the final response', function (): void {
    [$wire] = runwireH2Exchange(
        runwireH2ClientPrelude() . runwireH2Headers(1, '/hints'),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->target)->toBe('/hints');
            \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Http\InformationalResponseWriterInterface::class, $writer);
            expect($writer->informational(103, \Infocyph\Runwire\Http\Headers::fromArray(['link' => '</style.css>; rel=preload']))->accepted())->toBeTrue()
                ->and($writer->isStarted())->toBeFalse();
            expect(fn() => $writer->informational(101))->toThrow(RuntimeException::class);
            expect($writer->end('ok')->accepted())->toBeTrue();
        },
    );
    $decoder = new Decoder();
    $heads = [];
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->knownType() === FrameType::HEADERS) {
            $heads[] = $decoder->decode($frame->payload);
            expect($frame->hasFlag(0x1))->toBeFalse();
        }
    }
    expect($heads)->toBe([
        [[':status', '103'], ['link', '</style.css>; rel=preload']],
        [[':status', '200'], ['content-length', '2']],
    ]);
});

it('automatically acknowledges supported HTTP/2 upload expectations and rejects unsupported ones before dispatch', function (string $expectation, int $expected, int $expectedCalls): void {
    $encoder = new Encoder();
    $block = $encoder->encode([
        [':method', 'POST'],
        [':scheme', 'https'],
        [':authority', 'example.test'],
        [':path', '/upload'],
        ['expect', $expectation],
        ['content-length', '1'],
    ]);
    $calls = 0;
    $request = runwireH2ClientPrelude()
        . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $block))
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, 'x'));
    [$wire] = runwireH2Exchange($request, static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$calls): void {
        ++$calls;
        $request->body->onData(static function ($body): void {
            $body->read();
        });
        $request->body->onEnd(static function () use ($writer): void {
            $writer->end('ok');
        });
    });
    $decoder = new Decoder();
    $statuses = [];
    foreach (runwireH2Frames($wire) as $frame) {
        if ($frame->knownType() === FrameType::HEADERS) {
            foreach ($decoder->decode($frame->payload) as [$name, $value]) {
                if ($name === ':status') {
                    $statuses[] = $value;
                }
            }
        }
    }
    expect($statuses)->toBe($expected === 100 ? ['100', '200'] : ['417'])
        ->and($calls)->toBe($expectedCalls);
})->with([
    'continue' => ['100-Continue', 100, 1],
    'unsupported' => ['unsupported', 417, 0],
    'ambiguous' => ['100-continue, 100-continue', 417, 0],
]);

it('drains accepted HTTP/2 requests after peer GOAWAY and refuses later streams', function (): void {
    [$server, $client] = runwireHttp2ConnectionTestSocketPair();
    $loop = new SelectLoop();
    $connection = new Connection($loop, $server);
    $requests = [];
    try {
        new Http2Connection($loop, $connection, new Http2Limits(), static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$requests, $loop): void {
            $requests[] = $request->target;
            $loop->defer(static function () use ($writer): void {
                $writer->end('accepted');
            });
        });
        fwrite($client, runwireH2ClientPrelude()
            . runwireH2Headers(1, '/accepted')
            . FrameWriter::encode(FrameWriter::goAway(0, ErrorCode::NO_ERROR))
            . runwireH2Headers(3, '/refused'));
        $loop->delay(0.1, $loop->stop(...));
        $loop->run();
        stream_set_blocking($client, false);
        $wire = stream_get_contents($client);
        \PHPUnit\Framework\Assert::assertIsString($wire);
        $boundary = null;
        $refused = null;
        $body = '';
        foreach (runwireH2Frames($wire) as $frame) {
            if ($frame->knownType() === FrameType::GOAWAY) {
                $boundary = runwireH2ConnectionInteger(substr($frame->payload, 0, 4));
            }
            if ($frame->knownType() === FrameType::RST_STREAM && $frame->streamId === 3) {
                $refused = runwireH2ConnectionInteger($frame->payload);
            }
            if ($frame->knownType() === FrameType::DATA && $frame->streamId === 1) {
                $body .= $frame->payload;
            }
        }
        expect($requests)->toBe(['/accepted'])
            ->and($boundary)->toBe(1)
            ->and($refused)->toBe(ErrorCode::REFUSED_STREAM->value)
            ->and($body)->toBe('accepted');
    } finally {
        $connection->abort();
        fclose($client);
    }
});

it('advertises larger configured HTTP/2 receive capacity without changing the default window', function (): void {
    $limits = new Http2Limits(maxPendingBodyBytesPerStream: 131_072);
    $wire = runwireH2ClientPrelude() . runwireH2Headers(1, '/large-upload', false);
    for ($index = 0; $index < 5; ++$index) {
        $wire .= FrameWriter::encode(new Frame(FrameType::DATA->value, $index === 4 ? 0x1 : 0, 1, str_repeat('x', 16_000)));
    }
    $received = 0;
    [$response] = runwireH2Exchange($wire, static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$received): void {
        $request->body->onEnd(static function () use ($request, $writer, &$received): void {
            $received = strlen($request->body->read());
            $writer->end('ok');
        });
    }, $limits);
    $frames = runwireH2Frames($response);
    expect($frames)->not->toBeEmpty();
    $settings = new \Infocyph\Runwire\Http\Http2\PeerSettings();
    $settings->apply($frames[0]->payload);
    expect($settings->initialWindowSize)->toBe(131_072)
        ->and($frames[1]->knownType())->toBe(FrameType::WINDOW_UPDATE)
        ->and($frames[1]->streamId)->toBe(0)
        ->and($frames[1]->payload)->toBe(pack('N', 65_537))
        ->and($received)->toBe(80_000)
        ->and(new Http2Limits()->initialReceiveWindow())->toBe(65_535)
        ->and(new Http2Limits(maxPendingBodyBytesPerStream: 4_096, bodyLowWatermarkBytes: 1_024, bodyHighWatermarkBytes: 3_072)->initialReceiveWindow())->toBe(4_096);
});
