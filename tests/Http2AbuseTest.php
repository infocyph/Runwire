<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\Internal\HeaderValidationException;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Http\Internal\RequestHeaderValidator;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;

require_once __DIR__ . '/Support/Http2TestSupport.php';

/**
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 * @throws \RuntimeException
 * @throws \LogicException
 * @throws \Throwable
 */
function runwireH2GoAwayError(string $wire, ?Http2Limits $limits = null, ?callable $handler = null): ?int
{
    [$response] = runwireH2Exchange($wire, $handler ?? static function (): void {}, $limits);
    foreach (array_reverse(runwireH2Frames($response)) as $frame) {
        if ($frame->knownType() === FrameType::GOAWAY && strlen($frame->payload) >= 8) {
            $code = unpack('N', substr($frame->payload, 4, 4));
            return is_array($code) && is_int($code[1] ?? null) ? $code[1] : null;
        }
    }

    return null;
}

/**
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 * @throws \RuntimeException
 * @throws \LogicException
 * @throws \Throwable
 */
function runwireH2ResetError(string $wire, int $streamId, callable $handler, ?Http2Limits $limits = null): ?int
{
    [$response] = runwireH2Exchange($wire, $handler, $limits);
    foreach (runwireH2Frames($response) as $frame) {
        if ($frame->knownType() === FrameType::RST_STREAM && $frame->streamId === $streamId) {
            $code = unpack('N', $frame->payload);
            return is_array($code) && is_int($code[1] ?? null) ? $code[1] : null;
        }
    }

    return null;
}

it('maps malformed connection frames to exact HTTP/2 connection errors', function (): void {
    expect(runwireH2GoAwayError(
        runwireH2ClientPrelude() . FrameWriter::encode(new Frame(FrameType::PING->value, 0, 1, '12345678')),
    ))->toBe(ErrorCode::PROTOCOL_ERROR->value);

    expect(runwireH2GoAwayError(
        runwireH2ClientPrelude() . FrameWriter::encode(new Frame(FrameType::PING->value, 0, 0, 'bad')),
    ))->toBe(ErrorCode::FRAME_SIZE_ERROR->value);
});

it('rejects interrupted header blocks as a connection protocol error', function (): void {
    $block = (new Encoder())->encode([
        [':method', 'GET'], [':scheme', 'https'], [':authority', 'x'], [':path', '/'],
    ]);
    $wire = runwireH2ClientPrelude()
        . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x1, 1, substr($block, 0, 1)))
        . FrameWriter::encode(new Frame(FrameType::PING->value, 0, 0, '12345678'));

    expect(runwireH2GoAwayError($wire))->toBe(ErrorCode::PROTOCOL_ERROR->value);
});

it('bounds PING control-frame work per connection', function (): void {
    $wire = runwireH2ClientPrelude();
    for ($i = 0; $i < 4; ++$i) {
        $wire .= FrameWriter::encode(new Frame(FrameType::PING->value, 0, 0, '12345678'));
    }

    expect(runwireH2GoAwayError(
        $wire,
        new Http2Limits(maxControlFramesPerSecond: 2),
    ))->toBe(ErrorCode::ENHANCE_YOUR_CALM->value);
});

it('bounds SETTINGS control-frame work per connection', function (): void {
    $wire = runwireH2ClientPrelude();
    for ($i = 0; $i < 4; ++$i) {
        $wire .= FrameWriter::encode(FrameWriter::settings([]));
    }

    expect(runwireH2GoAwayError(
        $wire,
        new Http2Limits(maxControlFramesPerSecond: 2),
    ))->toBe(ErrorCode::ENHANCE_YOUR_CALM->value);
});

it('rejects oversized decoded header lists before application dispatch', function (): void {
    $encoder = new Encoder();
    $block = $encoder->encode([
        [':method', 'GET'],
        [':scheme', 'https'],
        [':authority', 'example.test'],
        [':path', '/'],
        ['x-large', str_repeat('a', 128)],
    ]);
    $called = false;
    $wire = runwireH2ClientPrelude()
        . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x5, 1, $block));

    $error = runwireH2GoAwayError(
        $wire,
        new Http2Limits(maxHeaderListBytes: 64),
        static function () use (&$called): void { $called = true; },
    );

    expect($called)->toBeFalse()
        ->and($error)->toBe(ErrorCode::COMPRESSION_ERROR->value);
});

