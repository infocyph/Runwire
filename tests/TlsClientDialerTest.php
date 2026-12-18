<?php

declare(strict_types=1);


namespace Infocyph\Runwire\Tests;

require_once __DIR__ . '/Support/SocketFixture.php';


use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\ListenerOptions;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\Network\TlsOptions;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * @return array{string, string, string}
 * @throws \RuntimeException
 */
function runwireClientTlsIdentity(): array
{
    $directory = sys_get_temp_dir() . '/runwire-client-tls-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create TLS identity fixture directory.');
    }
    $key = openssl_pkey_new(['private_key_bits' => 2_048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === false) {
        throw new \RuntimeException('Unable to generate Tls Client Dialer Test private key.');
    }
    $signingKey = $key;
    $csr = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
    if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
        throw new \RuntimeException('Unable to create Tls Client Dialer Test certificate request.');
    }
    $cert = openssl_csr_sign($csr, null, $signingKey, 1, ['digest_alg' => 'sha256']);
    if ($cert === false) {
        throw new \RuntimeException('Unable to sign Tls Client Dialer Test certificate.');
    }
    \PHPUnit\Framework\Assert::assertIsArray(openssl_x509_parse($cert));
    openssl_x509_export($cert, $certPem);
    openssl_pkey_export($signingKey, $keyPem);
    $certificate = $directory . '/cert.pem';
    $private = $directory . '/key.pem';
    file_put_contents($certificate, $certPem);
    file_put_contents($private, $keyPem);

    return [$directory, $certificate, $private];
}

/** @param array{string, string, string} $identity */
function runwireRemoveClientTlsIdentity(array $identity): void
{
    [$directory, $cert, $key] = $identity;
    unlink($cert);
    unlink($key);
    rmdir($directory);
}

/**
 * @param array{string, string, string} $identity
 * @param list<string>|null $serverAlpn
 * @param array<string, mixed>|null $serverExtraContext
 * @return array{?Connection, ?Throwable, bool, int}
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 * @throws \Infocyph\Runwire\Exception\ListenerException
 * @throws \LogicException
 * @throws \RuntimeException
 * @throws \Throwable
 */
function runwireClientTlsAttempt(
    array $identity,
    string $peer,
    ?string $caFile,
    ?int $serverCryptoMethod = null,
    ?array $serverAlpn = null,
    ?array $serverExtraContext = null,
    ?TlsClientOptions $clientOptions = null,
    bool $serverRequiresClientCertificate = false,
): array {
    [, $certificate, $private] = $identity;
    $loop = new SelectLoop();
    $listener = TcpListener::bind(
        '127.0.0.1:0',
        new ListenerOptions(maxConnections: 4),
        new ConnectionLimits(),
        new TlsOptions(
            $certificate,
            $private,
            alpnProtocols: $serverAlpn ?? ['h2', 'http/1.1'],
            handshakeTimeoutSeconds: 1.0,
            cryptoMethod: $serverCryptoMethod,
            extraContext: $serverExtraContext ?? [],
            requireClientCertificate: $serverRequiresClientCertificate,
        ),
    );
    $accepted = false;
    $clientState = new class {
        public bool $resolved = false;
    };
    $listener->start($loop, static function (Connection $connection) use (&$accepted, $clientState, $loop): void {
        $accepted = $connection->isEncrypted();
        if ($clientState->resolved) {
            $loop->stop();
        }
    });
    $dialer = new Dialer($loop);
    $connection = null;
    $failure = null;
    $timeout = $loop->delay(1.5, static function () use ($loop): void {
        $loop->stop();
    });
    $endpoint = \Infocyph\Runwire\Network\DialEndpoint::parse('tcp://' . $listener->address());
    \PHPUnit\Framework\Assert::assertNotNull($endpoint->port);
    $port = $endpoint->port;
    $dialer->connect($endpoint, function (?Connection $ready, ?Throwable $error) use (
        &$connection,
        &$failure,
        $clientState,
        &$accepted,
        $loop,
    ): void {
        $connection = $ready;
        $failure = $error;
        $clientState->resolved = true;
        if ($error !== null || $accepted) {
            $loop->stop();
        }
    }, new DialOptions(tls: $clientOptions ?? new TlsClientOptions($peer, caFile: $caFile)));
    $loop->run();
    $loop->cancel($timeout);
    $connection?->abort();
    $listener->abortConnections();
    $listener->close();
    $dialer->close();
    expect($dialer->pendingCount())->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);

    return [$connection, $failure, $accepted, $port];
}

