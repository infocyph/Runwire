<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\WebSocket\Internal\WebSocketClientHandshake;
use Infocyph\Runwire\WebSocket\Internal\WebSocketClientUpgrade;
use Infocyph\Runwire\WebSocket\Internal\WebSocketWireCodec;
use Infocyph\Runwire\WebSocket\WebSocketClient;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use InvalidArgumentException;
use RuntimeException;
use Throwable;


it('upgrades a real outbound TCP socket against an independent peer and delivers coalesced data', function (): void {
    runwireOwnedWebSocketOutboundClientTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketOutboundClientTestCase01(): void
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $reason);
    \PHPUnit\Framework\Assert::assertIsResource($server);
    stream_set_blocking($server, false);
    $address = stream_socket_get_name($server, false);
    \PHPUnit\Framework\Assert::assertIsString($address);
    if (($separator = strrpos($address, ':')) === false) {
        throw new RuntimeException('Independent WebSocket listener returned no valid TCP port.');
    }
    $port = (int) substr($address, $separator + 1);

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $dialer = new Dialer($loop);
    $race = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
    $peer = null;
    $peerWatcher = null;
    $wire = '';
    $seen = [];
    $sessions = [];
    $callbacks = 0;
    $acceptWatcher = $loop->onReadable($server, function () use ($server, $loop, &$peer, &$peerWatcher, &$wire): void {
        $peer = stream_socket_accept($server, 0);
        if (!is_resource($peer)) {
            return;
        }
        stream_set_blocking($peer, false);
        $peerWatcher = $loop->onReadable($peer, runwireOutboundWebSocketPeerReader($wire));
    });
    $watchdog = $loop->delay(1.0, static function () use ($loop): void {
        $loop->stop();
    });

    try {
        WebSocketClient::connect(
            $loop,
            $race,
            'ws://127.0.0.1:' . $port . '/chat',
            function (?WebSocketSession $session, ?Throwable $error) use (&$seen, &$sessions, &$callbacks, $loop): void {
                ++$callbacks;
                expect($error)->toBeNull();
                \PHPUnit\Framework\Assert::assertInstanceOf(WebSocketSession::class, $session);
                $sessions[] = $session;
                $session->onMessage(function (WebSocketSession $owner, $message) use (&$seen, $loop, $session): void {
                    \PHPUnit\Framework\Assert::assertSame($session, $owner);
                    $seen[] = $message->data;
                    $loop->stop();
                });
            },
            ['chat'],
        );
        $loop->run();
        expect($callbacks)->toBe(1)
            ->and($seen)->toBe(['from-peer'])
            ->and($sessions[0]->subprotocol())->toBe('chat');
    } finally {
        foreach ($sessions as $session) {
            $session->drain();
        }
        $race->close();
        $dialer->close();
        $executor->close();
        $loop->cancel($watchdog);
        $loop->cancel($acceptWatcher);
        if (is_int($peerWatcher)) {
            $loop->cancel($peerWatcher);
        }
        if (is_resource($peer)) {
            fclose($peer);
        }
        fclose($server);
    }
}

