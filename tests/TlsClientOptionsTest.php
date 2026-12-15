<?php

declare(strict_types=1);

use Infocyph\Runwire\Network\TlsClientOptions;

it('enforces peer chain and hostname verification for every client TLS context', function (): void {
    $policy = new TlsClientOptions('example.com');
    $options = $policy->context();
    expect($options['verify_peer'])->toBeTrue()
        ->and($options['verify_peer_name'])->toBeTrue()
        ->and($options['peer_name'])->toBe('example.com')
        ->and($options['SNI_enabled'])->toBeTrue()
        ->and($options['SNI_server_name'])->toBe('example.com')
        ->and($options['allow_self_signed'])->toBeFalse()
        ->and($options['capture_peer_cert'])->toBeTrue()
        ->and($options['disable_compression'])->toBeTrue()
        ->and($options['verify_depth'])->toBe(8)
        ->and($options['alpn_protocols'])->toBe('h2,http/1.1')
        ->and($options['crypto_method'])->toBe($policy->method());
});

it('preserves explicit CA roots and independent ALPN policies without disabling verification', function (): void {
    $caFile = tempnam(sys_get_temp_dir(), 'runwire-client-ca-');
    \PHPUnit\Framework\Assert::assertIsString($caFile);
    try {
        $policy = new TlsClientOptions('localhost', $caFile, null, ['http/1.1']);
        $context = $policy->context();
        expect($context['cafile'])->toBe($caFile)
            ->and($context['alpn_protocols'])->toBe('http/1.1')
            ->and($context['verify_peer'])->toBeTrue()
            ->and($context['verify_peer_name'])->toBeTrue();
    } finally {
        unlink($caFile);
    }
});

it('rejects empty identities, invalid trust roots and unsafe TLS timeout/ALPN settings', function (): void {
    expect(fn() => new TlsClientOptions(''))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TlsClientOptions("bad\0name"))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TlsClientOptions('two words'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TlsClientOptions('example.com', caFile: '/missing/runwire-ca.pem'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TlsClientOptions('example.com', caPath: '/missing/runwire-ca'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TlsClientOptions('example.com', handshakeTimeoutSeconds: INF))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TlsClientOptions('example.com', alpnProtocols: ['h2', 'h2']))
        ->toThrow(InvalidArgumentException::class);
});


it('configures optional outbound client certificate and private-key identity without weakening peer verification', function (): void {
    $certificate = tempnam(sys_get_temp_dir(), 'runwire-mtls-cert-');
    $key = tempnam(sys_get_temp_dir(), 'runwire-mtls-key-');
    \PHPUnit\Framework\Assert::assertIsString($certificate);
    \PHPUnit\Framework\Assert::assertIsString($key);
    try {
        $policy = new TlsClientOptions(
            'localhost',
            clientCertificate: $certificate,
            clientPrivateKey: $key,
            clientPassphrase: 'test-secret',
        );
        $options = $policy->context();
        expect($options['local_cert'])->toBe($certificate)
            ->and($options['local_pk'])->toBe($key)
            ->and($options['passphrase'])->toBe('test-secret')
            ->and($options['verify_peer'])->toBeTrue()
            ->and($options['verify_peer_name'])->toBeTrue()
            ->and($options['verify_depth'])->toBe(8);
    } finally {
        unlink($certificate);
        unlink($key);
    }
});