it('bounds lifetime request-stream creation through graceful rotation', function (): void {
    $wire = runwireH2ClientPrelude()
        . runwireH2Headers(1, '/one')
        . runwireH2Headers(3, '/two')
        . runwireH2Headers(5, '/three');

    expect(runwireH2GoAwayError(
        $wire,
        new Http2Limits(maxStreamsPerConnection: 2),
    ))->toBe(ErrorCode::NO_ERROR->value);
});

it('delivers synchronous END_STREAM before a response can clean up the stream', function (): void {
    $ended = 0;
    runwireH2Exchange(
        runwireH2ClientPrelude() . runwireH2Headers(1, '/end'),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$ended): void {
            $request->body->onEnd(static function () use (&$ended): void { ++$ended; });
            $writer->end('ok');
        },
    );

    expect($ended)->toBe(1);
});

it('cancels request bodies on reset and discards post-response inbound data', function (): void {
    $cancelled = 0;
    $ended = 0;
    $resetWire = runwireH2ClientPrelude()
        . runwireH2Headers(1, '/rst', false)
        . FrameWriter::encode(FrameWriter::rstStream(1, ErrorCode::CANCEL));

    runwireH2Exchange($resetWire, static function (HttpRequest $request) use (&$cancelled, &$ended): void {
        if (!$request->body instanceof StreamingRequestBody) {
            throw new LogicException('HTTP/2 reset test requires a streaming request body.');
        }
        $request->body->onCancel(static function () use (&$cancelled): void { ++$cancelled; });
        $request->body->onEnd(static function () use (&$ended): void { ++$ended; });
    });

    expect($cancelled)->toBe(1)->and($ended)->toBe(0);

    $cancelled = 0;
    $earlyWire = runwireH2ClientPrelude()
        . runwireH2Headers(1, '/early', false)
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, 'later'));
    $rst = runwireH2ResetError($earlyWire, 1, static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$cancelled): void {
        if (!$request->body instanceof StreamingRequestBody) {
            throw new LogicException('HTTP/2 reset test requires a streaming request body.');
        }
        $request->body->onCancel(static function () use (&$cancelled): void { ++$cancelled; });
        $writer->end('early');
    });

    expect($cancelled)->toBe(1)->and($rst)->toBeNull();
});

it('rejects invalid HTTP/2 pseudo-header and connection-field combinations', function (): void {
    $validator = new RequestHeaderValidator('HTTP/2');
    $invalid = [
        [[':method', 'GET'], [':scheme', 'https'], [':path', '/'], ['X-Test', 'x']],
        [[':method', 'GET'], ['x', '1'], [':scheme', 'https'], [':path', '/']],
        [[':method', 'GET'], [':method', 'POST'], [':scheme', 'https'], [':path', '/']],
        [[':method', 'GET'], [':scheme', 'https'], [':path', '/'], ['connection', 'close']],
        [[':method', 'GET'], [':scheme', 'https'], [':path', '/'], ['te', 'gzip']],
        [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], ['host', 'b']],
    ];

    foreach ($invalid as $fields) {
        expect(fn () => $validator->request($fields))->toThrow(HeaderValidationException::class);
    }
    expect(fn () => $validator->trailers([[':path', '/']]))->toThrow(HeaderValidationException::class);
});

it('rejects raw whitespace and control characters in HTTP/2 request targets and preserves method case', function (): void {
    $validator = new RequestHeaderValidator('HTTP/2');
    foreach (["/bad path", "/bad\tpath", "/bad\x7Fpath", "/bad#fragment"] as $path) {
        expect(fn () => $validator->request([
            [':method', 'GET'], [':scheme', 'https'], [':authority', 'x'], [':path', $path],
        ]))->toThrow(HeaderValidationException::class);
    }
    expect(fn () => $validator->request([
        [':method', 'options'], [':scheme', 'https'], [':authority', 'x'], [':path', '*'],
    ]))->toThrow(HeaderValidationException::class);
    expect(fn () => $validator->request([
        [':method', 'connect'], [':authority', 'x:443'],
    ]))->toThrow(HeaderValidationException::class);
    expect($validator->request([
        [':method', 'connect'], [':scheme', 'https'], [':authority', 'x'], [':path', '/custom'],
    ])->method)->toBe('connect');
});

