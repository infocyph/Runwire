<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientPullExchange;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Client\Http2MultiplexConnection;
use Infocyph\Runwire\Http\Client\HttpOutboundDispatcher;
use Infocyph\Runwire\Http\Client\HttpSessionManager;
use Infocyph\Runwire\Http\Client\Internal\ClientPullResponse;
use Infocyph\Runwire\Http\Client\Internal\ClientReceiveFlow;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientMultiplexSession;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientSession;
use Infocyph\Runwire\Http\Client\PooledHttp1Session;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameParser;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Http\RequestBodyInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\RequestDeadline;
use RuntimeException;

it('returns final H1 headers before the body, applies consumer backpressure and retires early close', function (string $mode, bool $consume): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $error);
    \PHPUnit\Framework\Assert::assertIsResource($listener);
    stream_set_blocking($listener, false);
    $address = stream_socket_get_name($listener, false);
    \PHPUnit\Framework\Assert::assertIsString($address);
    $uri = 'http://' . $address;
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $policy = new ClientProtocolPolicy(ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true);
    $pool = $mode === 'fixed' ? new PooledHttp1Session($loop, $dialer, $uri, 'pull-test') : null;
    $manager = $mode === 'managed' ? new HttpSessionManager($loop, $dialer) : null;
    $manager?->registerDynamic('pull-test', $uri, $policy);
    $dispatcher = $manager ?? new HttpOutboundDispatcher($loop, $dialer, h1Session: $pool);
    $peers = [];
    $watchers = [];
    $watchers[] = $loop->onReadable($listener, static function () use ($loop, $listener, &$peers, &$watchers): void {
        $peer = stream_socket_accept($listener, 0);
        if (!is_resource($peer)) {
            return;
        }
        $peers[] = $peer;
        stream_set_blocking($peer, false);
        $request = '';
        $watchers[] = $loop->onReadable($peer, static function ($stream, int $watcher) use ($loop, &$request): void {
            $chunk = fread($stream, 4096);
            if (is_string($chunk)) {
                $request .= $chunk;
            }
            if (str_contains($request, "\r\n\r\n")) {
                $loop->cancel($watcher);
                fwrite($stream, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nX-Test: pull\r\n\r\n");
            }
        });
    });

    $watchdog = $loop->delay(5.0, $loop->stop(...));

    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($loop, $dispatcher, $uri, $policy, &$peers, $consume, $mode): void {
            $scope->registerShutdown($loop->stop(...));
            $response = new ClientPullExchange($scope, $dispatcher, tenant: $mode === 'managed' ? 'pull-test' : '')->send(new ClientRequest('GET', $uri . '/test', protocol: $policy, deadline: RequestDeadline::afterSeconds(3.0, hrtime(true))));
            $body = $response->body();
            expect($response->status())->toBe(200)
                ->and($response->headers()->first('x-test'))->toBe('pull')
                ->and($response->version())->toBe(ProtocolVersion::HTTP_1_1)
                ->and($body->receivedBytes())->toBe(0);
            $peer = $peers[0] ?? throw new RuntimeException('Pull fixture did not accept the client.');
            $payload = str_repeat('x', 98_304);
            $wire = dechex(strlen($payload)) . "\r\n" . $payload . "\r\n0\r\nX-End: yes\r\n\r\n";
            expect(fwrite($peer, $wire))->toBe(strlen($wire));
            $pressure = $scope->deferred();
            $body->onData(static function (RequestBodyInterface $body) use ($pressure): void {
                if ($body->bufferedBytes() >= 49_152 && !$pressure->future()->isComplete()) {
                    $pressure->resolve(null);
                }
            });
            $body->onEnd(static function () use ($pressure): void {
                if (!$pressure->future()->isComplete()) {
                    $pressure->reject(new RuntimeException('Response ended before expected receive pressure.'));
                }
            });
            $pressure->future()->await();
            expect($body->bufferedBytes())->toBeGreaterThanOrEqual(49_152)
                ->and($body->bufferedBytes())->toBeLessThanOrEqual(65_535)
                ->and($body->receivedBytes())->toBeLessThan(strlen($payload));
            try {
                if ($consume) {
                    $seen = '';
                    $end = $scope->deferred();
                    $body->onData(static function (RequestBodyInterface $body) use (&$seen): void {
                        $seen .= $body->read();
                    });
                    $body->onEnd(static function () use ($end): void {
                        $end->resolve(null);
                    });
                    $end->future()->await();
                    expect($seen)->toBe($payload)
                        ->and($body->trailers()?->first('x-end'))->toBe('yes')
                        ->and($body->eof())->toBeTrue();
                }
            } finally {
                $response->close();
            }
            expect($body->bufferedBytes())->toBe(0)->and($body->eof())->toBeTrue();
        });
    } finally {
        $loop->cancel($watchdog);
        $manager?->close();
        $pool?->close();
        $dialer->close();
        $numeric->close();
        $executor->close();
        foreach ($watchers as $watcher) {
            $loop->cancel($watcher);
        }
        foreach ($peers as $peer) {
            fclose($peer);
        }
        fclose($listener);
    }
    $diagnostics = $loop->diagnostics();
    expect($diagnostics->readWatchers)->toBe(0)
        ->and($diagnostics->writeWatchers)->toBe(0)
        ->and($diagnostics->timersActive)->toBe(0);
})->with([['direct', true], ['fixed', true], ['managed', true], ['direct', false], ['fixed', false], ['managed', false]]);

