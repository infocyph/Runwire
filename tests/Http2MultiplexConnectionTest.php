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
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use RuntimeException;
use Throwable;

it('routes two live H2 streams over one callback-owned established connection', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    expect($pair)->toHaveCount(2);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    // The socket-pair fixture injects verified metadata; TLS and ALPN are
    // independently accepted by the real hyper-h2 reference workflow.
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    VerifiedOutboundTlsPeers::register($connection, 'example.test');
    $wire = '';
    $startedPeer = false;
    $requests = [];
    $responsesSent = false;
    $frames = new FrameParser();
    $decoder = new Decoder();
    $encoder = new Encoder();
    $watcher = $loop->onReadable($peer, static function () use (
        $peer, &$wire, &$startedPeer, &$requests, &$responsesSent, $frames, $decoder, $encoder,
    ): void {
        $incoming = fread($peer, 8_192);
        if (is_string($incoming)) {
            $wire .= $incoming;
        }
        if (!$startedPeer) {
            if (strlen($wire) < strlen(Http2Connection::CLIENT_PREFACE)) {
                return;
            }
            expect(str_starts_with($wire, Http2Connection::CLIENT_PREFACE))->toBeTrue();
            $wire = substr($wire, strlen(Http2Connection::CLIENT_PREFACE));
            $startedPeer = true;
            fwrite($peer, FrameWriter::encode(FrameWriter::settings()));
        }
        foreach ($frames->push($wire) as $frame) {
            if ($frame->knownType() !== FrameType::HEADERS) {
                continue;
            }
            $requests[$frame->streamId] = $decoder->decode($frame->payload);
        }
        $wire = '';
        if (count($requests) === 2 && !$responsesSent) {
            $responsesSent = true;
            $third = $encoder->encode([[':status', '200'], ['x-origin', 'shared']]);
            $first = $encoder->encode([[':status', '200'], ['x-origin', 'shared']]);
            fwrite($peer, FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 3, $third))
                . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 3, 'second'))
                . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $first))
                . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, 'first')));
        }
    });
    $codes = [];
    $bodies = [];
    $finished = [];
    $ready = 0;
    $timeout = $loop->delay(3.0, static function () use ($loop): void { $loop->stop(); });
    $owner = new Http2MultiplexConnection(
        $loop,
        $connection,
        static function (Http2MultiplexConnection $multiplex) use (
            &$codes, &$bodies, &$finished, &$ready, $loop,
        ): void {
            ++$ready;
            $source = new CancellationSource();
            try {
                for ($i = 0; $i < 64; ++$i) {
                    $source->token()->onCancel(static function (): void {});
                }
                $before = $loop->diagnostics()->timersActive;
                expect(fn() => $multiplex->request(
                    new ClientRequest('GET', 'https://example.test/rejected', cancellation: $source->token()),
                    static function (): void {},
                    static function (): void {},
                    static function (): void {
                        throw new RuntimeException('Rejected admission must not complete.');
                    },
                ))->toThrow(\OverflowException::class);
                expect($multiplex->activeCount())->toBe(0)
                    ->and($loop->diagnostics()->timersActive)->toBe($before);
            } finally {
                $source->dispose();
            }

            foreach (['one', 'two'] as $path) {
                $multiplex->request(
                    new ClientRequest('GET', 'https://example.test/' . $path),
                    static function (int $status) use (&$codes, $path): void { $codes[$path] = $status; },
                    static function (string $chunk) use (&$bodies, $path): void {
                        $bodies[$path] = ($bodies[$path] ?? '') . $chunk;
                    },
                    static function (?Throwable $error) use (&$finished, $path, $loop): void {
                        $finished[$path] = $error;
                        if (count($finished) === 2) {
                            $loop->stop();
                        }
                    },
                );
            }
        },
        maxConcurrentStreams: 2,
    );
    try {
        $owner->start();
        $loop->run();
        expect($ready)->toBe(1)
            ->and($finished)->toHaveCount(2);
        if (!array_key_exists('one', $finished) || !array_key_exists('two', $finished)) {
            throw new RuntimeException('Both multiplexed HTTP/2 requests must finish.');
        }
        expect($finished['one'])->toBeNull()
            ->and($finished['two'])->toBeNull()
            ->and($codes)->toBe(['two' => 200, 'one' => 200])
            ->and($bodies)->toBe(['two' => 'second', 'one' => 'first'])
            ->and($requests)->toHaveCount(2)
            ->and($owner->activeCount())->toBe(0);
    } finally {
        $owner->close();
        $loop->cancel($timeout);
        $loop->cancel($watcher);
        fclose($peer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('sends stream-local CANCEL without terminating the sibling live H2 exchange', function (string $mode): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    expect($pair)->toHaveCount(2);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    VerifiedOutboundTlsPeers::register($connection, 'example.test');
    $wire = '';
    $peerStarted = false;
    $frameParser = new FrameParser();
    $resetSeen = false;
    $onReadable = $loop->onReadable($peer, static function () use (
        $peer, &$wire, &$peerStarted, &$resetSeen, $frameParser,
    ): void {
        $chunk = fread($peer, 8_192);
        if (is_string($chunk)) {
            $wire .= $chunk;
        }
        if (!$peerStarted) {
            if (strlen($wire) < strlen(Http2Connection::CLIENT_PREFACE)) {
                return;
            }
            $peerStarted = true;
            $wire = substr($wire, strlen(Http2Connection::CLIENT_PREFACE));
            fwrite($peer, FrameWriter::encode(FrameWriter::settings()));
        }
        foreach ($frameParser->push($wire) as $frame) {
            if ($frame->knownType() === FrameType::RST_STREAM && $frame->streamId === 1 && !$resetSeen) {
                $resetSeen = true;
                $head = (new Encoder())->encode([[':status', '200']]);
                fwrite($peer, FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, 'late'))
                    . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 3, $head))
                    . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 3, 'alive')));
            }
        }
        $wire = '';
    });
    $errors = [];
    $body = '';
    $source = new CancellationSource();
    $timeout = $loop->delay(3.0, static function () use ($loop): void { $loop->stop(); });
    $owner = new Http2MultiplexConnection(
        $loop,
        $connection,
        static function (Http2MultiplexConnection $mux) use (&$errors, &$body, $loop, $source, $mode): void {
            expect(fn() => $mux->request(
                new ClientRequest('GET', 'https://other.example.test/blocked'),
                static function (): void {},
                static function (): void {},
                static function (): void {},
            ))->toThrow(\InvalidArgumentException::class, 'authenticated TLS peer');
            expect($mux->activeCount())->toBe(0);

            $first = $mux->request(
                new ClientRequest('GET', 'https://example.test/first',
                    cancellation: $source->token(),
                    deadline: $mode === 'deadline' ? RequestDeadline::afterSeconds(0.2, hrtime(true)) : null,
                ),
                static function (): void {},
                static function (): void {},
                static function (?Throwable $error) use (&$errors): void { $errors['first'] = $error; },
            );
            $mux->request(
                new ClientRequest('GET', 'https://example.test/second'),
                static function (): void {},
                static function (string $part) use (&$body): void { $body .= $part; },
                static function (?Throwable $error) use (&$errors, $loop): void {
                    $errors['second'] = $error;
                    $loop->stop();
                },
            );
            if ($mode === 'manual') {
                $mux->cancel($first);
            } elseif ($mode === 'token') {
                $source->cancel(CancellationReason::HOST_CANCELLED);
            }
        },
    );
    try {
        $owner->start();
        $loop->run();
        expect($resetSeen)->toBeTrue()
            ->and($errors)->toHaveCount(2);
        if (!array_key_exists('first', $errors) || !array_key_exists('second', $errors)) {
            throw new RuntimeException('Both HTTP/2 cancel and sibling responses must finish.');
        }
        $firstError = $errors['first'];
        expect($firstError)->toBeInstanceOf(RuntimeException::class);
        if ($mode === 'token') {
            \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $firstError);
            expect($firstError->reason)->toBe(CancellationReason::HOST_CANCELLED);
        } elseif ($mode === 'deadline') {
            \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $firstError);
            expect($firstError->getMessage())->toContain('deadline');
        }
        expect($source->token()->subscriptionCount())->toBe(0)
            ->and($errors['second'])->toBeNull()
            ->and($body)->toBe('alive')
            ->and($owner->activeCount())->toBe(0);
    } finally {
        $owner->close();
        $loop->cancel($timeout);
        $loop->cancel($onReadable);
        fclose($peer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with(['manual', 'token', 'deadline']);

it('sends GOAWAY for invalid peer SETTINGS without admitting a multiplex request', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    stream_set_timeout($peer, 2);
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    $ready = 0;
    $owner = new Http2MultiplexConnection($loop, $connection, static function () use (&$ready): void {
        ++$ready;
    });
    $timeout = $loop->delay(2.0, static function () use ($loop): void {
        $loop->stop();
    });
    try {
        $owner->start();
        fwrite($peer, FrameWriter::encode(FrameWriter::settings([2 => 1])));
        $loop->run();
        $wire = stream_get_contents($peer);
        \PHPUnit\Framework\Assert::assertIsString($wire);
        expect($wire)->toBe(Http2Connection::CLIENT_PREFACE
            . FrameWriter::encode(FrameWriter::settings([2 => 0]))
            . FrameWriter::encode(FrameWriter::goAway(0, ErrorCode::PROTOCOL_ERROR)))
            ->and($ready)->toBe(0)
            ->and($owner->activeCount())->toBe(0);
    } finally {
        $owner->close();
        $loop->cancel($timeout);
        fclose($peer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('drains accepted H2 responses after GOAWAY and retires the transport without admitting another stream', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    VerifiedOutboundTlsPeers::register($connection, 'example.test');
    $errors = [];
    $body = '';
    $slots = [];
    $owner = new Http2MultiplexConnection($loop, $connection, static function (Http2MultiplexConnection $mux) use (&$errors, &$body, &$slots): void {
        $slots[] = $mux->availableStreamSlots();
        foreach ([1, 3] as $stream) {
            $mux->request(
                new ClientRequest('GET', 'https://example.test/' . $stream),
                static function (): void {},
                static function (string $chunk) use (&$body): void { $body .= $chunk; },
                static function (?Throwable $error) use (&$errors, $stream, &$slots, $mux): void {
                    $errors[$stream] = $error;
                    $slots[] = $mux->availableStreamSlots();
                },
            );
        }
    }, maxConcurrentStreams: 2);
    $wire = '';
    $preface = false;
    $requests = 0;
    stream_set_blocking($peer, false);
    $parser = new FrameParser();
    $watcher = $loop->onReadable($peer, static function () use ($peer, $parser, &$wire, &$preface, &$requests): void {
        $chunk = fread($peer, 8_192);
        if (is_string($chunk)) {
            $wire .= $chunk;
        }
        if (!$preface) {
            if (strlen($wire) < strlen(Http2Connection::CLIENT_PREFACE)) {
                return;
            }
            $preface = true;
            $wire = substr($wire, strlen(Http2Connection::CLIENT_PREFACE));
            fwrite($peer, FrameWriter::encode(FrameWriter::settings()));
        }
        foreach ($parser->push($wire) as $frame) {
            if ($frame->knownType() === FrameType::HEADERS && ++$requests === 2) {
                $head = (new Encoder())->encode([[':status', '200']]);
                fwrite($peer, FrameWriter::encode(FrameWriter::goAway(1, ErrorCode::NO_ERROR))
                    . FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $head))
                    . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, 'accepted')));
            }
        }
        $wire = '';
    });
    $watchdog = $loop->delay(2.0, static fn() => $loop->stop());
    try {
        $owner->start();
        $connection->onClose(static function () use ($loop): void { $loop->stop(); });
        $loop->run();
        expect($requests)->toBe(2)
            ->and($body)->toBe('accepted')
            ->and($errors)->toHaveCount(2)
            ->and(array_key_exists(1, $errors))->toBeTrue()
            ->and($errors[1] ?? null)->toBeNull()
            ->and($errors[3] ?? null)->toBeInstanceOf(RuntimeException::class)
            ->and($slots)->toBe([2, 0, 0])
            ->and($owner->availableStreamSlots())->toBe(0)
            ->and($connection->state())->toBe(\Infocyph\Runwire\Network\Enum\ConnectionState::CLOSED);
    } finally {
        $owner->close();
        $loop->cancel($watchdog);
        $loop->cancel($watcher);
        fclose($peer);
    }
    expect($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0);
});