it('limits repeated valid priority and GOAWAY control frames', function (FrameType $type, int $stream, string $payload): void {
    // Keep one accepted request active so the first valid peer GOAWAY does not close the idle connection.
    $wire = runwireH2ClientPrelude() . runwireH2Headers(1) . str_repeat(FrameWriter::encode(new Frame($type->value, 0, $stream, $payload)), 4);
    expect(runwireH2GoAwayError($wire, new Http2Limits(maxControlFramesPerSecond: 2)))
        ->toBe(ErrorCode::ENHANCE_YOUR_CALM->value);
})->with([
    'priority' => [FrameType::PRIORITY, 1, "\x00\x00\x00\x00\x10"],
    'goaway' => [FrameType::GOAWAY, 0, "\x00\x00\x00\x00\x00\x00\x00\x00"],
]);

it('accounts discarded inbound DATA after an early HTTP/2 response', function (string $data, int $length, int $limit, ?int $error): void {
    $block = (new Encoder())->encode([
        [':method', 'POST'],
        [':scheme', 'https'],
        [':authority', 'example.test'],
        [':path', '/early'],
        ['content-length', (string) $length],
    ]);
    $wire = runwireH2ClientPrelude()
        . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $block))
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, $data));

    expect(runwireH2ResetError(
        $wire,
        1,
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->target)->toBe('/early');
            $writer->end('early');
        },
        new Http2Limits(maxBodyBytes: $limit),
    ))->toBe($error);
})->with([
    'matching length' => ['abc', 3, 8, null],
    'short body' => ['ab', 3, 8, ErrorCode::PROTOCOL_ERROR->value],
    'long body' => ['abcd', 3, 8, ErrorCode::PROTOCOL_ERROR->value],
    'over body limit' => ['abcdefghi', 3, 8, ErrorCode::CANCEL->value],
]);

it('maps malformed frames reached in deferred parser turns to GOAWAY instead of escaping the reactor', function (): void {
    $wire = runwireH2ClientPrelude()
        . FrameWriter::encode(new Frame(FrameType::PING->value, 0, 0, '12345678'))
        . FrameWriter::encode(new Frame(FrameType::PING->value, 0, 0, 'bad'));

    expect(runwireH2GoAwayError($wire, new Http2Limits(maxFramesPerTurn: 1)))
        ->toBe(ErrorCode::FRAME_SIZE_ERROR->value);
});

it('enforces control work budget across deferred parser turns', function (): void {
    $wire = runwireH2ClientPrelude()
        . str_repeat(FrameWriter::encode(new Frame(FrameType::PING->value, 0, 0, '12345678')), 4);

    expect(runwireH2GoAwayError($wire, new Http2Limits(maxFramesPerTurn: 1, maxControlFramesPerSecond: 2)))
        ->toBe(ErrorCode::ENHANCE_YOUR_CALM->value);
});

/**
 * @throws \RuntimeException
 */
function runwireH2WindowCredit(string $payload): int
{
    if (strlen($payload) !== 4) {
        throw new \RuntimeException('HTTP/2 WINDOW_UPDATE must contain four bytes.');
    }
    $credit = 0;
    for ($index = 0; $index < 4; ++$index) {
        $credit = $credit * 256 + ord($payload[$index]);
    }

    return $credit;
}

it('returns connection credit for rejected DATA on closed streams without affecting siblings', function (bool $retainStream): void {
    $wire = runwireH2ClientPrelude() . runwireH2Headers(1, '/closed')
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0, 1, str_repeat('x', 16_384)))
        . runwireH2Headers(3, '/sibling');
    $seen = [];
    [$response] = runwireH2Exchange($wire, static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$seen, $retainStream): void {
        $seen[] = $request->target;
        if (!$retainStream || $request->target === '/sibling') {
            $writer->end('ok');
        }
    });

    $credited = 0;
    $reset = false;
    $sibling = false;
    foreach (runwireH2Frames($response) as $frame) {
        if ($frame->knownType() === FrameType::WINDOW_UPDATE && $frame->streamId === 0) {
            $credited += runwireH2WindowCredit($frame->payload);
        }
        $reset = $reset || ($frame->knownType() === FrameType::RST_STREAM && $frame->streamId === 1);
        $sibling = $sibling || ($frame->knownType() === FrameType::DATA && $frame->streamId === 3 && $frame->payload === 'ok');
    }
    expect($seen)->toBe(['/closed', '/sibling'])
        ->and($credited)->toBe(16_384)
        ->and($reset)->toBeTrue()
        ->and($sibling)->toBeTrue();
})->with([true, false]);

