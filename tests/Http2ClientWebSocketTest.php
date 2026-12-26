<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http2MultiplexConnection;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameParser;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\PeerSettings;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\WebSocket\Internal\WebSocketWireCodec;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use RuntimeException;
use Throwable;

/**
 * @param list<array{string,string}> $pairs
 * @throws \InvalidArgumentException
 */
function webSocketClientPeerHead(Encoder $encoder, int $stream, array $pairs, bool $end = false): string
{
    return FrameWriter::encode(new Frame(FrameType::HEADERS->value, $end ? 0x5 : 0x4, $stream, $encoder->encode($pairs)));
}

it('owns an outbound H2 WebSocket and an HTTP sibling independently', function (string $mode): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    VerifiedOutboundTlsPeers::register($connection, 'example.test');
    $cancel = new CancellationSource();
    $encoder = new Encoder();
    $decoder = new Decoder();
    $frames = new FrameParser();
    $requests = [];
    $masked = '';
    $prefix = '';
    $endSeen = false;
    $socketReady = false;
    $wireWatcher = $loop->onReadable($peer, static function () use (
        $peer, $frames, $encoder, $decoder, $mode, &$requests, &$masked, &$prefix, &$endSeen, &$socketReady,
    ): void {
        $chunk = fread($peer, 32_768);
        if (!is_string($chunk) || $chunk === '') {
            return;
        }
        if (!$socketReady) {
            $prefix .= $chunk;
            if (strlen($prefix) < strlen(Http2Connection::CLIENT_PREFACE)) {
                return;
            }
            $socketReady = true;
            $chunk = substr($prefix, strlen(Http2Connection::CLIENT_PREFACE));
            $settings = $mode === 'unsupported' ? [] : [PeerSettings::ENABLE_CONNECT_PROTOCOL => 1];
            fwrite($peer, FrameWriter::encode(FrameWriter::settings($settings)));
        }
        foreach ($frames->push($chunk) as $frame) {
            if ($frame->knownType() === FrameType::HEADERS) {
                $head = $decoder->decode($frame->payload);
                $requests[$frame->streamId] = [$head, $frame->hasFlag(0x1)];
                if (in_array([':method', 'GET'], $head, true)) {
                    if ($mode === 'goaway') {
                        fwrite($peer, FrameWriter::encode(FrameWriter::goAway($frame->streamId, ErrorCode::NO_ERROR)));
                    }
                    fwrite($peer, webSocketClientPeerHead($encoder, $frame->streamId, [[':status', '200']])
                        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, $frame->streamId, 'sibling')));
                } elseif ($mode === 'reject') {
                    fwrite($peer, webSocketClientPeerHead($encoder, 1, [[':status', '403']], true));
                } elseif ($mode !== 'deadline') {
                    fwrite($peer, webSocketClientPeerHead($encoder, 1, [[':status', '200'], ['sec-websocket-protocol', 'echo']]));
                    if ($mode === 'reset') {
                        fwrite($peer, FrameWriter::encode(FrameWriter::rstStream(1, ErrorCode::CANCEL)));
                    }
                }
            }
            if ($frame->knownType() !== FrameType::DATA || $frame->streamId !== 1) {
                continue;
            }
            $masked .= $frame->payload;
            $endSeen = $frame->hasFlag(0x1);
            if (strlen($masked) === 8 && in_array($mode, ['echo', 'goaway'], true)) {
                $reply = WebSocketWireCodec::frame(0x1, 'hello') . WebSocketWireCodec::frame(0x8, pack('n', 1000));
                fwrite($peer, FrameWriter::encode(new Frame(FrameType::DATA->value, 0x8, 1, "\x01" . substr($reply, 0, 3) . "\x00"))
                    . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, substr($reply, 3))));
            }
        }
    });

    $session = null;
    $messages = [];
    $completion = [];
    $sibling = '';
    $mux = new Http2MultiplexConnection($loop, $connection, static function (Http2MultiplexConnection $owner) use (
        $mode, $cancel, $loop, &$session, &$messages, &$completion, &$sibling,
    ): void {
        $open = static function (WebSocketSession $handle) use ($mode, $cancel, $loop, &$session, &$messages): void {
            $session = $handle;
            $handle->onMessage(static function (WebSocketSession $source, WebSocketMessage $message) use (&$messages): void {
                expect($source->subprotocol())->toBe('echo');
                $messages[] = $message->data;
            });
            if ($mode === 'cancel') {
                $loop->delay(0.1, static function () use ($cancel): void {
                    $cancel->cancel(CancellationReason::HOST_CANCELLED);
                });
            }
            if (in_array($mode, ['echo', 'goaway'], true)) {
                expect($handle->sendText('hi')->accepted())->toBeTrue();
            }
        };
        $complete = static function (?Throwable $error) use (&$completion): void {
            $completion['ws'] = $error;
        };
        $request = new ClientRequest(
            'CONNECT',
            'https://example.test/socket?peer=echo',
            cancellation: $cancel->token(),
            deadline: RequestDeadline::afterSeconds(0.05, hrtime(true)),
        );
        if ($mode === 'unsupported') {
            expect($owner->webSocketConnectAvailable())->toBeFalse();
            expect(fn() => $owner->openWebSocket($request, $open, $complete, ['echo']))->toThrow(RuntimeException::class);
        } else {
            expect($owner->webSocketConnectAvailable())->toBeTrue();
            $foreign = new ClientRequest('CONNECT', 'https://other.test/socket');
            expect(fn() => $owner->openWebSocket($foreign, $open, $complete))->toThrow(\InvalidArgumentException::class);
            expect($owner->openWebSocket($request, $open, $complete, ['echo']))->toBe(1);
        }
        $owner->request(
            new ClientRequest('GET', 'https://example.test/sibling'),
            static function (): void {},
            static function (string $part) use (&$sibling): void {
                $sibling .= $part;
            },
            static function (?Throwable $error) use (&$completion): void {
                $completion['http'] = $error;
            },
        );
    });
    $watchdog = $loop->delay(0.25, $loop->stop(...));
    $mux->start();
    try {
        $loop->run();
        expect($sibling)->toBe('sibling')
            ->and($completion)->toHaveKey('http', null)
            ->and($mux->activeCount())->toBe(0)
            ->and($mux->closed())->toBe($mode === 'goaway')
            ->and($cancel->token()->subscriptionCount())->toBe(0);
        if ($mode === 'unsupported') {
            expect($requests)->toHaveCount(1)
                ->and($completion)->not->toHaveKey('ws');
        } else {
            expect($requests[1][0])->toContain(
                [':method', 'CONNECT'], [':protocol', 'websocket'], [':scheme', 'https'],
                [':authority', 'example.test'], [':path', '/socket?peer=echo'], ['sec-websocket-version', '13'],
            )->and($requests[1][1])->toBeFalse();
        }
        if (in_array($mode, ['echo', 'goaway'], true)) {
            expect($messages)->toBe(['hello'])
                ->and($completion)->toHaveKey('ws', null)
                ->and($session?->isClosed())->toBeTrue()
                ->and($endSeen)->toBeTrue()
                ->and((ord($masked[1]) & 0x80) !== 0)->toBeTrue();
        }
        if (in_array($mode, ['reject', 'reset', 'deadline'], true)) {
            expect($completion['ws'] ?? null)->toBeInstanceOf(RuntimeException::class);
        }
        if ($mode === 'cancel') {
            expect($completion['ws'] ?? null)->toBeInstanceOf(CancelledException::class);
        }
    } finally {
        $mux->close();
        $loop->cancel($wireWatcher);
        $loop->cancel($watchdog);
        $cancel->dispose();
        fclose($peer);
    }
})->with(['echo', 'goaway', 'cancel', 'reset', 'reject', 'deadline', 'unsupported']);