it('settles all H2 requests and retries persistent native request timer retirement', function (bool $persistent): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    VerifiedOutboundTlsPeers::register($connection, 'example.test');
    $completed = [];
    $owner = new Http2MultiplexConnection($loop, $connection, static function (): void {});
    try {
        $owner->start();
        fwrite($peer, FrameWriter::encode(FrameWriter::settings()));
        expect($reactor->fireReadable($socket))->toBeTrue();
        foreach (['one', 'two'] as $path) {
            $owner->request(
                new ClientRequest('GET', 'https://example.test/' . $path),
                static function (): void {},
                static function (): void {},
                static function (?Throwable $error) use (&$completed, $path): void {
                    $completed[$path] = $error;
                },
            );
        }
        $reactor->rejectClearCount = $persistent ? 20 : 1;
        if ($persistent) {
            expect(fn() => $owner->close(new RuntimeException('test retirement')))->toThrow(RuntimeException::class)
                ->and($completed)->toHaveCount(2)
                ->and($owner->activeCount())->toBe(0)
                ->and($owner->closed())->toBeTrue()
                ->and($loop->diagnostics()->timersActive)->toBeGreaterThan(0);
            $reactor->rejectClearCount = 0;
        }
        $owner->close(new RuntimeException('test retirement'));
        expect($completed)->toHaveCount(2)
            ->and($owner->activeCount())->toBe(0)
            ->and($owner->closed())->toBeTrue()
            ->and($connection->state())->toBe(\Infocyph\Runwire\Network\Enum\ConnectionState::CLOSED)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $owner->close();
        $connection->abort();
        fclose($peer);
    }
})->with([false, true]);