it('establishes a verified nonblocking TLS client connection with explicit trusted root', function (): void {
    runwireOwnedTlsClientDialerTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedTlsClientDialerTestCase01(): void
{
    $identity = runwireClientTlsIdentity();

    try {
        [$connection, $error, $accepted, $port] = runwireClientTlsAttempt($identity, 'localhost', $identity[1]);
        \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $connection);
        expect($error)->toBeNull()
            ->and($connection->isEncrypted())->toBeTrue()
            ->and(\Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::peerName($connection))->toBe('localhost')
            ->and($accepted)->toBeTrue();
        \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::assertOrigin($connection, 'https://LOCALHOST:' . $port . '/');
        $wrongPort = $port === 443 ? 8443 : 443;
        expect(fn() => \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::assertOrigin($connection, 'https://localhost:' . $wrongPort . '/'))
            ->toThrow(InvalidArgumentException::class);
        expect(fn() => \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::assertOrigin($connection, 'https://wrong.invalid/'))
            ->toThrow(InvalidArgumentException::class);
        expect(fn() => \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::register($connection, 'wrong.invalid'))
            ->toThrow(\LogicException::class)
            ->and(\Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::peerName($connection))->toBe('localhost');
        $connection->abort();
    } finally {
        runwireRemoveClientTlsIdentity($identity);
    }
}

it('fails closed on wrong hostname without handing an unverified connection to callers', function (): void {
    runwireOwnedTlsClientDialerTestCase02();
});

/**
 * @throws \Throwable
 */
function runwireOwnedTlsClientDialerTestCase02(): void
{
    $identity = runwireClientTlsIdentity();

    try {
        [$connection, $error] = runwireClientTlsAttempt($identity, 'wrong.invalid', $identity[1]);
        \PHPUnit\Framework\Assert::assertInstanceOf(Throwable::class, $error);
        expect($connection)->toBeNull()
            ->and($error->getMessage())->not->toContain('wrong.invalid', $identity[1]);
    } finally {
        runwireRemoveClientTlsIdentity($identity);
    }
}

it('fails closed on untrusted self-signed TLS server identity', function (): void {
    runwireOwnedTlsClientDialerTestCase03();
});

/**
 * @throws \Throwable
 */
function runwireOwnedTlsClientDialerTestCase03(): void
{
    $identity = runwireClientTlsIdentity();

    try {
        [$connection, $error] = runwireClientTlsAttempt($identity, 'localhost', null);
        \PHPUnit\Framework\Assert::assertInstanceOf(Throwable::class, $error);
        expect($connection)->toBeNull();
    } finally {
        runwireRemoveClientTlsIdentity($identity);
    }
}

it('rejects TLS policy on Unix sockets before opening any outgoing socket', function (): void {
    runwireOwnedTlsClientDialerTestCase04();
});

/**
 * @throws \Throwable
 */
function runwireOwnedTlsClientDialerTestCase04(): void
{
    $loop = new SelectLoop();
    $dialer = new Dialer($loop);
    expect(fn() => $dialer->connect(
        'unix:///tmp/runwire-does-not-exist.sock',
        static function (): void {},
        new DialOptions(tls: new TlsClientOptions('localhost')),
    ))->toThrow(InvalidArgumentException::class)
        ->and($dialer->pendingCount())->toBe(0);
}

it('negotiates both TLS 1.2 and TLS 1.3 with explicit client verification and ALPN', function (): void {
    runwireOwnedTlsClientDialerTestCase05();
});

/**
 * @throws \Throwable
 */
function runwireOwnedTlsClientDialerTestCase05(): void
{
    $identity = runwireClientTlsIdentity();

    try {
        foreach ([STREAM_CRYPTO_METHOD_TLSv1_2_SERVER, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER] as $version) {
            [$connection, $error, $accepted] = runwireClientTlsAttempt(
                $identity,
                'localhost',
                $identity[1],
                $version,
                ['h2', 'http/1.1'],
            );
            \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $connection);
            expect($error)->toBeNull()
                ->and($connection->isEncrypted())->toBeTrue()
                ->and($connection->negotiatedProtocol())->toBe('h2')
                ->and($accepted)->toBeTrue();
            $connection->abort();
        }
    } finally {
        runwireRemoveClientTlsIdentity($identity);
    }
}

