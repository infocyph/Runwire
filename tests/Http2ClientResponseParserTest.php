<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Client\Internal\Http2ClientResponseParser;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use InvalidArgumentException;
use RuntimeException;

it('delivers bounded H2 headers only after CONTINUATION then streams DATA until END_STREAM', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase01(): void
{
    $parser = new Http2ClientResponseParser();
    $block = (new Encoder())->encode([[':status', '200'], ['content-type', 'text/plain']]);
    $seen = [];
    $body = '';
    $header = static function (int $status, Headers $headers) use (&$seen): void {
        $seen[] = [$status, $headers->first('content-type')];
    };
    $chunk = static function (string $bytes) use (&$body): void {
        $body .= $bytes;
    };

    $parser->push(new Frame(FrameType::HEADERS->value, 0, 1, substr($block, 0, 1)), $header, $chunk);
    expect($seen)->toBe([]);
    $parser->push(new Frame(FrameType::CONTINUATION->value, 0x4, 1, substr($block, 1)), $header, $chunk);
    expect($seen)->toBe([[200, 'text/plain']]);
    $parser->push(new Frame(FrameType::DATA->value, 0, 1, 'he'), $header, $chunk);
    $parser->push(new Frame(FrameType::DATA->value, 0x1, 1, 'llo'), $header, $chunk);
    expect($body)->toBe('hello')
        ->and($parser->done())->toBeTrue();
    expect(fn() => $parser->push(new Frame(FrameType::DATA->value, 0x1, 1), $header, $chunk))
        ->toThrow(RuntimeException::class, 'terminal');
}

it('accepts an empty initial HEADERS fragment but never allows an interleaved stream frame', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase02();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase02(): void
{
    $parser = new Http2ClientResponseParser();
    $header = static function (): void {};
    $body = static function (): void {};
    $parser->push(new Frame(FrameType::HEADERS->value, 0, 1), $header, $body);
    expect(fn() => $parser->push(new Frame(FrameType::DATA->value, 0, 1, 'x'), $header, $body))
        ->toThrow(RuntimeException::class, 'interleaved');
    $parser->push(
        new Frame(FrameType::CONTINUATION->value, 0x4, 1, (new Encoder())->encode([[':status', '204']])),
        $header,
        $body,
    );
    expect($parser->done())->toBeFalse();
    $parser->push(new Frame(FrameType::DATA->value, 0x1, 1), $header, $body);
    expect($parser->done())->toBeTrue();
}

it('rejects malformed statuses, pseudo ordering, framing and stream-local body overflow without leaking callbacks', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase03();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase03(): void
{
    $failures = [
        [['content-type', 'text/plain'], [':status', '200']],
        [[':status', '200'], [':status', '204']],
        [[':status', '103']],
        [[':status', '200'], ['connection', 'close']],
        [[':status', '200'], ['content-type', ' text/plain']],
        [[':status', '200'], ['content-type', "text/plain\t"]],
    ];
    foreach ($failures as $headers) {
        $parser = new Http2ClientResponseParser();
        $called = 0;
        expect(fn() => $parser->push(
            new Frame(FrameType::HEADERS->value, 0x5, 1, (new Encoder())->encode($headers)),
            static function () use (&$called): void { ++$called; },
            static function (): void {},
        ))->toThrow(RuntimeException::class);
        expect($called)->toBe(0);
    }

    $parser = new Http2ClientResponseParser(maxHeaderBlockBytes: 128, maxBodyBytes: 4);
    $headers = static function (): void {};
    $body = '';
    $onBody = static function (string $bytes) use (&$body): void { $body .= $bytes; };
    expect(fn() => $parser->push(new Frame(FrameType::DATA->value, 0, 1, 'a'), $headers, $onBody))
        ->toThrow(RuntimeException::class, 'complete headers');
    expect(fn() => $parser->push(new Frame(FrameType::HEADERS->value, 0x5, 3), $headers, $onBody))
        ->toThrow(RuntimeException::class, 'foreign');
    $parser->push(new Frame(FrameType::HEADERS->value, 0x4, 1, (new Encoder())->encode([[':status', '200']])), $headers, $onBody);
    $parser->push(new Frame(FrameType::DATA->value, 0, 1, 'abcd'), $headers, $onBody);
    expect($body)->toBe('abcd');
    expect(fn() => $parser->push(new Frame(FrameType::DATA->value, 0x1, 1, 'e'), $headers, $onBody))
        ->toThrow(RuntimeException::class, 'memory limit');
    expect($body)->toBe('abcd');
}

it('rejects oversized header fragments before allocation and keeps a separate H2 response intact', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase04();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase04(): void
{
    $hostile = new Http2ClientResponseParser(maxHeaderBlockBytes: 80);
    expect(fn() => $hostile->push(
        new Frame(FrameType::HEADERS->value, 0x4, 1, str_repeat('a', 81)),
        static function (): void {},
        static function (): void {},
    ))->toThrow(RuntimeException::class, 'memory limit');

    $healthy = new Http2ClientResponseParser();
    $status = 0;
    $healthy->push(
        new Frame(FrameType::HEADERS->value, 0x5, 1, (new Encoder())->encode([[':status', '204']])),
        static function (int $code) use (&$status): void { $status = $code; },
        static function (): void {},
    );
    expect($status)->toBe(204)
        ->and($healthy->done())->toBeTrue();
}

it('isolates two independently numbered client-initiated H2 response decoders', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase05();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase05(): void
{
    $first = new Http2ClientResponseParser(streamId: 1);
    $second = new Http2ClientResponseParser(streamId: 3);
    $states = [1 => [], 3 => []];
    $data = [1 => '', 3 => ''];
    $block = (new Encoder())->encode([[':status', '200'], ['content-type', 'text/plain']]);

    $first->push(
        new Frame(FrameType::HEADERS->value, 0x4, 1, $block),
        static function (int $code) use (&$states): void { $states[1][] = $code; },
        static function (string $bytes) use (&$data): void { $data[1] .= $bytes; },
    );
    $second->push(
        new Frame(FrameType::HEADERS->value, 0x4, 3, $block),
        static function (int $code) use (&$states): void { $states[3][] = $code; },
        static function (string $bytes) use (&$data): void { $data[3] .= $bytes; },
    );
    $second->push(
        new Frame(FrameType::DATA->value, 0x1, 3, 'second'),
        static function (): void {},
        static function (string $bytes) use (&$data): void { $data[3] .= $bytes; },
    );
    expect($second->done())->toBeTrue()
        ->and($first->done())->toBeFalse()
        ->and($data[3])->toBe('second')
        ->and($data[1])->toBe('')
        ->and($states[1])->toBe([200])
        ->and($states[3])->toBe([200]);

    expect(fn() => $second->push(
        new Frame(FrameType::DATA->value, 0x1, 1),
        static function (): void {},
        static function (): void {},
    ))->toThrow(RuntimeException::class, 'foreign');
    $first->push(
        new Frame(FrameType::DATA->value, 0x1, 1, 'first'),
        static function (): void {},
        static function (string $bytes) use (&$data): void { $data[1] .= $bytes; },
    );
    expect($first->done())->toBeTrue()->and($data[1])->toBe('first');
}

it('rejects zero, even, and overflowed HTTP/2 client stream identities', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase06();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase06(): void
{
    expect(fn() => new Http2ClientResponseParser(streamId: 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Http2ClientResponseParser(streamId: 2))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Http2ClientResponseParser(streamId: 0x8000_0001))
        ->toThrow(InvalidArgumentException::class);
}

it('reuses one connection HPACK decoding table across separately bounded H2 responses', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase07();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase07(): void
{
    $decoder = new Decoder();
    $first = new Http2ClientResponseParser(streamId: 1, sharedDecoder: $decoder);
    $second = new Http2ClientResponseParser(streamId: 3, sharedDecoder: $decoder);
    $encoder = new Encoder();
    $headerPairs = [[':status', '200'], ['x-dynamic', 'same-value']];
    $headOne = $encoder->encode($headerPairs);
    $headThree = $encoder->encode($headerPairs);
    $fields = [];

    $first->push(
        new Frame(FrameType::HEADERS->value, 0x5, 1, $headOne),
        static function (int $status, Headers $headers) use (&$fields): void {
            $fields[1] = [$status, $headers->first('x-dynamic')];
        },
        static function (): void {},
    );
    $second->push(
        new Frame(FrameType::HEADERS->value, 0x5, 3, $headThree),
        static function (int $status, Headers $headers) use (&$fields): void {
            $fields[3] = [$status, $headers->first('x-dynamic')];
        },
        static function (): void {},
    );
    expect($fields)->toBe([1 => [200, 'same-value'], 3 => [200, 'same-value']])
        ->and($first->done())->toBeTrue()
        ->and($second->done())->toBeTrue();
}

it('isolates valid H2 RST_STREAM and rejects malformed peer stream-control frames', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase08();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase08(): void
{
    $headers = static function (): void {};
    $body = static function (): void {};
    $first = new Http2ClientResponseParser(streamId: 1);
    $third = new Http2ClientResponseParser(streamId: 3);
    $first->push(new Frame(0xFA, 0, 1, 'bounded-extension'), $headers, $body);
    $first->push(new Frame(FrameType::PRIORITY->value, 0, 1, pack('NC', 0, 15)), $headers, $body);
    $first->push(new Frame(FrameType::WINDOW_UPDATE->value, 0, 1, pack('N', 16)), $headers, $body);
    expect(fn() => $first->push(new Frame(FrameType::RST_STREAM->value, 0, 1, pack('N', 8)), $headers, $body))
        ->toThrow(RuntimeException::class, 'RST_STREAM');
    expect($first->done())->toBeTrue()->and($third->done())->toBeFalse();

    $block = (new Encoder())->encode([[':status', '204']]);
    $third->push(new Frame(FrameType::HEADERS->value, 0x5, 3, $block), $headers, $body);
    expect($third->done())->toBeTrue();

    foreach ([
        new Frame(FrameType::WINDOW_UPDATE->value, 0, 5, pack('N', 0)),
        new Frame(FrameType::WINDOW_UPDATE->value, 0x1, 5, pack('N', 1)),
        new Frame(FrameType::PRIORITY->value, 0, 5, pack('NC', 5, 1)),
        new Frame(FrameType::RST_STREAM->value, 0, 5, "x"),
    ] as $hostile) {
        $parser = new Http2ClientResponseParser(streamId: 5);
        expect(fn() => $parser->push($hostile, $headers, $body))->toThrow(RuntimeException::class);
    }
}

it('forbids unknown extension frame interleaving while awaiting H2 CONTINUATION', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase09();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase09(): void
{
    $parser = new Http2ClientResponseParser();
    $onHeaders = static function (): void {};
    $onBody = static function (): void {};
    $parser->push(new Frame(FrameType::HEADERS->value, 0, 1), $onHeaders, $onBody);
    expect(fn() => $parser->push(new Frame(0xFB, 0, 1, 'unrecognized'), $onHeaders, $onBody))
        ->toThrow(RuntimeException::class, 'interleaved');
}

it('rejects invalid ambiguous or overflowing H2 response lengths before callbacks', function (array $lengths): void {
    runwireOwnedHttp2ResponseParserCase01($lengths);
})->with([
    [['no-number']], [['-1']], [['1, 1']], [['1', '1']], [['1', '2']],
    [[(string) PHP_INT_MAX . '0']], [['1048577']],
]);

/**
 * @param array<array-key,mixed> $lengths
 * @throws \Throwable
 */
function runwireOwnedHttp2ResponseParserCase01(array $lengths): void{
    $fields = [[':status', '200']];
    foreach ($lengths as $value) {
        \PHPUnit\Framework\Assert::assertIsString($value);
        $fields[] = ['content-length', $value];
    }
    $parser = new Http2ClientResponseParser();
    $published = false;
    $onHeaders = static function () use (&$published): void { $published = true; };
    expect(fn() => $parser->push(
        new Frame(FrameType::HEADERS->value, 0x4, 1, (new Encoder())->encode($fields)),
        $onHeaders,
        static function (): void {},
    ))->toThrow(RuntimeException::class, 'Content-Length');
    expect($published)->toBeFalse()->and($parser->done())->toBeFalse();
}


it('rejects short excess and header-only H2 bodies without reporting success', function (int $declared, string $data, bool $headEnd): void {
    runwireOwnedHttp2ResponseParserCase02($declared, $data, $headEnd);
})->with([[5, 'abc', false], [1, 'abc', false], [3, '', true]]);

/** @throws \Throwable */
function runwireOwnedHttp2ResponseParserCase02(int $declared, string $data, bool $headEnd): void{
    $parser = new Http2ClientResponseParser();
    $body = '';
    $onBody = static function (string $bytes) use (&$body): void { $body .= $bytes; };
    $block = (new Encoder())->encode([[':status', '200'], ['content-length', (string) $declared]]);
    $consume = static function () use ($parser, $block, $headEnd, $data, $onBody): void {
        $parser->push(new Frame(FrameType::HEADERS->value, $headEnd ? 0x5 : 0x4, 1, $block), static function (): void {}, $onBody);
        if (!$headEnd) {
            $parser->push(new Frame(FrameType::DATA->value, 0x1, 1, $data), static function (): void {}, $onBody);
        }
    };
    expect($consume)->toThrow(RuntimeException::class)
        ->and($body)->toBe('')->and($parser->done())->toBeFalse();
}


it('keeps H2 bodyless metadata separate from actual content limits', function (bool $head, int $status): void {
    runwireOwnedHttp2ResponseParserCase03($head, $status);
})->with([[true, 200], [false, 304]]);

/** @throws \Throwable */
function runwireOwnedHttp2ResponseParserCase03(bool $head, int $status): void{
    $parser = new Http2ClientResponseParser(maxBodyBytes: 1, headRequest: $head);
    $block = (new Encoder())->encode([[':status', (string) $status], ['content-length', '99999999']]);
    $parser->push(new Frame(FrameType::HEADERS->value, 0x5, 1, $block), static function (): void {}, static function (): void {});
    expect($parser->done())->toBeTrue();
}


it('rejects H2 content forbidden by request or status before publishing DATA', function (bool $head, int $status): void {
    runwireOwnedHttp2ResponseParserCase04($head, $status);
})->with([[true, 200], [false, 204], [false, 205], [false, 304]]);

it('validates progressive H2 content at END_STREAM and keeps an independent sibling intact', function (): void {
    runwireOwnedHttp2ClientResponseParserTestCase10();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientResponseParserTestCase10(): void
{
    $body = '';
    $parser = new Http2ClientResponseParser();
    $headers = static function (): void {};
    $receive = static function (string $bytes) use (&$body): void { $body .= $bytes; };
    $parser->push(new Frame(FrameType::HEADERS->value, 0x4, 1, (new Encoder())->encode([
        [':status', '200'], ['content-length', '5'],
    ])), $headers, $receive);
    $parser->push(new Frame(FrameType::DATA->value, 0, 1, 'ab'), $headers, $receive);
    expect(fn() => $parser->push(new Frame(FrameType::DATA->value, 0x1, 1, 'cd'), $headers, $receive))
        ->toThrow(RuntimeException::class, 'mismatch');
    expect($body)->toBe('ab')->and($parser->done())->toBeFalse();

    $sibling = new Http2ClientResponseParser(streamId: 3);
    $sibling->push(new Frame(FrameType::HEADERS->value, 0x4, 3, (new Encoder())->encode([
        [':status', '200'], ['content-length', '2'],
    ])), $headers, $receive);
    $sibling->push(new Frame(FrameType::DATA->value, 0x1, 3, 'ok'), $headers, $receive);
    expect($sibling->done())->toBeTrue()->and($body)->toBe('abok');
}

/** @throws \Throwable */
function runwireOwnedHttp2ResponseParserCase04(bool $head, int $status): void
{
    $parser = new Http2ClientResponseParser(headRequest: $head);
    $block = (new Encoder())->encode([[':status', (string) $status]]);
    $body = '';
    $receive = static function (string $bytes) use (&$body): void { $body .= $bytes; };
    $parser->push(new Frame(FrameType::HEADERS->value, 0x4, 1, $block), static function (): void {}, $receive);
    expect(fn() => $parser->push(new Frame(FrameType::DATA->value, 0x1, 1, 'bad'), static function (): void {}, $receive))
        ->toThrow(RuntimeException::class);
    expect($body)->toBe('')->and($parser->done())->toBeFalse();
}

it('consumes provisional H2 blocks including continuation before publishing the final head', function (): void {
    $parser = new Http2ClientResponseParser();
    $encoder = new Encoder();
    $seen = [];
    $header = static function (int $status) use (&$seen): void {
        $seen[] = $status;
    };
    $body = static function (): void {};
    $block = $encoder->encode([[':status', '103'], ['link', '</style.css>; rel=preload']]);
    $parser->push(new Frame(FrameType::HEADERS->value, 0, 1, substr($block, 0, 1)), $header, $body);
    $parser->push(new Frame(FrameType::CONTINUATION->value, 0x4, 1, substr($block, 1)), $header, $body);
    $parser->push(new Frame(FrameType::HEADERS->value, 0x4, 1, $encoder->encode([[':status', '100']])), $header, $body);
    expect($seen)->toBe([])->and($parser->done())->toBeFalse();
    $parser->push(new Frame(FrameType::HEADERS->value, 0x5, 1, $encoder->encode([[':status', '204']])), $header, $body);
    expect($seen)->toBe([204])->and($parser->done())->toBeTrue();
});

it('rejects invalid or excessive provisional H2 responses before final publication', function (string $status, int $flags, bool $framing, int $count): void {
    $parser = new Http2ClientResponseParser();
    $encoder = new Encoder();
    $pairs = [[':status', $status]];
    if ($framing) {
        $pairs[] = ['content-length', '0'];
    }
    $header = static function (): void {
        throw new \LogicException('Informational head must not be published as final.');
    };
    $body = static function (): void {};
    for ($index = 1; $index < $count; ++$index) {
        $parser->push(new Frame(FrameType::HEADERS->value, $flags, 1, $encoder->encode($pairs)), $header, $body);
    }
    expect(fn() => $parser->push(new Frame(FrameType::HEADERS->value, $flags, 1, $encoder->encode($pairs)), $header, $body))
        ->toThrow(RuntimeException::class);
    expect($parser->done())->toBeFalse();
})->with([
    'switching' => ['101', 0x4, false, 1],
    'ended' => ['103', 0x5, false, 1],
    'length' => ['100', 0x4, true, 1],
    'count' => ['100', 0x4, false, 17],
]);

it('preserves encoded H2 representation bytes and their original content length', function (): void {
    $parser = new Http2ClientResponseParser();
    $coded = "\x1f\x8b\x08\x00\x00\x00\x00\x00\x00\x03\xcb\x48\xcd\xc9\xc9\x07\x00\x86\xa6\x10\x36\x05\x00\x00\x00";
    $body = '';
    $head = static function (int $status, Headers $headers): void {
        expect($status)->toBe(200)
            ->and($headers->first('content-encoding'))->toBe('gzip')
            ->and($headers->first('content-length'))->toBe('25');
    };
    $read = static function (string $chunk) use (&$body): void {
        $body .= $chunk;
    };
    $block = new Encoder()->encode([[':status', '200'], ['content-encoding', 'gzip'], ['content-length', '25']]);
    $parser->push(new Frame(FrameType::HEADERS->value, 0x4, 1, $block), $head, $read);
    $parser->push(new Frame(FrameType::DATA->value, 0, 1, substr($coded, 0, 4)), $head, $read);
    expect($parser->done())->toBeFalse();
    $parser->push(new Frame(FrameType::DATA->value, 0x1, 1, substr($coded, 4)), $head, $read);
    expect($body)->toBe($coded)
        ->and($parser->done())->toBeTrue();
});

it('counts only application bytes in padded H2 DATA and validates terminal fragmented trailers', function (): void {
    $parser = new Http2ClientResponseParser(maxBodyBytes: 3);
    $encoder = new Encoder();
    $statuses = [];
    $body = '';
    $head = static function (int $status) use (&$statuses): void {
        $statuses[] = $status;
    };
    $onBody = static function (string $bytes) use (&$body): void {
        $body .= $bytes;
    };
    $block = $encoder->encode([[':status', '200'], ['content-length', '3']]);
    $parser->push(new Frame(FrameType::HEADERS->value, 0x2C, 1, chr(2) . pack('NC', 0, 15) . $block . "\0\0"), $head, $onBody);
    $parser->push(new Frame(FrameType::DATA->value, 0x8, 1, chr(2) . 'abc' . "\0\0"), $head, $onBody);
    $trailers = $encoder->encode([['x-checksum', 'one'], ['x-checksum', 'two']]);
    $parser->push(new Frame(FrameType::HEADERS->value, 0x1, 1, substr($trailers, 0, 1)), $head, $onBody);
    expect($parser->done())->toBeFalse()
        ->and($parser->trailers())->toBeNull();
    $parser->push(new Frame(FrameType::CONTINUATION->value, 0x4, 1, substr($trailers, 1)), $head, $onBody);
    expect($parser->done())->toBeTrue()
        ->and($parser->trailers()?->all('x-checksum'))->toBe(['one', 'two'])
        ->and($statuses)->toBe([200])
        ->and($body)->toBe('abc');
});

it('rejects ambiguous H2 terminal metadata without publishing a completed trailer section', function (string $name, string $value, int $flags, bool $short): void {
    $parser = new Http2ClientResponseParser();
    $encoder = new Encoder();
    $noop = static function (): void {};
    $parser->push(new Frame(FrameType::HEADERS->value, 0x4, 1, $encoder->encode([[':status', '200'], ['content-length', $short ? '2' : '1']])), $noop, $noop);
    $parser->push(new Frame(FrameType::DATA->value, 0, 1, 'a'), $noop, $noop);
    expect(fn() => $parser->push(new Frame(FrameType::HEADERS->value, $flags, 1, $encoder->encode([[$name, $value]])), $noop, $noop))
        ->toThrow(RuntimeException::class)
        ->and($parser->done())->toBeFalse()
        ->and($parser->trailers())->toBeNull();
})->with([
    [':status', '200', 0x5, false],
    ['content-length', '1', 0x5, false],
    ['x-ok', 'yes', 0x4, false],
    ['x-ok', 'yes', 0x5, true],
]);

it('rejects truncated H2 padding and self-dependent priority before delivering body bytes', function (): void {
    $parser = new Http2ClientResponseParser();
    $noop = static function (): void {};
    $block = (new Encoder())->encode([[':status', '200']]);
    expect(fn() => $parser->push(new Frame(FrameType::HEADERS->value, 0x24, 1, pack('NC', 1, 15) . $block), $noop, $noop))
        ->toThrow(RuntimeException::class);
    $parser->push(new Frame(FrameType::HEADERS->value, 0x4, 1, $block), $noop, $noop);
    expect(fn() => $parser->push(new Frame(FrameType::DATA->value, 0x9, 1, chr(3) . 'a'), $noop, $noop))
        ->toThrow(RuntimeException::class, 'padding')
        ->and($parser->done())->toBeFalse();
});

it('preserves ordered H2 response fields including interleaved duplicates', function (): void {
    $parser = new Http2ClientResponseParser();
    $block = (new Encoder())->encode([
        [':status', '200'], ['set-cookie', 'a=1'], ['x-trace', 'trace'], ['set-cookie', 'b=2'],
    ]);
    $parser->push(new Frame(FrameType::HEADERS->value, 0x5, 1, $block), static function (int $status, Headers $headers): void {
        expect($status)->toBe(200)
            ->and(array_map(static fn(\Infocyph\Runwire\Http\HeaderField $field): string => $field->name, $headers->fields()))->toBe(['set-cookie', 'x-trace', 'set-cookie'])
            ->and($headers->all('set-cookie'))->toBe(['a=1', 'b=2']);
    }, static function (): void {});
    expect($parser->done())->toBeTrue();
});
