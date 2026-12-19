<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Http1\Http1Connection;
use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\WebSocket\Internal\WebSocketCompressedFrame;
use Infocyph\Runwire\WebSocket\Internal\WebSocketDeflate;
use Infocyph\Runwire\WebSocket\Internal\WebSocketFrameParser;
use Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use Infocyph\Runwire\WebSocket\WebSocketUpgrade;
use InvalidArgumentException;
use RuntimeException;

/**
 *
 * @throws \InvalidArgumentException
 */
function runwireWsClientFrame(int $opcode, string $payload, bool $fin = true, bool $masked = true): string
{
    if ($opcode < 0 || $opcode > 15) {
        throw new InvalidArgumentException('WebSocket fixture opcode must fit four bits.');
    }
    $mask = "\x12\x34\x56\x78";
    $length = strlen($payload);
    $first = ($fin ? 0x80 : 0x00) + $opcode;
    $maskBit = $masked ? 0x80 : 0x00;

    if ($length < 126) {
        $head = chr($first) . chr($maskBit + $length);
    } elseif ($length <= 65_535) {
        $head = chr($first) . chr($maskBit | 126) . pack('n', $length);
    } else {
        $head = chr($first) . chr($maskBit | 127) . pack('NN', 0, $length);
    }

    if (!$masked) {
        return $head . $payload;
    }

    $wire = $payload;
    for ($index = 0; $index < $length; ++$index) {
        $wire[$index] = $wire[$index] ^ substr($mask, $index & 3, 1);
    }

    return $head . $mask . $wire;
}

function runwireWsHandshake(string $headers = '', string $frames = ''): string
{
    return "GET /ws HTTP/1.1\r\n"
        . "Host: localhost\r\n"
        . "Upgrade: websocket\r\n"
        . "Connection: keep-alive, Upgrade\r\n"
        . "Sec-WebSocket-Version: 13\r\n"
        . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
        . $headers
        . "\r\n"
        . $frames;
}

/**
 * @return array{head: string, frames: list<array{opcode: int, payload: string}>}
 * @throws \RuntimeException
 */
function runwireWsParseServerWire(string $wire): array
{
    $separator = strpos($wire, "\r\n\r\n");
    if ($separator === false) {
        return ['head' => $wire, 'frames' => []];
    }

    $head = substr($wire, 0, $separator + 4);
    $buffer = substr($wire, $separator + 4);
    $frames = [];

    while (strlen($buffer) >= 2) {
        $first = ord($buffer[0]);
        $second = ord($buffer[1]);
        if (($second & 0x80) !== 0) {
            throw new RuntimeException('Server WebSocket frames must not be masked.');
        }

        $opcode = $first & 0x0f;
        $indicator = $second & 0x7f;
        $size = runwireWsServerFrameLength($buffer, $indicator);
        if ($size === null) {
            break;
        }
        [$offset, $length] = $size;

        if (strlen($buffer) < $offset + $length) {
            break;
        }

        $frames[] = [
            'opcode' => $opcode,
            'payload' => substr($buffer, $offset, $length),
        ];
        $buffer = substr($buffer, $offset + $length);
    }

    return ['head' => $head, 'frames' => $frames];
}

/**
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 * @throws \RuntimeException
 * @throws \LogicException
 * @throws \Throwable
 */
function runwireWsExchange(
    string $clientWire,
    callable $handler,
    ?ConnectionLimits $connectionLimits = null,
    float $timeout = 0.25,
    ?ByteBudget $budget = null,
): string {
    [$server, $client] = runwireWebSocketIntegrationTestSocketPair();
    \PHPUnit\Framework\Assert::assertSame('stream', get_resource_type($server));
    \PHPUnit\Framework\Assert::assertSame('stream', get_resource_type($client));

    $loop = new SelectLoop();
    $connection = new Connection($loop, $server, $connectionLimits ?? new ConnectionLimits(), bufferBudget: $budget);
    new Http1Connection($loop, $connection, new Http1Limits(), $handler);
    $connection->onClose(static function () use ($loop): void {
        $loop->stop();
    });

    fwrite($client, $clientWire);
    $loop->delay($timeout, static function () use ($loop): void {
        $loop->stop();
    });
    $loop->run();

    stream_set_blocking($client, false);
    $wire = stream_get_contents($client);
    if ($connection->closeReason() === null) {
        $connection->abort();
    }
    fclose($client);

    return is_string($wire) ? $wire : '';
}

