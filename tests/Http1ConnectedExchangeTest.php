<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http1ConnectedExchange;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use InvalidArgumentException;
use RuntimeException;
use Throwable;


it('streams an independent HTTP/1.1 server response without retaining a body or reusing an unsafe socket', function (string $method): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    expect($pair)->toHaveCount(2);
    [$socket, $server] = $pair;
    stream_set_blocking($server, false);
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket);
    $request = new ClientRequest(
        $method,
        'http://example.test/path?q=1',
        protocol: new ClientProtocolPolicy(
            preferred: ProtocolVersion::HTTP_1_1,
            allowedVersions: [ProtocolVersion::HTTP_1_1],
            allowPlaintext: true,
        ),
    );
    $status = null;
    $received = '';
    $result = null;
    $failure = null;
    $wire = '';
    $watcher = $loop->onReadable($server, static function ($peer, int $watcherId) use ($loop, &$wire): void {
        $chunk = fread($peer, 8_192);
        if (is_string($chunk)) {
            $wire .= $chunk;
        }
        if (str_contains($wire, "\r\n\r\n")) {
            $loop->cancel($watcherId);
            fwrite($peer, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");
        }
    });
    $watchdog = $loop->delay(1.0, static function () use ($loop): void {
        $loop->stop();
    });
    $exchange = new Http1ConnectedExchange(
        $loop,
        $connection,
        $request,
        static function (int $code) use (&$status): void {
            $status = $code;
        },
        static function (string $chunk) use (&$received): void {
            $received .= $chunk;
        },
        static function (?Connection $returned, ?Throwable $error) use (&$result, &$failure, $loop): void {
            $result = $returned;
            $failure = $error;
            $loop->stop();
        },
    );

    try {
        $exchange->start();
        $loop->run();
        expect($wire)->toContain($method . ' /path?q=1 HTTP/1.1')
            ->and($status)->toBe(200)
            ->and($received)->toBe('hello')
            ->and($failure)->toBeNull()
            ->and($result)->toBe($connection)
            ->and($connection->isPoolIdleSafe())->toBeTrue();
    } finally {
        $loop->cancel($watcher);
        $loop->cancel($watchdog);
        $exchange->close();
        $connection->abort();
        fclose($server);
    }

    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with(['GET', 'head', 'Head']);

it('rejects silent plaintext fallback when a secure URI is requested', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    expect($pair)->toHaveCount(2);
    [$socket, $server] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket);
    $request = new ClientRequest(
        'GET',
        'HTTPS://example.test/',
        protocol: new ClientProtocolPolicy(ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1]),
    );

    try {
        expect(fn() => new Http1ConnectedExchange(
            $loop,
            $connection,
            $request,
            static function (): void {},
            static function (): void {},
            static function (): void {},
        ))->toThrow(InvalidArgumentException::class);
    } finally {
        $connection->abort();
        fclose($server);
    }
});

it('rejects a different origin on a recorded authenticated H1 peer before request ownership', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $server] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'http/1.1', encrypted: true);
    VerifiedOutboundTlsPeers::register($connection, 'verified.example.test');
    $request = new ClientRequest('GET', 'https://other.example.test/private', protocol: new ClientProtocolPolicy(ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1]));
    try {
        expect(fn() => new Http1ConnectedExchange(
            $loop,
            $connection,
            $request,
            static function (): void {},
            static function (): void {},
            static function (): void {},
        ))->toThrow(InvalidArgumentException::class, 'authenticated TLS peer');
        expect($connection->isPoolIdleSafe())->toBeTrue();
    } finally {
        $connection->abort();
        fclose($server);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('settles a completed H1 exchange once despite native deadline retirement failure', function (bool $persistent): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $server] = $pair;
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $connection = new Connection($loop, $socket);
    $source = new CancellationSource();
    $request = new ClientRequest('GET', 'http://example.test/', protocol: new ClientProtocolPolicy(
        ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true,
    ), cancellation: $source->token());
    $results = [];
    $exchange = new Http1ConnectedExchange(
        $loop, $connection, $request,
        static function (): void {},
        static function (): void {},
        static function (?Connection $returned, ?Throwable $error) use (&$results): void {
            $results[] = [$returned, $error];
        },
    );

    try {
        $exchange->start();
        $reactor->rejectClearCount = $persistent ? 2 : 1;
        $reply = "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n";
        expect(fwrite($server, $reply))->toBe(strlen($reply))
            ->and($reactor->fireReadable($socket))->toBeTrue();
        expect($results)->toHaveCount(1)
            ->and($results[0][0])->toBeNull()
            ->and($results[0][1])->toBeInstanceOf(RuntimeException::class)
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and($loop->diagnostics()->timersActive)->toBe($persistent ? 1 : 0);
        $exchange->close();
        expect($results)->toHaveCount(1)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $exchange->close();
        $connection->abort();
        fclose($server);
    }
})->with([false, true]);