it('rejects oversized upgrade response headers without unbounded buffering', function (): void {
    runwireOwnedWebSocketOutboundClientTestCase02();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketOutboundClientTestCase02(): void
{
    $loop = new SelectLoop();
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    expect($pair)->toHaveCount(2);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $connection = new \Infocyph\Runwire\Network\Connection($loop, $socket);
    $request = \Infocyph\Runwire\WebSocket\Internal\WebSocketClientHandshake::build('ws://localhost/');
    $errors = [];
    $upgrade = new \Infocyph\Runwire\WebSocket\Internal\WebSocketClientUpgrade(
        $loop, $connection, $request, [], new \Infocyph\Runwire\WebSocket\WebSocketOptions(),
        new DialOptions(), static function ($session, $error) use (&$errors): void {
            expect($session)->toBeNull();
            $errors[] = $error;
        },
    );
    $stop = $loop->delay(0.5, static function () use ($loop): void { $loop->stop(); });
    try {
        $upgrade->start();
        fwrite($peer, "HTTP/1.1 101 Switching Protocols\r\nX-Fill: " . str_repeat('a', 9_000));
        $loop->run();
        expect($errors)->toHaveCount(1);
        expect($errors[0])->toBeInstanceOf(RuntimeException::class);
    } finally {
        $loop->cancel($stop);
        $connection->abort();
        fclose($peer);
    }
}

it('settles an outbound WebSocket upgrade exactly once on token cancellation', function (): void {
    runwireOwnedWebSocketOutboundClientTestCase03();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketOutboundClientTestCase03(): void
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    expect($pair)->toHaveCount(2);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket);
    $source = new CancellationSource();
    $callbacks = [];
    $upgrade = new WebSocketClientUpgrade(
        $loop,
        $connection,
        WebSocketClientHandshake::build('ws://localhost/cancel'),
        [],
        new WebSocketOptions(),
        new DialOptions(cancellation: $source->token()),
        static function (?WebSocketSession $session, ?Throwable $error) use (&$callbacks): void {
            $callbacks[] = [$session, $error];
        },
    );

    try {
        $upgrade->start();
        expect($source->token()->subscriptionCount())->toBe(1);
        $source->cancel(CancellationReason::HOST_CANCELLED);
        $source->cancel(CancellationReason::HOST_CANCELLED);
        $connection->abort();

        expect($callbacks)->toHaveCount(1)
            ->and($callbacks[0][0])->toBeNull()
            ->and($callbacks[0][1])->toBeInstanceOf(CancelledException::class)
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $source->dispose();
        $connection->abort();
        fclose($peer);
    }
}

it('rejects an upgrade when the independent peer closes before HTTP 101', function (): void {
    runwireOwnedWebSocketOutboundClientTestCase04();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketOutboundClientTestCase04(): void
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    expect($pair)->toHaveCount(2);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket);
    $callbacks = [];
    $upgrade = new WebSocketClientUpgrade(
        $loop,
        $connection,
        WebSocketClientHandshake::build('ws://localhost/eof'),
        [],
        new WebSocketOptions(),
        new DialOptions(),
        static function (?WebSocketSession $session, ?Throwable $error) use (&$callbacks, $loop): void {
            $callbacks[] = [$session, $error];
            $loop->stop();
        },
    );
    $watchdog = $loop->delay(0.5, static function () use ($loop): void {
        $loop->stop();
    });

    try {
        $upgrade->start();
        fclose($peer);
        $loop->run();
        expect($callbacks)->toHaveCount(1)
            ->and($callbacks[0][0])->toBeNull()
            ->and($callbacks[0][1])->toBeInstanceOf(RuntimeException::class)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
        $connection->abort();
        if (is_resource($peer)) {
            fclose($peer);
        }
    }
}

it('refuses TLS downgrade and mismatched TLS or ALPN before opening a socket', function (): void {
    runwireOwnedWebSocketOutboundClientTestCase05();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketOutboundClientTestCase05(): void
{
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $dialer = new Dialer($loop);
    $race = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));

    try {
        $complete = static function (): void {};
        expect(fn() => WebSocketClient::connect($loop, $race, 'ws://127.0.0.1/', $complete, dialOptions: new DialOptions(
            tls: new TlsClientOptions('127.0.0.1', alpnProtocols: ['http/1.1']),
        )))->toThrow(InvalidArgumentException::class)
            ->and(fn() => WebSocketClient::connect($loop, $race, 'wss://127.0.0.1/', $complete, dialOptions: new DialOptions(
                tls: new TlsClientOptions('another.test', alpnProtocols: ['http/1.1']),
            )))->toThrow(InvalidArgumentException::class)
            ->and(fn() => WebSocketClient::connect($loop, $race, 'wss://127.0.0.1/', $complete, dialOptions: new DialOptions(
                tls: new TlsClientOptions('127.0.0.1', alpnProtocols: ['h2', 'http/1.1']),
            )))->toThrow(InvalidArgumentException::class)
            ->and($dialer->pendingCount())->toBe(0);
    } finally {
        $race->close();
        $dialer->close();
        $executor->close();
    }
}


/**
 * @return \Closure(mixed):void
 */
function runwireOutboundWebSocketPeerReader(string &$wire): \Closure
{
    return function ($stream) use (&$wire): void {
        \PHPUnit\Framework\Assert::assertIsResource($stream);
        $chunk = fread($stream, 8_192);
        if (!is_string($chunk) || $chunk === '') {
            return;
        }
        $wire .= $chunk;
        if (!str_contains($wire, "\r\n\r\n")) {
            return;
        }
        preg_match('/^Sec-WebSocket-Key: (.+)$/mi', $wire, $parts);
        $key = trim($parts[1] ?? '');
        // RFC 6455 mandates SHA-1 for the WebSocket handshake accept proof only.
        /** @psalm-suppress WeakHash */
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $reply = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: " . $accept . "\r\nSec-WebSocket-Protocol: chat\r\n\r\n"
            . WebSocketWireCodec::frame(0x1, 'from-peer');
        fwrite($stream, $reply);
        $wire = '';
    };
}

it('retires an outbound upgrade exactly once when native timer registration or retirement fails', function (bool $registration): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $connection = new Connection($loop, $socket);
    $source = new CancellationSource();
    $callbacks = [];
    $upgrade = new WebSocketClientUpgrade(
        $loop,
        $connection,
        WebSocketClientHandshake::build('ws://localhost/fault'),
        [],
        new WebSocketOptions(),
        new DialOptions(cancellation: $source->token()),
        static function (?WebSocketSession $session, ?Throwable $error) use (&$callbacks): void {
            $callbacks[] = [$session, $error];
        },
    );

    try {
        $reactor->rejectNextAfter = $registration;
        $upgrade->start();
        if (!$registration) {
            $reactor->rejectClearCount = 1;
            $source->cancel(CancellationReason::HOST_CANCELLED);
        }
        $upgrade->start();
        expect($callbacks)->toHaveCount(1)
            ->and($callbacks[0][0])->toBeNull()
            ->and($callbacks[0][1])->toBeInstanceOf($registration ? RuntimeException::class : CancelledException::class)
            ->and($connection->state())->toBe(\Infocyph\Runwire\Network\Enum\ConnectionState::CLOSED)
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $connection->abort();
        $source->dispose();
        fclose($peer);
    }
})->with([true, false]);