it('holds H2 stream credit until pull consumption without holding unrelated connection credit', function (bool $multiplex): void {
    $flow = new ClientReceiveFlow();
    $grants = [];
    $flow->attachH2(static function (int $bytes) use (&$grants): void {
        $grants[] = $bytes;
    });
    $observer = new ClientResponseBodyObserver(
        $flow->receive(...),
        static function (): void {},
        flow: $flow,
    );
    $request = new ClientRequest('GET', 'https://example.test/slow');
    $sibling = '';
    if ($multiplex) {
        $session = new Http2ClientMultiplexSession(2);
        $session->start();
        $session->receive(FrameWriter::settings());
        $session->request($request, static function (): void {}, $observer, static function (): void {});
        $session->request(
            new ClientRequest('GET', 'https://example.test/fast'),
            static function (): void {},
            static function (string $bytes) use (&$sibling): void {
                $sibling .= $bytes;
            },
            static function (): void {},
        );
    } else {
        $session = new Http2ClientSession($request, static function (): void {}, $observer);
        $session->start();
        $session->receive(FrameWriter::settings());
    }
    $encoder = new Encoder();
    $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 1, $encoder->encode([[':status', '200']])));
    $credit = (new FrameParser())->push($session->receive(new Frame(FrameType::DATA->value, 0x8, 1, "\x02abc\0\0")));
    expect($credit)->toHaveCount(2)
        ->and($credit[0]->streamId)->toBe(0)
        ->and($credit[0]->payload)->toBe(pack('N', 6))
        ->and($credit[1]->streamId)->toBe(1)
        ->and($credit[1]->payload)->toBe(pack('N', 3))
        ->and($grants)->toBe([]);
    expect($flow->body->read(2))->toBe('ab')->and($grants)->toBe([2]);

    foreach ([16_384, 16_384, 16_384, 16_382] as $bytes) {
        $credit = (new FrameParser())->push($session->receive(new Frame(FrameType::DATA->value, 0, 1, str_repeat('x', $bytes))));
        expect($credit)->toHaveCount(1)
            ->and($credit[0]->streamId)->toBe(0)
            ->and($credit[0]->payload)->toBe(pack('N', $bytes));
    }
    expect($flow->body->bufferedBytes())->toBe(65_535);
    if ($session instanceof Http2ClientMultiplexSession) {
        $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 3, $encoder->encode([[':status', '200']])));
        $session->receive(new Frame(FrameType::DATA->value, 0x1, 3, 'fast'));
        expect($sibling)->toBe('fast')->and($session->activeCount())->toBe(1);
    }
    expect(fn() => $session->receive(new Frame(FrameType::DATA->value, 0, 1, 'overflow')))
        ->toThrow(ConnectionError::class, 'stream window');
    $flow->retire();
    if ($session instanceof Http2ClientMultiplexSession) {
        $session->close();
    }
})->with([false, true]);