it('upgrades HTTP1, negotiates a subprotocol, and echoes a pipelined text frame', function (): void {
    $messages = [];
    $wire = runwireWsExchange(
        runwireWsHandshake(
            "Origin: https://example.test\r\nSec-WebSocket-Protocol: chat, superchat\r\n",
            runwireWsClientFrame(0x1, 'hello'),
        ),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$messages): void {
            $session = WebSocketUpgrade::accept(
                $request,
                $writer,
                originPolicy: static fn(string $origin): bool => $origin === 'https://example.test',
                subprotocol: 'chat',
                options: new WebSocketOptions(
                    heartbeatIntervalSeconds: 1.0,
                    idleTimeoutSeconds: 2.0,
                    closeTimeoutSeconds: 0.02,
                ),
            );
            \PHPUnit\Framework\Assert::assertInstanceOf(WebSocketSession::class, $session);
            $session->onMessage(static function (WebSocketSession $session, $message) use (&$messages): void {
                $messages[] = $message->data;
                $session->sendText('echo:' . $message->data);
                $session->close(1000, 'done');
            });
        },
    );

    $parsed = runwireWsParseServerWire($wire);
    expect($parsed['head'])->toContain('HTTP/1.1 101 Switching Protocols')
        ->and($parsed['head'])->toContain('sec-websocket-accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=')
        ->and($parsed['head'])->toContain('sec-websocket-protocol: chat')
        ->and($messages)->toBe(['hello'])
        ->and($parsed['frames'][0]['opcode'])->toBe(0x1)
        ->and($parsed['frames'][0]['payload'])->toBe('echo:hello')
        ->and($parsed['frames'][1]['opcode'])->toBe(0x8);
});

it('requires an explicit origin policy for browser-originated upgrades', function (): void {
    $wire = runwireWsExchange(
        runwireWsHandshake("Origin: https://example.test\r\n"),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect(WebSocketUpgrade::accept($request, $writer))->toBeNull();
        },
    );

    expect($wire)->toStartWith('HTTP/1.1 403 Forbidden');
});

it('closes with protocol error for unmasked client frames', function (): void {
    $wire = runwireWsExchange(
        runwireWsHandshake('', runwireWsClientFrame(0x1, 'bad', masked: false)),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $session = WebSocketUpgrade::accept(
                $request,
                $writer,
                options: new WebSocketOptions(
                    heartbeatIntervalSeconds: 1.0,
                    idleTimeoutSeconds: 2.0,
                    closeTimeoutSeconds: 0.02,
                ),
            );
            $session?->onMessage(static function (): void {});
        },
    );

    $frames = runwireWsParseServerWire($wire)['frames'];
    $close = array_find($frames, static fn(array $frame): bool => $frame['opcode'] === 0x8);
    \PHPUnit\Framework\Assert::assertNotNull($close);
    $code = runwireWsUnpackInt('nvalue', substr($close['payload'], 0, 2));
    expect($code)->toBe(1002);
});

it('reassembles fragmented messages while answering interleaved ping frames', function (): void {
    $messages = [];
    $frames = runwireWsClientFrame(0x1, 'hel', false)
        . runwireWsClientFrame(0x9, 'p')
        . runwireWsClientFrame(0x0, 'lo');

    $wire = runwireWsExchange(
        runwireWsHandshake('', $frames),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$messages): void {
            $session = WebSocketUpgrade::accept(
                $request,
                $writer,
                options: new WebSocketOptions(
                    heartbeatIntervalSeconds: 1.0,
                    idleTimeoutSeconds: 2.0,
                    closeTimeoutSeconds: 0.02,
                ),
            );
            $session?->onMessage(static function (WebSocketSession $session, $message) use (&$messages): void {
                $messages[] = $message->data;
                $session->sendText($message->data);
                $session->close();
            });
        },
    );

    $serverFrames = runwireWsParseServerWire($wire)['frames'];
    expect($messages)->toBe(['hello'])
        ->and($serverFrames[0]['opcode'])->toBe(0xA)
        ->and($serverFrames[0]['payload'])->toBe('p')
        ->and($serverFrames[1]['opcode'])->toBe(0x1)
        ->and($serverFrames[1]['payload'])->toBe('hello');
});

