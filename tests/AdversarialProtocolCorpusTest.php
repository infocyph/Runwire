<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Client\Http1ClientResponseParser;
use Infocyph\Runwire\Http\Http2\Enum\FrameType as H2FrameType;
use Infocyph\Runwire\Http\Http2\Frame as H2Frame;
use Infocyph\Runwire\Http\Http2\FrameParser as H2Parser;
use Infocyph\Runwire\Http\Http2\FrameWriter as H2Writer;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder as HpackDecoder;
use Infocyph\Runwire\Http\Http2\Hpack\HpackException;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use RuntimeException;

/**
 * Reproducible bounds corpus; each hostile decoder has a fully independent
 * healthy peer to demonstrate that malformed framing never poisons siblings.
 */
it('rejects 128 oversized H2 frame declarations while separate peers continue streaming', function (): void {
    runwireOwnedAdversarialProtocolCorpusTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedAdversarialProtocolCorpusTestCase01(): void
{
    for ($index = 0; $index < 128; ++$index) {
        $declared = 16_385 + $index;
        $header = chr(($declared >> 16) & 255)
            . chr(($declared >> 8) & 255) . chr($declared & 255)
            . chr(H2FrameType::DATA->value) . "\x00" . pack('N', 1);
        $hostile = new H2Parser();
        expect(fn() => $hostile->push($header))->toThrow(ConnectionError::class);

        $healthy = new H2Parser();
        $wire = H2Writer::encode(new H2Frame(H2FrameType::DATA->value, 1, 3, 'survivor'));
        $frames = [];
        foreach (str_split($wire, 3) as $chunk) {
            array_push($frames, ...$healthy->push($chunk));
        }
        expect($frames)->toHaveCount(1)
            ->and($frames[0]->payload)->toBe('survivor')
            ->and($frames[0]->streamId)->toBe(3)
            ->and($healthy->bufferedBytes())->toBe(0);
    }
}

it('isolates malformed HPACK representations from a healthy decoder and rejects dynamic updates after headers', function (): void {
    runwireOwnedAdversarialProtocolCorpusTestCase03();
});

/**
 * @throws \Throwable
 */
function runwireOwnedAdversarialProtocolCorpusTestCase03(): void
{
    for ($index = 0; $index < 32; ++$index) {
        $hostile = new HpackDecoder(maxDynamicTableBytes: 0, maxHeaderListBytes: 64);
        expect(fn() => $hostile->decode("\x80"))->toThrow(HpackException::class);
        expect(fn() => $hostile->decode("\x82\x20"))->toThrow(HpackException::class);

        $sibling = new HpackDecoder(maxDynamicTableBytes: 0, maxHeaderListBytes: 64);
        expect($sibling->decode("\x82"))->toBe([[':method', 'GET']])
            ->and($sibling->dynamicTableBytes())->toBe(0);
    }
}

it('keeps well-formed H1 sibling responses alive across malformed peer framing corpus', function (): void {
    runwireOwnedAdversarialProtocolCorpusTestCase04();
});

/**
 * @throws \Throwable
 */
function runwireOwnedAdversarialProtocolCorpusTestCase04(): void
{
    for ($index = 1; $index <= 32; ++$index) {
        $hostile = new Http1ClientResponseParser();
        $wire = "HTTP/1.1 200 OK\r\nContent-Length: " . $index
            . "\r\nTransfer-Encoding: chunked\r\n\r\n";
        expect(fn() => $hostile->push(
            $wire,
            static function (): void {},
            static function (): void {},
            static function (): void {},
        ))->toThrow(RuntimeException::class);

        $headers = 0;
        $body = '';
        $healthy = new Http1ClientResponseParser();
        $healthy->push(
            "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\n" . chr(65 + $index % 26),
            static function () use (&$headers): void { ++$headers; },
            static function (string $chunk) use (&$body): void { $body .= $chunk; },
            static function (): void {},
        );
        expect($healthy->done())->toBeTrue()
            ->and($headers)->toBe(1)
            ->and(strlen($body))->toBe(1);
    }
}

it('applies identical chunk grammar and byte limits before delivering request or response data', function (): void {
    $decoder = new \Infocyph\Runwire\Http\Http1\Internal\ChunkSizeDecoder();
    $head = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n";
    $noop = static function (): void {};
    $unexpected = static function (): void {
        throw new \LogicException('Unexpected body delivery.');
    };
    $invalid = ['1;', '1;=v', '1;x=', '1;x="', '1;x="v"bad', '1;x=v,', '1;x;;y', '1;x="a\\'];
    foreach ([...range(0, 8), ...range(10, 31), 127] as $byte) {
        $invalid[] = '1;x="a' . chr($byte) . 'b"';
        $invalid[] = '1;x="a\\' . chr($byte) . 'b"';
        expect(fn() => \Infocyph\Runwire\Http\Internal\ContentLengthParser::parse(chr($byte) . '1'))
            ->toThrow(\InvalidArgumentException::class);
    }
    foreach ($invalid as $line) {
        expect(fn() => $decoder->decode($line, 1, 0))->toThrow(RuntimeException::class);
        $parser = new Http1ClientResponseParser(maxBodyBytes: 1);
        expect(fn() => $parser->push($head . $line . "\r\nA\r\n", $noop, $unexpected, $noop))
            ->toThrow(RuntimeException::class);
    }
    for ($left = 0; $left < 15; ++$left) {
        $line = dechex($left + 1);
        expect(fn() => $decoder->decode($line, 15, 15 - $left))->toThrow(RuntimeException::class);
        $parser = new Http1ClientResponseParser(maxBodyBytes: $left);
        expect(fn() => $parser->push($head . $line . "\r\n", $noop, $unexpected, $noop))
            ->toThrow(RuntimeException::class, 'byte budget');
    }
});

it('decodes token and quoted extensions consistently across every chunk line split', function (): void {
    $decoder = new \Infocyph\Runwire\Http\Http1\Internal\ChunkSizeDecoder();
    $head = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n";
    $noop = static function (): void {};
    foreach (['1;flag;x=token', "1 \t; key = \"a;\\\"b\";empty=\"\"", '1;' . str_repeat('x', 126)] as $line) {
        expect($decoder->decode($line, 1, 0))->toBe(1);
        $wire = $line . "\r\nX\r\n0;end\r\n\r\n";
        for ($split = 0; $split <= strlen($wire); ++$split) {
            $parser = new Http1ClientResponseParser(maxBodyBytes: 1);
            $body = '';
            $receive = static function (string $bytes) use (&$body): void {
                $body .= $bytes;
            };
            $parser->push($head . substr($wire, 0, $split), $noop, $receive, $noop);
            if ($split < strlen($wire)) {
                $parser->push(substr($wire, $split), $noop, $receive, $noop);
            }
            expect($parser->done())->toBeTrue()->and($body)->toBe('X');
        }
    }
});