it('times out a silent TCP peer during client TLS negotiation and releases every watcher', function (): void {
    runwireOwnedTlsClientDialerTestCase06();
});

/**
 * @throws \Throwable
 */
function runwireOwnedTlsClientDialerTestCase06(): void
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    \PHPUnit\Framework\Assert::assertIsResource($server);
    $address = stream_socket_get_name($server, false);
    \PHPUnit\Framework\Assert::assertIsString($address);
    $loop = new SelectLoop();
    $dialer = new Dialer($loop);
    $accepted = null;
    $loop->onReadable($server, function (mixed $_readyStream, int $watcherId) use (&$accepted, $loop): void {
        $_readyStream = \Infocyph\Runwire\Tests\Support\socketHandle($_readyStream);
        $accepted = stream_socket_accept($_readyStream, 0.0);
        $loop->cancel($watcherId);
    });
    $failures = [];
    $dialer->connect('tcp://' . $address, function ($connection, $failure) use (&$failures, $loop): void {
        expect($connection)->toBeNull();
        $failures[] = $failure;
        $loop->stop();
    }, new DialOptions(
        connectTimeoutSeconds: 0.08,
        tls: new TlsClientOptions('localhost', handshakeTimeoutSeconds: 0.04),
    ));
    $loop->run();
    expect($failures)->toHaveCount(1)
        ->and($failures[0])->toBeInstanceOf(Throwable::class)
        ->and($dialer->pendingCount())->toBe(0);
    $dialer->close();
    if (is_resource($accepted)) {
        fclose($accepted);
    }
    fclose($server);
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
}

it('accepts a trusted mutual TLS client identity using the server trust configuration', function (): void {
    runwireOwnedTlsClientDialerTestCase07();
});

/**
 * @throws \Throwable
 */
function runwireOwnedTlsClientDialerTestCase07(): void
{
    $identity = runwireClientTlsIdentity();

    try {
        $serverContext = [
            'verify_peer' => true,
            'verify_peer_name' => false,
            'allow_self_signed' => false,
            'cafile' => $identity[1],
            'verify_depth' => 8,
        ];
        [$connection, $error, $accepted] = runwireClientTlsAttempt(
            $identity,
            'localhost',
            $identity[1],
            null,
            null,
            $serverContext,
            new TlsClientOptions(
                'localhost',
                caFile: $identity[1],
                clientCertificate: $identity[1],
                clientPrivateKey: $identity[2],
            ),
            true,
        );
        \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $connection);
        expect($error)->toBeNull()
            ->and($connection->isEncrypted())->toBeTrue()
            ->and($accepted)->toBeTrue();
        $connection->abort();
    } finally {
        runwireRemoveClientTlsIdentity($identity);
    }
}

it('never accepts an unauthenticated client into the mutual TLS server application', function (): void {
    runwireOwnedTlsClientDialerTestCase08();
});

/**
 * @throws \Throwable
 */
function runwireOwnedTlsClientDialerTestCase08(): void
{
    $identity = runwireClientTlsIdentity();

    try {
        // A missing client identity produces this expected OpenSSL warning.
        // Do not mask unrelated TLS warnings or relax server verification.
        set_error_handler(static fn(int $severity, string $message): bool => $severity === E_WARNING
            && str_contains($message, 'stream_socket_enable_crypto(): Could not get peer certificate'));

        try {
            [$connection, $error, $accepted] = runwireClientTlsAttempt(
                $identity,
                'localhost',
                $identity[1],
                null,
                null,
                [
                    'verify_peer' => true,
                    'verify_peer_name' => false,
                    'allow_self_signed' => false,
                    'cafile' => $identity[1],
                    'verify_depth' => 8,
                ],
                null,
                true,
            );
        } finally {
            restore_error_handler();
        }
        // In TLS 1.3 a client may transiently report a negotiated channel
        // before it observes a server alert for its missing client identity.
        // The security boundary is server-side verified application admission.
        expect($accepted)->toBeFalse();
        if ($connection === null) {
            \PHPUnit\Framework\Assert::assertInstanceOf(Throwable::class, $error);
        } else {
            expect($error)->toBeNull()
                ->and($connection->isEncrypted())->toBeTrue();
        }
    } finally {
        runwireRemoveClientTlsIdentity($identity);
    }
}