it('enforces fragmented-message ceilings and idle close deadlines', function (): void {
    $oversized = runwireWsClientFrame(0x2, str_repeat('a', 15), false)
        . runwireWsClientFrame(0x0, str_repeat('b', 10));

    $wire = runwireWsExchange(
        runwireWsHandshake('', $oversized),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $session = WebSocketUpgrade::accept(
                $request,
                $writer,
                options: new WebSocketOptions(
                    maxFramePayloadBytes: 16,
                    maxMessageBytes: 20,
                    maxBufferedBytes: 64,
                    heartbeatIntervalSeconds: 1.0,
                    idleTimeoutSeconds: 2.0,
                    closeTimeoutSeconds: 0.02,
                ),
            );
            $session?->onMessage(static function (): void {});
        },
    );

    $close = array_find(
        runwireWsParseServerWire($wire)['frames'],
        static fn(array $frame): bool => $frame['opcode'] === 0x8,
    );
    \PHPUnit\Framework\Assert::assertNotNull($close);
    $code = runwireWsUnpackInt('nvalue', substr($close['payload'], 0, 2));
    expect($code)->toBe(1009);

    $idleWire = runwireWsExchange(
        runwireWsHandshake(),
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            WebSocketUpgrade::accept(
                $request,
                $writer,
                options: new WebSocketOptions(
                    heartbeatIntervalSeconds: 0.01,
                    idleTimeoutSeconds: 0.03,
                    closeTimeoutSeconds: 0.02,
                ),
            );
        },
        timeout: 0.12,
    );
    $idleClose = array_find(
        runwireWsParseServerWire($idleWire)['frames'],
        static fn(array $frame): bool => $frame['opcode'] === 0x8,
    );
    \PHPUnit\Framework\Assert::assertNotNull($idleClose);
    $idleCode = runwireWsUnpackInt('nvalue', substr($idleClose['payload'], 0, 2));
    expect($idleCode)->toBe(1001);
});

/**
 * @return array{resource, resource}
 * @throws \RuntimeException
 */
function runwireWebSocketIntegrationTestSocketPair(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false || !isset($pair[0], $pair[1])) {
        throw new \RuntimeException('Unable to create a complete test socket pair.');
    }

    return [$pair[0], $pair[1]];
}

/**
 * @return array{int,int}|null
 * @throws RuntimeException
 */
function runwireWsServerFrameLength(string $buffer, int $indicator): ?array
{
    $offset = 2;
    if ($indicator < 126) {
        $length = $indicator;
    } elseif ($indicator === 126) {
        if (strlen($buffer) < 4) {
            return null;
        }
        $length = runwireWsUnpackInt('nvalue', substr($buffer, 2, 2));
        $offset = 4;
    } else {
        if (strlen($buffer) < 10) {
            return null;
        }
        $upper = runwireWsUnpackInt('Nvalue', substr($buffer, 2, 4));
        if ($upper !== 0) {
            throw new RuntimeException('Test parser does not accept oversized server frames.');
        }
        $length = runwireWsUnpackInt('Nvalue', substr($buffer, 6, 4));
        $offset = 10;
    }

    return [$offset, $length];
}

/**
 *
 * @throws \PHPUnit\Framework\Exception
  * @throws \PHPUnit\Framework\ExpectationFailedException
 */
function runwireWsUnpackInt(string $format, string $bytes): int
{
    $decoded = unpack($format, $bytes);
    $value = is_array($decoded) ? ($decoded['value'] ?? null) : null;
    \PHPUnit\Framework\Assert::assertIsInt($value);

    return $value;
}