it('restores connection receive credit when only the stream window is exceeded', function (): void {
    $wire = runwireH2ClientPrelude()
        . runwireH2Headers(1, '/invalid', false)
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0, 1, str_repeat('x', 4097)))
        . runwireH2Headers(3, '/sibling');
    [$response] = runwireH2Exchange(
        $wire,
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            if ($request->target === '/sibling') {
                $writer->end('ok');
            }
        },
        new Http2Limits(maxPendingBodyBytesPerStream: 4096, bodyLowWatermarkBytes: 1024, bodyHighWatermarkBytes: 3072),
    );

    $credited = 0;
    $reset = false;
    $sibling = false;
    foreach (runwireH2Frames($response) as $frame) {
        if ($frame->knownType() === FrameType::WINDOW_UPDATE && $frame->streamId === 0) {
            $credited += runwireH2WindowCredit($frame->payload);
        }
        $reset = $reset || ($frame->knownType() === FrameType::RST_STREAM && $frame->streamId === 1 && $frame->payload === pack('N', ErrorCode::FLOW_CONTROL_ERROR->value));
        $sibling = $sibling || ($frame->knownType() === FrameType::DATA && $frame->streamId === 3 && $frame->payload === 'ok');
    }

    expect($credited)->toBe(4097)->and($reset)->toBeTrue()->and($sibling)->toBeTrue();
});

it('ignores unknown extension frames within budget and bounds a sustained extension flood', function (): void {
    $unknown = FrameWriter::encode(new Frame(0xFE, 0, 0, ''));
    expect(runwireH2GoAwayError(
        runwireH2ClientPrelude() . $unknown . runwireH2Headers(1),
        new Http2Limits(maxControlFramesPerSecond: 2),
    ))->toBeNull()
        ->and(runwireH2GoAwayError(
            runwireH2ClientPrelude() . str_repeat($unknown, 4),
            new Http2Limits(maxFramesPerTurn: 1, maxControlFramesPerSecond: 2),
        ))->toBe(ErrorCode::ENHANCE_YOUR_CALM->value);
});

it('does not commit connection receive credit when stream credit is rejected', function (): void {
    $flow = new \Infocyph\Runwire\Http\Http2\Internal\FlowController();
    $stream = new \Infocyph\Runwire\Http\Http2\Internal\Http2Stream(
        1,
        new StreamingRequestBody(0, 1, 8, static function (): void {}),
        65_535,
        0x7FFF_FFFF,
    );
    $stream->open(false);
    $flow->creditReceive(null, 0x7FFF_FFFF - 65_535);
    $flow->consumeConnectionReceive(1);
    expect(fn() => $flow->creditReceive($stream, 1))->toThrow(\Infocyph\Runwire\Http\Http2\Internal\StreamError::class)
        ->and($stream->receiveWindow)->toBe(0x7FFF_FFFF);
    $frames = $flow->creditReceive(null, 1);
    expect($frames)->toHaveCount(1)
        ->and($frames[0]->streamId)->toBe(0)
        ->and($frames[0]->payload)->toBe(pack('N', 1));
});

it('rejects excess declared H2 request bytes without waiting for END_STREAM', function (): void {
    $block = (new Encoder())->encode([
        [':method', 'POST'], [':scheme', 'https'], [':authority', 'example.test'], [':path', '/length'],
        ['content-length', '2'],
    ]);
    $wire = runwireH2ClientPrelude()
        . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $block))
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0, 1, 'abc'));
    expect(runwireH2ResetError($wire, 1, static function (): void {}))->toBe(ErrorCode::PROTOCOL_ERROR->value);
});

it('rejects an oversized declared H2 upload before application stream admission', function (): void {
    $block = (new Encoder())->encode([
        [':method', 'POST'], [':scheme', 'https'], [':authority', 'example.test'], [':path', '/too-large'],
        ['content-length', '9'],
    ]);
    $wire = runwireH2ClientPrelude() . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $block));
    expect(runwireH2ResetError($wire, 1, static function (): void {
        throw new LogicException('Oversized declared upload must not dispatch.');
    }, new Http2Limits(maxBodyBytes: 8)))->toBe(ErrorCode::CANCEL->value);
});