it('returns actual H2 stream credit over the shared socket when a pull consumer reads', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $incoming = '';
    $preface = false;
    $frames = new FrameParser();
    $encoder = new Encoder();
    $streamCredit = 0;
    $connectionCredit = 0;
    $watcher = $loop->onReadable($peer, static function ($stream) use ($frames, $encoder, &$incoming, &$preface, &$streamCredit, &$connectionCredit): void {
        $chunk = fread($stream, 8192);
        if (is_string($chunk)) {
            $incoming .= $chunk;
        }
        if (!$preface) {
            if (strlen($incoming) < strlen(Http2Connection::CLIENT_PREFACE)) {
                return;
            }
            expect(str_starts_with($incoming, Http2Connection::CLIENT_PREFACE))->toBeTrue();
            $incoming = substr($incoming, strlen(Http2Connection::CLIENT_PREFACE));
            $preface = true;
            fwrite($stream, FrameWriter::encode(FrameWriter::settings()));
        }
        $parsed = $frames->push($incoming);
        $incoming = '';
        foreach ($parsed as $frame) {
            if ($frame->knownType() === FrameType::HEADERS && $frame->streamId === 1) {
                fwrite($stream, FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $encoder->encode([[':status', '200']])))
                    . FrameWriter::encode(new Frame(FrameType::DATA->value, 0, 1, 'abc')));
            }
            if ($frame->knownType() !== FrameType::WINDOW_UPDATE) {
                continue;
            }
            if ($frame->streamId === 0) {
                if ($frame->payload === pack('N', 3)) {
                    ++$connectionCredit;
                }
                continue;
            }
            expect($frame->streamId)->toBe(1)->and($frame->payload)->toBe(pack('N', 3))
                ->and($connectionCredit)->toBeGreaterThanOrEqual(1);
            ++$streamCredit;
            fwrite($stream, FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, 'done')));
        }
    });

    $watchdog = $loop->delay(4.0, $loop->stop(...));
    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($loop, $connection, $dialer, &$streamCredit): void {
            $scope->registerShutdown($loop->stop(...));
            $ready = $scope->deferred();
            $owner = new Http2MultiplexConnection($loop, $connection, static function () use ($ready): void {
                $ready->resolve(null);
            });
            $owner->start();
            try {
                $ready->future()->await();
                $dispatcher = new HttpOutboundDispatcher($loop, $dialer, h2Session: $owner);
                $response = new ClientPullExchange($scope, $dispatcher)->send(new ClientRequest(
                    'GET',
                    'https://example.test/pull',
                    protocol: new ClientProtocolPolicy(ProtocolVersion::HTTP_2, [ProtocolVersion::HTTP_2]),
                    deadline: RequestDeadline::afterSeconds(3.0, hrtime(true)),
                ));
                $body = $response->body();
                $data = $scope->deferred();
                $body->onData(static function () use ($data): void {
                    if (!$data->future()->isComplete()) {
                        $data->resolve(null);
                    }
                });
                $body->onEnd(static function () use ($data): void {
                    if (!$data->future()->isComplete()) {
                        $data->reject(new RuntimeException('H2 response ended before first DATA.'));
                    }
                });
                $data->future()->await();
                expect($response->version())->toBe(ProtocolVersion::HTTP_2)
                    ->and($streamCredit)->toBe(0)
                    ->and($body->read(3))->toBe('abc');
                $end = $scope->deferred();
                $body->onEnd(static function () use ($end): void {
                    $end->resolve(null);
                });
                $end->future()->await();
                expect($streamCredit)->toBe(1)
                    ->and($body->read())->toBe('done')
                    ->and($body->eof())->toBeTrue()
                    ->and($owner->activeCount())->toBe(0);
                $response->close();
            } finally {
                $owner->close();
            }
        });
    } finally {
        $loop->cancel($watcher);
        $loop->cancel($watchdog);
        $dialer->close();
        $numeric->close();
        $executor->close();
        $connection->abort();
        fclose($peer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('retains transport failures before headers and after the final buffered body bytes', function (): void {
    $loop = new SelectLoop();
    new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope): void {
        $before = new ClientPullResponse($scope);
        $before->complete(new RuntimeException('before headers'));
        expect($before->awaitHeaders(...))->toThrow(RuntimeException::class, 'before headers');
        $before->close();

        $after = new ClientPullResponse($scope);
        $observer = $after->responseObserver();
        $flow = $observer->receiveFlow() ?? throw new RuntimeException('Pull flow missing.');
        $flow->attachH1(static function (): void {});
        $after->publishHeaders(200, new Headers());
        $after->awaitHeaders();
        $observer('partial');
        $after->complete(new RuntimeException('truncated body'));
        expect($after->body()->read())->toBe('partial')
            ->and($after->body()->eof(...))->toThrow(RuntimeException::class, 'truncated body')
            ->and($after->body()->read(...))->toThrow(RuntimeException::class, 'truncated body');
        $after->close();
    });
});