it('rejects incomplete outbound mutual TLS identities before creating SSL contexts', function (): void {
    expect(fn() => new TlsClientOptions('localhost', clientPrivateKey: '/missing/key.pem'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TlsClientOptions('localhost', clientPassphrase: 'secret'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TlsClientOptions('localhost', clientCertificate: '/missing/cert.pem'))
        ->toThrow(InvalidArgumentException::class);
});


it('requires an explicit CA and bounded verification for mandatory client certificates', function (): void {
    expect(fn() => new \Infocyph\Runwire\Network\TlsOptions(
        localCertificate: __FILE__,
        requireClientCertificate: true,
    ))->toThrow(InvalidArgumentException::class);
    $policy = new \Infocyph\Runwire\Network\TlsOptions(
        localCertificate: __FILE__,
        extraContext: [
            'cafile' => __FILE__,
            'verify_peer' => false,
            'allow_self_signed' => true,
            'verify_depth' => 128,
        ],
        requireClientCertificate: true,
    );
    $context = $policy->context();
    expect($context['verify_peer'])->toBeTrue()
        ->and($context['allow_self_signed'])->toBeFalse()
        ->and($context['capture_peer_cert'])->toBeTrue()
        ->and($context['verify_depth'])->toBe(8);
});

it('accepts only DNS hostnames or unbracketed IP literals as TLS peer identities', function (string $name): void {
    expect((new TlsClientOptions($name))->peerName)->toBe($name);
})->with(['localhost', 'example.com', 'xn--bcher-kva.example', '127.0.0.1', '::1']);

it('rejects wildcard, URI, port and invalid DNS identities before dialing', function (string $name): void {
    expect(fn() => new TlsClientOptions($name))->toThrow(InvalidArgumentException::class);
})->with(['*.example.com', 'https://example.com', 'example.com:443', 'bad/name', 'bad\\name', '-bad.example', 'bad..example', '[::1]']);

it('suppresses SNI for IP literals without relaxing peer identity verification', function (string $peer): void {
    $context = (new TlsClientOptions($peer))->context();
    expect($context['SNI_enabled'])->toBeFalse()
        ->and(array_key_exists('SNI_server_name', $context))->toBeFalse()
        ->and($context['peer_name'])->toBe($peer)
        ->and($context['verify_peer'])->toBeTrue()
        ->and($context['verify_peer_name'])->toBeTrue();
})->with(['127.0.0.1', '::1']);

it('rejects oversized ALPN vectors consistently on both TLS roles', function (): void {
    $protocols = array_map(static fn(int $index): string => str_pad((string) $index, 255, 'x'), range(0, 255));
    expect(fn() => new TlsClientOptions('localhost', alpnProtocols: $protocols))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new \Infocyph\Runwire\Network\TlsOptions(__FILE__, alpnProtocols: $protocols))->toThrow(InvalidArgumentException::class);
});

it('does not allow server extra context to re-enable explicitly disabled ALPN', function (): void {
    $context = (new \Infocyph\Runwire\Network\TlsOptions(__FILE__, alpnProtocols: [], extraContext: ['alpn_protocols' => 'h2']))->context();
    expect(array_key_exists('alpn_protocols', $context))->toBeFalse();
});

it('rejects any malformed explicit mutual TLS trust setting even when the other setting exists', function (): void {
    expect(fn() => new \Infocyph\Runwire\Network\TlsOptions(
        __FILE__, extraContext: ['cafile' => __FILE__, 'capath' => '/missing/runwire-ca'], requireClientCertificate: true,
    ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new \Infocyph\Runwire\Network\TlsOptions(
            __FILE__, extraContext: ['cafile' => false, 'capath' => __DIR__], requireClientCertificate: true,
        ))->toThrow(InvalidArgumentException::class);
});

it('applies the entire verified TLS policy through the supported native bulk context setter', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$stream, $peer] = $pair;
    try {
        stream_context_set_options($stream, ['ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
        ]]);
        $policy = new TlsClientOptions('example.com', alpnProtocols: ['http/1.1']);
        $options = $policy->context();
        stream_context_set_options($stream, ['ssl' => $options]);
        $configured = stream_context_get_options($stream)['ssl'] ?? null;
        \PHPUnit\Framework\Assert::assertIsArray($configured);
        ksort($configured);
        ksort($options);
        expect($configured)->toBe($options);
    } finally {
        fclose($stream);
        fclose($peer);
    }
});

it('creates the native server TLS context once with complete verified policy options', function (): void {
    $options = (new \Infocyph\Runwire\Network\TlsOptions(
        __FILE__,
        alpnProtocols: ['http/1.1'],
        extraContext: ['cafile' => __FILE__],
        requireClientCertificate: true,
    ))->context();
    $context = stream_context_create(['ssl' => $options]);
    expect(stream_context_get_options($context))->toBe(['ssl' => $options]);
});
