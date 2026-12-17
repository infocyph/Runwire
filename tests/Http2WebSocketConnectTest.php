<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\Http2\PeerSettings;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\HeaderValidationException;
use Infocyph\Runwire\Http\Internal\RequestHeaderValidator;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\WebSocket\Internal\WebSocketWireCodec;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use Infocyph\Runwire\WebSocket\WebSocketUpgrade;

require_once __DIR__ . '/Support/Http2TestSupport.php';

/** @return list<array{string,string}> */
function extendedConnectFields(string $origin = 'https://allowed.test'): array
{
    return [
        [':method', 'CONNECT'],
        [':protocol', 'websocket'],
        [':scheme', 'http'],
        [':authority', 'example.test'],
        [':path', '/ws'],
        ['sec-websocket-version', '13'],
        ['sec-websocket-protocol', 'echo'],
        ['origin', $origin],
    ];
}

/**
 * @param list<array{string,string}> $fields
 * @throws \InvalidArgumentException
 */
function extendedConnectHead(int $id, array $fields, bool $end = false): string
{
    return FrameWriter::encode(new Frame(FrameType::HEADERS->value, $end ? 0x5 : 0x4, $id, new Encoder()->encode($fields)));
}

it('validates explicit extended CONNECT without permitting other pseudo-header combinations', /**
 * @throws \InvalidArgumentException
 */ function (): void {
    $validator = RequestHeaderValidator::webSocketConnect();
    $fields = extendedConnectFields();
    $head = $validator->request($fields);
    $default = new Http2Limits();
    $enabled = $default->withWebSocketConnect();
    expect($default->webSocketConnectEnabled())->toBeFalse()
        ->and($enabled->webSocketConnectEnabled())->toBeTrue()
        ->and(PeerSettings::local($enabled)[PeerSettings::ENABLE_CONNECT_PROTOCOL])->toBe(1)
        ->and($head->target)->toBe('/ws')
        ->and($head->headers->first('host'))->toBe('example.test')
        ->and($head->webSocketScheme())->toBe('http');
    foreach ([0, 2, 3, 4] as $index) {
        $invalid = $fields;
        unset($invalid[$index]);
        expect(fn() => $validator->request(array_values($invalid)))->toThrow(HeaderValidationException::class);
    }
    $invalid = $fields;
    $invalid[1] = [':protocol', 'unknown'];
    expect(fn() => $validator->request(array_values($invalid)))->toThrow(HeaderValidationException::class);
    expect(fn() => $validator->request([...$fields, ['content-length', '0']]))->toThrow(HeaderValidationException::class);
    expect(fn() => $validator->request([...$fields, [':protocol', 'websocket']]))->toThrow(HeaderValidationException::class);
});

it('echoes bounded WebSocket DATA and closes only its owning H2 stream while rejecting origin and isolating reset', function (): void {
    $closed = [];
    $wire = runwireH2ClientPrelude()
        . extendedConnectHead(1, extendedConnectFields())
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0, 1, WebSocketWireCodec::clientFrame(0x1, 'hello')))
        . runwireH2Headers(3, '/sibling')
        . extendedConnectHead(5, extendedConnectFields())
        . FrameWriter::encode(FrameWriter::rstStream(5, ErrorCode::CANCEL))
        . extendedConnectHead(7, extendedConnectFields('https://denied.test'))
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 7))
        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, WebSocketWireCodec::clientFrame(0x8, pack('n', 1000))));
    [$response, $owner] = runwireH2Exchange($wire, static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$closed): void {
        if ($request->target === '/sibling') {
            $writer->end('sibling-ok');

            return;
        }
        $session = WebSocketUpgrade::accept(
            $request,
            $writer,
            static fn(string $origin): bool => $origin === 'https://allowed.test',
            'echo',
        );
        if ($session === null) {
            return;
        }
        $session->onMessage(static function (WebSocketSession $session, WebSocketMessage $message): void {
            $session->sendText($message->data);
        });
        $session->onClose(static function (WebSocketSession $session, int $code) use (&$closed): void {
            expect($session->isClosed())->toBeTrue();
            $closed[] = $code;
        });
    }, new Http2Limits()->withWebSocketConnect());
    $decoder = new Decoder();
    $headers = [];
    $bodies = [];
    $end = [];
    foreach (runwireH2Frames($response) as $frame) {
        if ($frame->knownType() === FrameType::HEADERS) {
            $headers[$frame->streamId] = $decoder->decode($frame->payload);
        }
        if ($frame->knownType() === FrameType::DATA) {
            $bodies[$frame->streamId] = ($bodies[$frame->streamId] ?? '') . $frame->payload;
        }
        if (($frame->knownType() === FrameType::HEADERS || $frame->knownType() === FrameType::DATA) && $frame->hasFlag(0x1)) {
            $end[] = $frame->streamId;
        }
        expect($frame->knownType())->not->toBe(FrameType::GOAWAY);
    }
    expect($headers[1])->toContain([':status', '200'], ['sec-websocket-protocol', 'echo'])
        ->and($headers[7])->toContain([':status', '403'])
        ->and($bodies[1])->toBe(WebSocketWireCodec::frame(0x1, 'hello') . WebSocketWireCodec::frame(0x8, pack('n', 1000)))
        ->and($bodies[3])->toBe('sibling-ok')
        ->and($end)->toContain(1, 3, 7)
        ->and($closed)->toBe([1006, 1000])
        ->and($owner->activeStreams())->toBe(0);
});
