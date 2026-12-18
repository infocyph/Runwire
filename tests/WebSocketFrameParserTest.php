<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\WebSocket\Internal\WebSocketFrameParser;
use Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException;
use Infocyph\Runwire\WebSocket\Internal\WebSocketWireCodec;
use Infocyph\Runwire\WebSocket\WebSocketOptions;


/**
 * @throws \InvalidArgumentException
 */
function maskedWebSocketFrame(int $opcode, string $payload, bool $fin = true): string
{
    if ($opcode < 0 || $opcode > 15) {
        throw new \InvalidArgumentException('WebSocket fixture opcodes must fit four bits.');
    }
    $mask = "\x11\x22\x33\x44";
    $length = strlen($payload);
    $first = ($fin ? 0x80 : 0x00) | $opcode;

    if ($length < 126) {
        $head = chr($first) . chr(0x80 | $length);
    } elseif ($length <= 65_535) {
        $head = chr($first) . chr(0x80 | 126) . pack('n', $length);
    } else {
        $head = chr($first) . chr(0x80 | 127) . pack('NN', 0, $length);
    }

    $masked = $payload;
    for ($index = 0; $index < $length; ++$index) {
        $masked[$index] = $masked[$index] ^ substr($mask, $index & 3, 1);
    }

    return $head . $mask . $masked;
}