it('declines permessage-deflate and rejects RSV1 data without negotiated compression', function (): void {
    $received = 0;
    $frame = runwireWsClientFrame(0x1, 'not-compressed');
    $frame[0] = "\xc1";
    $wire = runwireWsExchange(
        runwireWsHandshake("Sec-WebSocket-Extensions: permessage-deflate; client_no_context_takeover\r\n", $frame),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$received): void {
            $session = WebSocketUpgrade::accept(
                $request,
                $writer,
                options: new WebSocketOptions(heartbeatIntervalSeconds: 1.0, idleTimeoutSeconds: 2.0, closeTimeoutSeconds: 0.02),
            );
            $session?->onMessage(static function () use (&$received): void {
                ++$received;
            });
        },
    );
    $parsed = runwireWsParseServerWire($wire);
    $close = array_find($parsed['frames'], static fn(array $frame): bool => $frame['opcode'] === 0x8);
    \PHPUnit\Framework\Assert::assertNotNull($close);
    expect($parsed['head'])->toContain('HTTP/1.1 101 Switching Protocols')
        ->and(strtolower($parsed['head']))->not->toContain('sec-websocket-extensions:')
        ->and($received)->toBe(0)
        ->and(runwireWsUnpackInt('nvalue', substr($close['payload'], 0, 2)))->toBe(1002);
});

it('streams fragmented UTF-8 messages with provisional chunks and interleaved ping', function (): void {
    $chunks = [];
    $wire = runwireWsExchange(
        runwireWsHandshake('', runwireWsClientFrame(0x1, "\xE2", false)
            . runwireWsClientFrame(0x9, 'ping')
            . runwireWsClientFrame(0x0, "\x82\xAC", true)),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$chunks): void {
            $session = WebSocketUpgrade::accept($request, $writer);
            \PHPUnit\Framework\Assert::assertInstanceOf(WebSocketSession::class, $session);
            $session->onMessageChunk(static function (WebSocketSession $owner, string $bytes, bool $binary, bool $final) use (&$chunks): void {
                $chunks[] = [$bytes, $binary, $final];
                $owner->sendMessageFragment($bytes, $binary, $final);
            });
        },
    );
    expect($chunks)->toBe([["\xE2", false, false], ["\x82\xAC", false, true]])
        ->and(runwireWsParseServerWire($wire)['frames'])->toBe([
            ['opcode' => 0x1, 'payload' => "\xE2"],
            ['opcode' => 0xA, 'payload' => 'ping'],
            ['opcode' => 0x0, 'payload' => "\x82\xAC"],
        ]);
});

it('never commits a streamed text message with invalid final UTF-8', function (): void {
    $finals = [];
    $wire = runwireWsExchange(
        runwireWsHandshake('', runwireWsClientFrame(0x1, "\xE2", false)
            . runwireWsClientFrame(0x0, 'x')),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$finals): void {
            $session = WebSocketUpgrade::accept($request, $writer);
            \PHPUnit\Framework\Assert::assertInstanceOf(WebSocketSession::class, $session);
            $session->onMessageChunk(
                static function (WebSocketSession $owner, string $bytes, bool $binary, bool $final) use (&$finals): void {
                    $finals[] = [$owner->isClosed(), $bytes, $binary, $final];
                },
            );
        },
    );
    expect($finals)->toBe([[false, "\xE2", false, false]]);
    $frames = runwireWsParseServerWire($wire)['frames'];
    expect($frames[0]['opcode'])->toBe(0x8)
        ->and(substr($frames[0]['payload'], 0, 2))->toBe(pack('n', 1007));
});

it('enforces the whole streamed message limit before emitting an excessive final chunk', function (): void {
    $chunks = [];
    $wire = runwireWsExchange(
        runwireWsHandshake('', runwireWsClientFrame(0x2, str_repeat('a', 16), false)
            . runwireWsClientFrame(0x0, str_repeat('b', 16), false)
            . runwireWsClientFrame(0x0, 'c')),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$chunks): void {
            $session = WebSocketUpgrade::accept($request, $writer, options: new WebSocketOptions(
                maxFramePayloadBytes: 16,
                maxMessageBytes: 32,
                maxBufferedBytes: 128,
            ));
            \PHPUnit\Framework\Assert::assertInstanceOf(WebSocketSession::class, $session);
            $session->onMessageChunk(static function (WebSocketSession $owner, string $bytes, bool $binary, bool $final) use (&$chunks): void {
                $chunks[] = [$owner->isClosed(), strlen($bytes), $binary, $final];
            });
        },
    );
    expect($chunks)->toBe([[false, 16, true, false], [false, 16, true, false]]);
    $frames = runwireWsParseServerWire($wire)['frames'];
    expect($frames[0]['opcode'])->toBe(0x8)
        ->and(substr($frames[0]['payload'], 0, 2))->toBe(pack('n', 1009));
});

