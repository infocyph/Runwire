<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Closure;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\ListenerOptions;
use Infocyph\Runwire\Network\Proxy\HttpConnectHandshake;
use Infocyph\Runwire\Network\Proxy\HttpConnectTunnel;
use Infocyph\Runwire\Network\Proxy\Socks5Handshake;
use Infocyph\Runwire\Network\Proxy\Socks5Tunnel;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\Network\TlsOptions;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/Support/TlsFixture.php';

/**
 * Exercise real nonblocking TLS client/proxy handshakes and authenticated
 * CONNECT/SOCKS5 negotiation without assuming nested original-target TLS.
 *
 * @return array{received:string,verified:?string,error:?Throwable,completed:int,accepted:bool}
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 * @throws \Infocyph\Runwire\Exception\ListenerException
 * @throws \LogicException
 * @throws \Throwable
 */
function runwireAuthenticatedProxyInterop(
    string $protocol,
    string $expectedProxy = 'localhost',
    bool $rejectAuthentication = false,
    string $targetHost = '127.0.0.1',
    bool $remoteDns = false,
    bool $rejectMethod = false,
    ?Closure $onTunnel = null,
): array {
    $dir = sys_get_temp_dir() . '/runwire-proxy-tls-' . bin2hex(random_bytes(8));
    if (!mkdir($dir, 0700)) {
        throw new RuntimeException('Cannot prepare isolated proxy TLS fixtures.');
    }
    [$cert, $key] = \Infocyph\Runwire\Tests\Support\signingPair('localhost', ['digest_alg' => 'sha256'], ['digest_alg' => 'sha256']);
    \PHPUnit\Framework\Assert::assertIsArray(openssl_x509_parse($cert));
    openssl_x509_export($cert, $certPem);
    openssl_pkey_export($key, $keyPem);
    $caFile = $dir . '/cert.pem';
    $keyFile = $dir . '/key.pem';
    file_put_contents($caFile, $certPem);
    file_put_contents($keyFile, $keyPem);

    $loop = new SelectLoop();
    $listener = TcpListener::bind(
        '127.0.0.1:0',
        new ListenerOptions(maxConnections: 4),
        new ConnectionLimits(),
        new TlsOptions($caFile, $keyFile, alpnProtocols: ['http/1.1']),
    );
    $dialer = new Dialer($loop);
    $client = null;
    $received = '';
    $verified = null;
    $failure = null;
    $completed = 0;
    $accepted = false;
    $expired = false;
    $watchdog = $loop->delay(3, static function () use (&$expired, $loop): void {
        $expired = true;
        $loop->stop();
    });

    try {
        $listener->start($loop, static function (Connection $peer) use (
            &$received,
            &$accepted,
            $protocol,
            $rejectAuthentication,
            $rejectMethod,
        ): void {
            $accepted = true;
            $state = 0;
            $pending = '';
            $peer->onData(runwireAuthenticatedPeerReader($received, $state, $pending, $protocol, $rejectAuthentication, $rejectMethod));
        });
        $dialer->connect(
            'tcp://' . $listener->address(),
            static function (?Connection $ready, ?Throwable $error) use (
                &$client,
                &$verified,
                &$failure,
                &$completed,
                $loop,
                $protocol,
                $expectedProxy,
                $targetHost,
                $remoteDns,
                $onTunnel,
            ): void {
                if ($error !== null || $ready === null) {
                    $failure = $error ?? new RuntimeException('Authenticated proxy TLS dial failed.');
                    $loop->stop();

                    return;
                }
                $client = $ready;
                $verified = \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::peerName($ready);
                $done = runwireAuthenticatedTunnelCompletion($failure, $completed, $loop, $onTunnel);

                try {
                    if ($protocol === 'http') {
                        (new HttpConnectTunnel(
                            $loop,
                            $ready,
                            new HttpConnectHandshake('user', 'secret', verifiedProxyTransport: true),
                            '127.0.0.1',
                            443,
                            $done,
                            verifiedProxyPeerName: $expectedProxy,
                        ))->start();
                    } else {
                        (new Socks5Tunnel(
                            $loop,
                            $ready,
                            new Socks5Handshake(remoteDns: $remoteDns, username: 'user', password: 'secret', verifiedProxyTransport: true),
                            $targetHost,
                            443,
                            $done,
                            verifiedProxyPeerName: $expectedProxy,
                        ))->start();
                    }
                } catch (Throwable $problem) {
                    $failure = $problem;
                    $loop->stop();
                }
            },
            new DialOptions(tls: new TlsClientOptions('localhost', caFile: $caFile, alpnProtocols: ['http/1.1'])),
        );
        $loop->run();
        expect($expired)->toBeFalse();

        return [
            'received' => $received,
            'verified' => $verified,
            'error' => $failure,
            'completed' => $completed,
            'accepted' => $accepted,
        ];
    } finally {
        $loop->cancel($watchdog);
        $client?->abort();
        $listener->abortConnections();
        $listener->close();
        $dialer->close();
        unlink($caFile);
        unlink($keyFile);
        rmdir($dir);
        expect($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    }
}

it('sends authenticated CONNECT only over an independently verified proxy TLS socket', function (): void {
    $result = runwireAuthenticatedProxyInterop('http');
    expect($result['error'])->toBeNull()
        ->and($result['accepted'])->toBeTrue()
        ->and($result['verified'])->toBe('localhost')
        ->and($result['completed'])->toBe(1)
        ->and($result['received'])->toContain('CONNECT 127.0.0.1:443 HTTP/1.1')
        ->and($result['received'])->toContain('Proxy-Authorization: Basic ' . base64_encode('user:secret'));
});

it('negotiates password-authenticated SOCKS5 over verified TLS with one terminal callback', function (): void {
    $result = runwireAuthenticatedProxyInterop('socks5');
    expect($result['error'])->toBeNull()
        ->and($result['accepted'])->toBeTrue()
        ->and($result['verified'])->toBe('localhost')
        ->and($result['completed'])->toBe(1)
        ->and($result['received'])->toBe("\x05\x01\x00\x01\x7f\x00\x00\x01\x01\xbb");
});

it('rejects authenticated CONNECT before writing credentials when configured proxy TLS peer mismatches', function (): void {
    $result = runwireAuthenticatedProxyInterop('http', 'wrong.example');
    expect($result['error'])->toBeInstanceOf(LogicException::class)
        ->and($result['verified'])->toBe('localhost')
        ->and($result['received'])->toBe('')
        ->and($result['completed'])->toBe(0);
});

it('rejects live SOCKS5 password authentication failure before submitting CONNECT', function (): void {
    $result = runwireAuthenticatedProxyInterop('socks5', 'localhost', true);
    expect($result['error'])->toBeInstanceOf(RuntimeException::class)
        ->and($result['verified'])->toBe('localhost')
        ->and($result['accepted'])->toBeTrue()
        ->and($result['completed'])->toBe(1)
        ->and($result['received'])->toBe('');
});

it('sends hostname to an authenticated TLS SOCKS5 proxy only with explicit remote DNS opt-in', function (): void {
    $result = runwireAuthenticatedProxyInterop('socks5', targetHost: 'origin.example', remoteDns: true);
    $hostname = 'origin.example';
    $expected = "\x05\x01\x00\x03" . chr(strlen($hostname)) . $hostname . "\x01\xbb";
    expect($result['error'])->toBeNull()
        ->and($result['verified'])->toBe('localhost')
        ->and($result['completed'])->toBe(1)
        ->and($result['received'])->toBe($expected);
});

it('refuses to leak local-only SOCKS5 DNS over authenticated TLS before any greeting', function (): void {
    $result = runwireAuthenticatedProxyInterop('socks5', targetHost: 'origin.example');
    expect($result['error'])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($result['verified'])->toBe('localhost')
        ->and($result['received'])->toBe('')
        ->and($result['completed'])->toBe(0);
});

it('rejects SOCKS5 password-authentication downgrade over live verified TLS before disclosing credentials', function (): void {
    $result = runwireAuthenticatedProxyInterop('socks5', rejectMethod: true);
    expect($result['error'])->toBeInstanceOf(RuntimeException::class)
        ->and($result['verified'])->toBe('localhost')
        ->and($result['received'])->toBe('')
        ->and($result['completed'])->toBe(1);
});

it('rejects mismatched SOCKS5 verified TLS proxy identity before any request bytes', function (): void {
    $result = runwireAuthenticatedProxyInterop('socks5', expectedProxy: 'wrong.example');
    expect($result['error'])->toBeInstanceOf(LogicException::class)
        ->and($result['verified'])->toBe('localhost')
        ->and($result['received'])->toBe('')
        ->and($result['completed'])->toBe(0);
});

it('closes a real verified HTTPS CONNECT proxy when nested origin TLS is unavailable', function (): void {
    $nestedState = null;
    $nestedCompleted = 0;
    $result = runwireAuthenticatedProxyInterop(
        'http',
        onTunnel: static function (Connection $proxy) use (&$nestedState, &$nestedCompleted): void {
            expect(fn() => \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::assertOrigin($proxy, 'https://proxy.example/'))
                ->toThrow(\InvalidArgumentException::class, 'Encrypted proxy tunnel');
            expect(fn() => $proxy->upgradeToVerifiedTls(
                new TlsClientOptions('origin.example'),
                static function () use (&$nestedCompleted): void {
                    ++$nestedCompleted;
                },
            ))->toThrow(LogicException::class, 'TLS-over-TLS proxy nesting is unavailable');
            $nestedState = $proxy->state();
        },
    );

    expect($result['error'])->toBeNull()
        ->and($result['verified'])->toBe('localhost')
        ->and($result['completed'])->toBe(1)
        ->and($result['received'])->toContain('CONNECT 127.0.0.1:443 HTTP/1.1')
        ->and($nestedState)->toBe(ConnectionState::CLOSED)
        ->and($nestedCompleted)->toBe(0);
});

/**
 * @return \Closure(?Connection,?Throwable):void
 */
function runwireAuthenticatedTunnelCompletion(?Throwable &$failure, int &$completed, SelectLoop $loop, ?Closure $onTunnel): \Closure
{
    return static function (?Connection $tunneled, ?Throwable $failureReason) use (
        &$failure,
        &$completed,
        $loop,
        $onTunnel,
    ): void {
        ++$completed;
        $failure = $failureReason;
        if ($failureReason === null) {
            \PHPUnit\Framework\Assert::assertNotNull($tunneled);
            $onTunnel?->__invoke($tunneled);
        }
        $loop->stop();
    };
}

/**
 * @return \Closure(Connection):void
 */
function runwireAuthenticatedPeerReader(string &$received, int &$state, string &$pending, string $protocol, bool $rejectAuthentication, bool $rejectMethod): \Closure
{
    return static function (Connection $ready) use (
        &$received,
        &$state,
        &$pending,
        $protocol,
        $rejectAuthentication,
        $rejectMethod,
    ): void {
        $pending .= $ready->read();
        if ($protocol === 'http') {
            runwireAuthenticatedHttpReply($ready, $received, $pending);

            return;
        }
        if (runwireAuthenticatedSocksNegotiate($ready, $state, $pending, $rejectAuthentication, $rejectMethod)) {
            return;
        }
        runwireAuthenticatedSocksConnect($ready, $received, $state, $pending);
    };
}

/** @throws \Throwable */
function runwireAuthenticatedHttpReply(Connection $ready, string &$received, string &$pending): void
{
    if (!str_contains($pending, "\r\n\r\n")) {
        return;
    }
    $received = $pending;
    $pending = '';
    $ready->write("HTTP/1.1 200 Connection Established\r\n\r\n");

}

/** @throws \Throwable */
function runwireAuthenticatedSocksNegotiate(Connection $ready, int &$state, string &$pending, bool $rejectAuthentication, bool $rejectMethod): bool
{
    if ($state === 0 && strlen($pending) >= 3) {
        expect($pending)->toBe("\x05\x01\x02");
        $pending = '';
        $state = 1;
        $ready->write($rejectMethod ? "\x05\x00" : "\x05\x02");

        return true;
    }
    if ($state === 1 && strlen($pending) >= 13) {
        expect($pending)->toBe("\x01\x04user\x06secret");
        $pending = '';
        $state = $rejectAuthentication ? 3 : 2;
        $ready->write($rejectAuthentication ? "\x01\x01" : "\x01\x00");

        return true;
    }

    return false;
}

/** @throws \Throwable */
function runwireAuthenticatedSocksConnect(Connection $ready, string &$received, int &$state, string &$pending): void
{
    if ($state === 2 && strlen($pending) >= 5) {
        $length = match (ord($pending[3])) {
            1 => 10,
            4 => 22,
            3 => 7 + ord($pending[4]),
            default => throw new RuntimeException('Invalid SOCKS5 test peer address type.'),
        };
        if (strlen($pending) < $length) {
            return;
        }

        $received = $pending;
        $pending = '';
        $state = 3;
        $ready->write("\x05\x00\x00\x01\x7f\x00\x00\x01\x01\xbb");
    } elseif ($state === 3 && $pending !== '') {
        $received = $pending;
    }
}