it('parses masked frames incrementally without exposing mask bytes', function (): void {
    runwireOwnedWebSocketFrameParserTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketFrameParserTestCase01(): void
{
    runwireWebSocketFrameParserCase01();
}

it('accepts minimal 16-bit and 64-bit frame lengths within the configured ceiling', function (): void {
    runwireOwnedWebSocketFrameParserTestCase02();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketFrameParserTestCase02(): void
{
    runwireWebSocketFrameParserCase02();
}

it('rejects unmasked, reserved and invalid control frames', function (): void {
    runwireOwnedWebSocketFrameParserTestCase03();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketFrameParserTestCase03(): void
{
    runwireWebSocketFrameParserCase03();
}

it('rejects non-minimal lengths and configured frame ceilings', function (): void {
    runwireOwnedWebSocketFrameParserTestCase04();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketFrameParserTestCase04(): void
{
    runwireWebSocketFrameParserCase04();
}

it('charges parser bytes to the shared worker budget', function (): void {
    runwireOwnedWebSocketFrameParserTestCase05();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketFrameParserTestCase05(): void
{
    runwireWebSocketFrameParserCase05();
}

it('enforces client and server masking directions without admitting invalid frames', function (): void {
    runwireOwnedWebSocketFrameParserTestCase06();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketFrameParserTestCase06(): void
{
    runwireWebSocketFrameParserCase06();
}

it('releases incomplete hostile WebSocket parser bytes immediately when the session ends', function (): void {
    runwireOwnedWebSocketFrameParserTestCase07();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketFrameParserTestCase07(): void
{
    runwireWebSocketFrameParserCase07();
}

/**
 * @throws \Throwable
 */
function runwireWebSocketFrameParserCase01(): void
{
    $parser = new WebSocketFrameParser(new WebSocketOptions());
    $wire = maskedWebSocketFrame(0x1, 'hello');

    $parser->append(substr($wire, 0, 3));
    expect($parser->parse(8))->toBe([]);

    $parser->append(substr($wire, 3));
    $frames = $parser->parse(8);

    expect($frames)->toHaveCount(1)
        ->and($frames[0]->fin)->toBeTrue()
        ->and($frames[0]->opcode)->toBe(0x1)
        ->and($frames[0]->payload)->toBe('hello')
        ->and($parser->bufferedBytes())->toBe(0);
}

/**
 * @throws \Throwable
 */
function runwireWebSocketFrameParserCase02(): void
{
    $parser = new WebSocketFrameParser(new WebSocketOptions(
        maxFramePayloadBytes: 65_536,
        maxMessageBytes: 131_072,
    ));

    $payload126 = str_repeat('a', 126);
    $payload65536 = str_repeat('b', 65_536);
    $parser->append(maskedWebSocketFrame(0x2, $payload126));
    $parser->append(maskedWebSocketFrame(0x2, $payload65536));

    $frames = $parser->parse(2);

    expect($frames)->toHaveCount(2)
        ->and($frames[0]->payload)->toBe($payload126)
        ->and(strlen($frames[1]->payload))->toBe(65_536)
        ->and($frames[1]->payload)->toBe($payload65536);
}

/**
 * @throws \Throwable
 */
function runwireWebSocketFrameParserCase03(): void
{
    $options = new WebSocketOptions();

    $unmasked = new WebSocketFrameParser($options);
    $unmasked->append("\x81\x01x");
    expect(static fn() => $unmasked->parse(1))
        ->toThrow(WebSocketProtocolException::class, 'must be masked');

    $reserved = new WebSocketFrameParser($options);
    $reserved->append(maskedWebSocketFrame(0x3, 'x'));
    expect(static fn() => $reserved->parse(1))
        ->toThrow(WebSocketProtocolException::class, 'opcode');

    $fragmentedPing = new WebSocketFrameParser($options);
    $fragmentedPing->append(maskedWebSocketFrame(0x9, 'x', false));
    expect(static fn() => $fragmentedPing->parse(1))
        ->toThrow(WebSocketProtocolException::class, 'control frames');
}

/**
 * @throws \Throwable
 */
function runwireWebSocketFrameParserCase04(): void
{
    $mask = "\x01\x02\x03\x04";

    $nonMinimal = new WebSocketFrameParser(new WebSocketOptions());
    $nonMinimal->append("\x81\xFE\x00\x7D" . $mask . str_repeat('x', 125));
    expect(static fn() => $nonMinimal->parse(1))
        ->toThrow(WebSocketProtocolException::class, 'non-minimal');

    $oversized = new WebSocketFrameParser(new WebSocketOptions(maxFramePayloadBytes: 128));
    $oversized->append(maskedWebSocketFrame(0x2, str_repeat('x', 129)));
    expect(static fn() => $oversized->parse(1))
        ->toThrow(WebSocketProtocolException::class, 'payload exceeds');
}

/**
 * @throws \Throwable
 */
function runwireWebSocketFrameParserCase05(): void
{
    $budget = new ByteBudget(32);
    $parser = new WebSocketFrameParser(
        new WebSocketOptions(maxFramePayloadBytes: 16, maxMessageBytes: 32, maxBufferedBytes: 64),
        $budget,
    );

    $parser->append(maskedWebSocketFrame(0x1, 'hello'));
    expect($budget->used())->toBeGreaterThan(0);

    $parser->parse(1);
    expect($budget->used())->toBe(0);

    $parser->append(str_repeat('x', 32));
    expect(static fn() => $parser->append('y'))
        ->toThrow(WebSocketProtocolException::class, 'byte budget');
}

/**
 * @throws \Throwable
 */
function runwireWebSocketFrameParserCase06(): void
{
    $options = new WebSocketOptions();
    $serverParser = new WebSocketFrameParser($options);
    $serverParser->append("\x81\x01x");
    expect(static fn() => $serverParser->parse(1))
        ->toThrow(WebSocketProtocolException::class, 'must be masked');

    $clientParser = new WebSocketFrameParser($options, expectMasked: false);
    $clientParser->append(maskedWebSocketFrame(0x1, 'masked-from-server'));
    expect(static fn() => $clientParser->parse(1))
        ->toThrow(WebSocketProtocolException::class, 'must not be masked');

    $valid = new WebSocketFrameParser($options, expectMasked: false);
    $valid->append(WebSocketWireCodec::frame(0x1, 'clear-from-server'));
    expect($valid->parse(1)[0]->payload)->toBe('clear-from-server');
}

/**
 * @throws \Throwable
 */
function runwireWebSocketFrameParserCase07(): void
{
    $budget = new ByteBudget(256);
    $parser = new WebSocketFrameParser(
        new WebSocketOptions(maxFramePayloadBytes: 64, maxMessageBytes: 128, maxBufferedBytes: 256),
        $budget,
    );
    $parser->append("\x09\x80\x01\x02\x03\x04");
    expect(fn() => $parser->parse(1))->toThrow(WebSocketProtocolException::class);
    expect($budget->used())->toBe(6);

    $parser->discardBuffered();
    expect($budget->used())->toBe(0)
        ->and($parser->bufferedBytes())->toBe(0);

    $parser->append(WebSocketWireCodec::clientFrame(0x1, 'ready'));
    expect($parser->parse(1)[0]->payload)->toBe('ready')
        ->and($budget->used())->toBe(0);
}

it('uses identical minimal length encoding for both wire directions while preserving masking', function (int $length, string $encoded): void {
    $payload = str_repeat('x', $length);
    $server = WebSocketWireCodec::frame(0x2, $payload);
    $client = WebSocketWireCodec::clientFrame(0x2, $payload);
    $headerBytes = 1 + strlen($encoded);

    expect($server)->toBe("\x82" . $encoded . $payload)
        ->and($client[0])->toBe("\x82")
        ->and(ord($client[1]))->toBe(ord($encoded[0]) | 0x80)
        ->and(substr($client, 2, $headerBytes - 2))->toBe(substr($encoded, 1));
    $mask = substr($client, $headerBytes, 4);
    expect(substr($client, $headerBytes + 4) ^ str_repeat($mask, intdiv($length + 3, 4)))->toBe($payload);
})->with([
    [0, "\x00"],
    [125, "\x7D"],
    [126, "\x7E\x00\x7E"],
    [65_535, "\x7E\xFF\xFF"],
    [65_536, "\x7F\x00\x00\x00\x00\x00\x01\x00\x00"],
]);