it('preserves rejected H2 admission and retains failed native timer retirement for retry', function (bool $persistent): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    VerifiedOutboundTlsPeers::register($connection, 'example.test');
    $source = new CancellationSource();
    $owner = new Http2MultiplexConnection($loop, $connection, static function (): void {});
    try {
        $owner->start();
        fwrite($peer, FrameWriter::encode(FrameWriter::settings()));
        expect($reactor->fireReadable($socket))->toBeTrue();
        $reactor->rejectClearCount = $persistent ? 20 : 1;
        expect(fn() => $owner->request(
            new ClientRequest('POST', 'https://example.test/rejected', cancellation: $source->token()),
            static function (): void {},
            static function (): void {},
            static function (): void { throw new RuntimeException('Rejected request must not complete.'); },
        ))->toThrow(\InvalidArgumentException::class, 'HTTP/2 multiplex request requires a verified bodyless HTTPS origin.')
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($owner->activeCount())->toBe(0)
            ->and($owner->closed())->toBe($persistent);
        if ($persistent) {
            expect($loop->diagnostics()->timersActive)->toBeGreaterThan(0);
        } else {
            expect($loop->diagnostics()->timersActive)->toBe(0);
        }
        $reactor->rejectClearCount = 0;
        $owner->close();
        expect($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $reactor->rejectClearCount = 0;
        $owner->close();
        $connection->abort();
        fclose($peer);
    }
})->with([false, true]);

it('coalesces bounded H2 read continuations and retires the exact pending handle on close', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    $owner = new Http2MultiplexConnection($loop, $connection, static function (): void {});
    try {
        $owner->start();
        $extension = FrameWriter::encode(new Frame(0xfa, 0, 0));
        fwrite($peer, FrameWriter::encode(FrameWriter::settings()) . str_repeat($extension, 257));
        expect($reactor->fireReadable($socket))->toBeTrue()
            ->and($loop->diagnostics()->deferredBacklog)->toBe(1);
        fwrite($peer, $extension);
        expect($reactor->fireReadable($socket))->toBeTrue()
            ->and($loop->diagnostics()->deferredBacklog)->toBe(1);
        $owner->close();
        expect($loop->diagnostics()->deferredBacklog)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $owner->close();
        $connection->abort();
        fclose($peer);
    }
});