it('drains real verified TLS application bytes without classifying native stream EOF as authenticated close-notify', function (): void {
    $identity = runwireClientTlsIdentity();
    [, $certificate, $key] = $identity;
    $loop = new SelectLoop();
    $listener = TcpListener::bind('127.0.0.1:0', tls: new TlsOptions($certificate, $key));
    $dialer = new Dialer($loop);
    $received = '';
    $eofs = 0;
    $reasons = [];
    $listener->start($loop, static function (Connection $server): void {
        $server->onData(static function (Connection $server): void {
            if ($server->read() === 'ping') {
                expect($server->write('final')->accepted())->toBeTrue();
                $server->closeGracefully();
            }
        });
    });
    $timeout = $loop->delay(2.0, static function () use ($loop): void {
        $loop->stop();
    });

    try {
        $dialer->connect('tcp://' . $listener->address(), static function (?Connection $client, ?Throwable $failure) use (
            &$received,
            &$eofs,
            &$reasons,
            $loop,
        ): void {
            expect($failure)->toBeNull();
            \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $client);
            expect($client->isEncrypted())->toBeTrue()
                ->and(fn() => $client->shutdownWrite())->toThrow(\LogicException::class)
                ->and(fn() => $client->shutdownWriteAfterDrain())->toThrow(\LogicException::class);
            $client->onData(static function (Connection $connection) use (&$received): void {
                $received .= $connection->read();
            });
            $client->onEof(static function () use (&$eofs): void {
                ++$eofs;
            });
            $client->onClose(static function (Connection $connection, \Infocyph\Runwire\Network\Enum\CloseReason $reason) use (&$reasons, $loop): void {
                expect($connection->state())->toBe(\Infocyph\Runwire\Network\Enum\ConnectionState::CLOSED);
                $reasons[] = $reason;
                $loop->stop();
            });
            expect($client->write('ping')->accepted())->toBeTrue();
        }, new DialOptions(tls: new TlsClientOptions('localhost', caFile: $certificate)));
        $loop->run();
        expect($received)->toBe('final')
            ->and($eofs)->toBe(0)
            ->and($reasons)->toBe([\Infocyph\Runwire\Network\Enum\CloseReason::TLS_UNVERIFIED_EOF]);
    } finally {
        $loop->cancel($timeout);
        $dialer->close();
        $listener->abortConnections();
        $listener->close();
        runwireRemoveClientTlsIdentity($identity);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('negotiates verified TLS without an ALPN selection when the server explicitly disables it', function (): void {
    $identity = runwireClientTlsIdentity();
    try {
        [$connection, $error, $accepted] = runwireClientTlsAttempt(
            $identity, 'localhost', $identity[1], serverAlpn: [], serverExtraContext: ['alpn_protocols' => 'h2'],
        );
        \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $connection);
        expect($error)->toBeNull()
            ->and($connection->negotiatedProtocol())->toBeNull()
            ->and($accepted)->toBeTrue();
    } finally {
        runwireRemoveClientTlsIdentity($identity);
    }
});

it('never publishes an untrusted mutual TLS client certificate to the server application', function (int $version): void {
    $server = runwireClientTlsIdentity();
    $untrusted = runwireClientTlsIdentity();
    try {
        [$connection, $error, $accepted] = runwireClientTlsAttempt(
            $server,
            'localhost',
            $server[1],
            serverCryptoMethod: $version,
            serverExtraContext: ['cafile' => $server[1], 'allow_self_signed' => true, 'verify_peer' => false],
            clientOptions: new TlsClientOptions(
                'localhost',
                caFile: $server[1],
                clientCertificate: $untrusted[1],
                clientPrivateKey: $untrusted[2],
            ),
            serverRequiresClientCertificate: true,
        );
        expect($accepted)->toBeFalse();
        if ($connection === null) {
            \PHPUnit\Framework\Assert::assertInstanceOf(Throwable::class, $error);
        } else {
            expect($connection->isEncrypted())->toBeTrue();
        }
    } finally {
        runwireRemoveClientTlsIdentity($untrusted);
        runwireRemoveClientTlsIdentity($server);
    }
})->with([STREAM_CRYPTO_METHOD_TLSv1_2_SERVER, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER]);