it('negotiates bounded deflate and handles a fragmented RFC message with interleaved control', function (): void {
    $compressed = "\xf2\x48\xcd\xc9\xc9\x07\x00";
    $first = runwireWsClientFrame(0x1, substr($compressed, 0, 3), false);
    $first[0] = chr(ord($first[0]) | 0x40);
    $frames = $first . runwireWsClientFrame(0x9, 'ping')
        . runwireWsClientFrame(0x0, substr($compressed, 3))
        . runwireWsClientFrame(0x8, pack('n', 1000));
    $messages = [];
    $wire = runwireWsExchange(
        runwireWsHandshake('Sec-WebSocket-Extensions: ' . WebSocketDeflate::OFFER . "\r\n", $frames),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$messages): void {
            $session = WebSocketUpgrade::accept($request, $writer, options: (new WebSocketOptions())->withCompression(true));
            \PHPUnit\Framework\Assert::assertInstanceOf(WebSocketSession::class, $session);
            expect($session->compressionNegotiated())->toBeTrue();
            $session->onMessage(static function (WebSocketSession $session, WebSocketMessage $message) use (&$messages): void {
                $messages[] = $message->data;
                expect($session->sendCompressedText('echo:' . $message->data)->accepted())->toBeTrue();
            });
        },
    );

    expect($messages)->toBe(['Hello'])->and($wire)->toContain('sec-websocket-extensions: ' . WebSocketDeflate::OFFER);
    $headEnd = strpos($wire, "\r\n\r\n");
    \PHPUnit\Framework\Assert::assertIsInt($headEnd);
    $parser = new WebSocketFrameParser((new WebSocketOptions())->withCompression(true), expectMasked: false);
    $parser->append(substr($wire, $headEnd + 4));
    $frames = $parser->parse(8);
    expect($frames)->toHaveCount(3)
        ->and($frames[0]->opcode)->toBe(0xA)
        ->and($frames[0])->not->toBeInstanceOf(WebSocketCompressedFrame::class)
        ->and($frames[1]->opcode)->toBe(0x1)
        ->and($frames[1])->toBeInstanceOf(WebSocketCompressedFrame::class)
        ->and((new WebSocketDeflate(256, 512))->decode($frames[1]->payload, true))->toBe('echo:Hello')
        ->and($frames[2]->opcode)->toBe(0x8);
});

it('compresses only opted-in complete messages when the peer negotiated deflate', function (bool $negotiated): void {
    $payload = str_repeat('public websocket data ', 32);
    $offer = $negotiated ? 'Sec-WebSocket-Extensions: ' . WebSocketDeflate::OFFER . "\r\n" : '';
    $wire = runwireWsExchange(
        runwireWsHandshake($offer, runwireWsClientFrame(0x8, pack('n', 1000))),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($payload, $negotiated): void {
            $session = WebSocketUpgrade::accept($request, $writer, options: (new WebSocketOptions())->withCompression(true));
            \PHPUnit\Framework\Assert::assertInstanceOf(WebSocketSession::class, $session);
            expect($session->compressionNegotiated())->toBe($negotiated)
                ->and($session->sendMessage(new WebSocketMessage($payload), compressionEligible: true)->accepted())->toBeTrue()
                ->and($session->sendMessage(new WebSocketMessage($payload, binary: true))->accepted())->toBeTrue()
                ->and($session->sendMessage(new WebSocketMessage('small'), compressionEligible: true)->accepted())->toBeTrue();
        },
    );
    $headEnd = strpos($wire, "\r\n\r\n");
    \PHPUnit\Framework\Assert::assertIsInt($headEnd);
    $parser = new WebSocketFrameParser((new WebSocketOptions())->withCompression($negotiated), expectMasked: false);
    $parser->append(substr($wire, $headEnd + 4));
    $frames = $parser->parse(8);

    expect($frames)->toHaveCount(4)
        ->and($frames[0] instanceof WebSocketCompressedFrame)->toBe($negotiated)
        ->and($frames[1])->not->toBeInstanceOf(WebSocketCompressedFrame::class)
        ->and($frames[1]->opcode)->toBe(0x2)
        ->and($frames[1]->payload)->toBe($payload)
        ->and($frames[2])->not->toBeInstanceOf(WebSocketCompressedFrame::class)
        ->and($frames[2]->payload)->toBe('small');
    $received = $negotiated ? (new WebSocketDeflate(1024, 1024))->decode($frames[0]->payload, true) : $frames[0]->payload;
    expect($received)->toBe($payload);
})->with([true, false]);

it('bounds outbound codec workspace and preserves raw sends under worker pressure', function (bool $capacity): void {
    $budget = new ByteBudget($capacity ? 1_048_576 : 65_536);
    $payload = str_repeat('public websocket data ', 32);
    $wire = runwireWsExchange(
        runwireWsHandshake('Sec-WebSocket-Extensions: ' . WebSocketDeflate::OFFER . "\r\n", runwireWsClientFrame(0x8, pack('n', 1000))),
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($payload, $capacity): void {
            $session = WebSocketUpgrade::accept($request, $writer, options: (new WebSocketOptions())->withCompression(true));
            \PHPUnit\Framework\Assert::assertInstanceOf(WebSocketSession::class, $session);
            expect($session->sendCompressedText($payload)->state)->toBe($capacity ? WriteState::ACCEPTED : WriteState::REJECTED_LIMIT)
                ->and($session->sendMessage(new WebSocketMessage($payload), compressionEligible: true)->accepted())->toBeTrue();
        },
        budget: $budget,
    );
    $headEnd = strpos($wire, "\r\n\r\n");
    \PHPUnit\Framework\Assert::assertIsInt($headEnd);
    $parser = new WebSocketFrameParser(new WebSocketOptions()->withCompression(true), expectMasked: false);
    $parser->append(substr($wire, $headEnd + 4));
    $frames = $parser->parse(8);
    expect($frames)->toHaveCount($capacity ? 3 : 2)
        ->and($budget->used())->toBe(0)
        ->and($frames[0] instanceof WebSocketCompressedFrame)->toBe($capacity);
    $decoded = $capacity ? new WebSocketDeflate(1024, 1024)->decode($frames[0]->payload, true) : $frames[0]->payload;
    expect($decoded)->toBe($payload);
})->with([false, true]);

it('accepts raw RFC BFINAL framing and rejects native inflate expansion or corruption', function (): void {
    expect((new WebSocketDeflate(10, 32))->decode("\xf3\x48\xcd\xc9\xc9\x07\x00\x00", true))->toBe('Hello');
    expect((new WebSocketDeflate(0, 16))->decode("\x00", true))->toBe('');
    $encoded = WebSocketDeflate::encode(str_repeat('a', 4096));
    expect(fn() => (new WebSocketDeflate(256, 4096))->decode($encoded, true))->toThrow(WebSocketProtocolException::class)
        ->and(fn() => (new WebSocketDeflate(256, 4096))->decode("\xff\xff\xff", true))->toThrow(WebSocketProtocolException::class);
});

it('does not permit RSV1 on a continuation or control frame even with deflate enabled', function (): void {
    foreach ([0x0, 0x9] as $opcode) {
        $parser = new WebSocketFrameParser((new WebSocketOptions())->withCompression(true));
        $wire = runwireWsClientFrame($opcode, 'x');
        $wire[0] = chr(ord($wire[0]) | 0x40);
        $parser->append($wire);
        expect(fn() => $parser->parse(1))->toThrow(WebSocketProtocolException::class);
    }
});

it('reserves and retires one native deflate context under shared worker admission', function (): void {
    $budget = new ByteBudget(131_200);
    $decoder = new WebSocketDeflate(64, 128, $budget);
    expect($budget->used())->toBe(131_072);
    expect(fn() => new WebSocketDeflate(64, 128, $budget))->toThrow(WebSocketProtocolException::class);
    expect($decoder->decode("\xf2\x48\xcd\xc9\xc9\x07\x00", true))->toBe('Hello')
        ->and($budget->used())->toBe(0);
});
