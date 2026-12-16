<?php

declare(strict_types=1);

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http2OutboundClient;
use Infocyph\Runwire\Interop\Psr\PsrMessageBridge;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameParser;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\ListenerOptions;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\Network\TlsOptions;
use Nyholm\Psr7\Request;

it('rejects H2 plaintext, origin substitution and disallowed ALPN before socket admission', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $dialer = new Dialer($loop);
    $race = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
    $headers = static function (): void {};
    $body = static function (): void {};
    $complete = static function (): void {};
    try {
        $plaintext = new ClientRequest(
            'GET',
            'http://example.test/',
            protocol: new ClientProtocolPolicy(ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true),
        );
        expect(fn() => Http2OutboundClient::connect($loop, $race, $plaintext, $headers, $body, $complete))
            ->toThrow(InvalidArgumentException::class, 'HTTPS');
        expect(fn() => Http2OutboundClient::connect(
            $loop, $race, new ClientRequest('GET', 'HTTPS://example.test/'), $headers, $body, $complete,
            new DialOptions(tls: new TlsClientOptions('other.invalid', alpnProtocols: ['h2'])),
        ))->toThrow(InvalidArgumentException::class, 'exact requested origin');
        expect(fn() => Http2OutboundClient::connect(
            $loop, $race, new ClientRequest('GET', 'https://example.test/'), $headers, $body, $complete,
            new DialOptions(tls: new TlsClientOptions('example.test', alpnProtocols: ['h2', 'http/1.1'])),
        ))->toThrow(InvalidArgumentException::class, 'h2-only ALPN');
        expect($race->pendingCount())->toBe(0)
            ->and($dialer->pendingCount())->toBe(0)
            ->and($executor->diagnostics()['submitted'])->toBe(0);
    } finally {
        $race->close();
        $dialer->close();
        $executor->close();
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('runs real verified TLS h2 requests against a separate reference frame-speaking server', function (bool $pooled, bool $goAway): void {
    $directory = sys_get_temp_dir() . '/runwire-h2-peer-' . bin2hex(random_bytes(6));
    expect(mkdir($directory, 0700))->toBeTrue();
    $config = $directory . '/openssl.cnf';
    $certFile = $directory . '/certificate.pem';
    $keyFile = $directory . '/private.pem';
    file_put_contents($config, "[req]\ndistinguished_name=req_dn\nreq_extensions=v3_req\n[req_dn]\n[v3_req]\nsubjectAltName=IP:127.0.0.1,DNS:localhost\n");
    $key = openssl_pkey_new(['private_key_bits' => 2_048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$key instanceof \OpenSSLAsymmetricKey) {
        throw new RuntimeException('Unable to create independent HTTP/2 signing key.');
    }
    $signingKey = $key;
    $csr = openssl_csr_new(['commonName' => 'localhost'], $key, [
        'config' => $config, 'req_extensions' => 'v3_req', 'digest_alg' => 'sha256',
    ]);
    if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
        throw new RuntimeException('Unable to construct independent HTTP/2 signing request.');
    }
    $cert = openssl_csr_sign($csr, null, $signingKey, 1, [
        'config' => $config, 'x509_extensions' => 'v3_req', 'digest_alg' => 'sha256',
    ]);
    if (!$cert instanceof \OpenSSLCertificate) {
        throw new RuntimeException('Unable to sign independent HTTP/2 peer certificate.');
    }
    if (!openssl_x509_export($cert, $certificate) || !openssl_pkey_export($signingKey, $private)) {
        throw new RuntimeException('Unable to export the independent HTTP/2 TLS identity.');
    }
    file_put_contents($certFile, $certificate);
    file_put_contents($keyFile, $private);

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $dialer = new Dialer($loop);
    $race = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
    $listener = null;
    $pool = null;
    $peers = [];
    $requests = [];
    $status = null;
    $body = '';
    $completed = 0;
    $failure = null;
    $watchdog = $loop->delay(3.0, static function () use ($loop): void { $loop->stop(); });

    try {
        $listener = TcpListener::bind(
            '127.0.0.1:0',
            new ListenerOptions(maxConnections: 2),
            new ConnectionLimits(),
            new TlsOptions($certFile, $keyFile, alpnProtocols: ['h2']),
        );
        $listener->start($loop, static function (Connection $peer) use (&$peers, &$requests, $goAway): void {
            $peers[] = $peer;
            $buffer = '';
            $preface = false;
            $frames = new FrameParser();
            $decoder = new Decoder();
            $encoder = new Encoder();
            $peer->onData(static function (Connection $server) use (&$buffer, &$preface, &$requests, $frames, $decoder, $encoder, $goAway): void {
                $buffer .= $server->read();
                if (!$preface) {
                    if (strlen($buffer) < strlen(Http2Connection::CLIENT_PREFACE)) {
                        return;
                    }
                    expect(str_starts_with($buffer, Http2Connection::CLIENT_PREFACE))->toBeTrue();
                    $buffer = substr($buffer, strlen(Http2Connection::CLIENT_PREFACE));
                    $preface = true;
                    $server->write(FrameWriter::encode(FrameWriter::settings([3 => 1])));
                }
                foreach ($frames->push($buffer) as $frame) {
                    if ($frame->knownType() !== FrameType::HEADERS) {
                        continue;
                    }
                    $requests[] = $decoder->decode($frame->payload);
                    if ($goAway && count($requests) === 1) {
                        $server->write(FrameWriter::encode(FrameWriter::goAway($frame->streamId, \Infocyph\Runwire\Http\Http2\Enum\ErrorCode::NO_ERROR)));
                    }
                    $head = $encoder->encode([[':status', '200'], ['content-type', 'text/plain']]);
                    $server->write(FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, $frame->streamId, $head))
                        . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, $frame->streamId, 'h2-good')));
                }
                $buffer = '';
            });
        });
        $address = $listener->address();
        $separator = strrpos($address, ':');
        if ($separator === false) {
            throw new RuntimeException('HTTP/2 listener did not report a port.');
        }
        $port = (int) substr($address, $separator + 1);
        $origin = 'https://127.0.0.1:' . $port;
        $options = new DialOptions(tls: new TlsClientOptions('127.0.0.1', caFile: $certFile, alpnProtocols: ['h2']));
        $protocol = new ClientProtocolPolicy(ProtocolVersion::HTTP_2, [ProtocolVersion::HTTP_2]);
        $request = new ClientRequest('GET', $origin . '/verified', protocol: $protocol);
        $onHeaders = static function (int $code) use (&$status): void { $status = $code; };
        $onBody = static function (string $chunk) use (&$body): void { $body .= $chunk; };
        if ($pooled) {
            $pool = new \Infocyph\Runwire\Http\Client\PooledHttp2Session($loop, $race, $origin, 'test-tenant', 'test-trust', $options, maxConnections: 1, maxStreams: 2, maxWaiting: 2, idleSeconds: 0.05, enableMetrics: true);
            $dispatcher = \Infocyph\Runwire\Http\Client\HttpOutboundDispatcher::pooled($loop, $race, $pool);
            expect(fn() => $dispatcher->send(new ClientRequest('GET', 'https://other.test/', protocol: $protocol), $onHeaders, $onBody, static function (): void {}))->toThrow(InvalidArgumentException::class);
            $done = static function (?Throwable $error) use (&$completed, &$failure, $loop): void {
                ++$completed;
                $failure ??= $error;
                if ($completed === 2) {
                    $loop->stop();
                } elseif ($completed === 3) {
                    $loop->delay(0.15, static function () use ($loop): void { $loop->stop(); });
                }
            };
            $cancelled = 0;
            $cancelledHandle = $dispatcher->send($request, $onHeaders, $onBody, static function (?Throwable $error) use (&$cancelled): void {
                expect($error)->toBeInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class);
                ++$cancelled;
            });
            expect($cancelledHandle->cancel())->toBeTrue()
                ->and($cancelledHandle->settled())->toBeTrue()
                ->and($cancelled)->toBe(1);
            $first = $dispatcher->send($request, $onHeaders, $onBody, $done);
            $second = $dispatcher->send($request, $onHeaders, $onBody, $done);
            expect(fn() => $dispatcher->send($request, $onHeaders, $onBody, $done))->toThrow(OverflowException::class);
            expect($pool->diagnostics()['waiting'])->toBe(2);
            $loop->run();
            expect($first->settled())->toBeTrue()
                ->and($second->settled())->toBeTrue();
            expect($pool->diagnostics()['connections'])->toBe(1);
            usleep(75_000);
            $third = $dispatcher->send($request, $onHeaders, $onBody, $done);
            $loop->run();
            expect($third->settled())->toBeTrue()
                ->and($pool->diagnostics())->toBe(['connections' => 0, 'waiting' => 0, 'streams' => 0]);
            $metrics = $pool->metrics();
            expect($metrics)->toMatchArray([
                'enabled' => true, 'admissions' => 3, 'fresh_streams' => $goAway ? 3 : 2,
                'reuse_hits' => $goAway ? 0 : 1, 'fresh_dial_slots' => $goAway ? 3 : 2, 'rejected' => 1,
                'waiter_overflow' => 1, 'wait_samples' => 4,
            ]);
            \PHPUnit\Framework\Assert::assertIsInt($metrics['wait_total_ns']);
            \PHPUnit\Framework\Assert::assertIsInt($metrics['wait_max_ns']);
            expect($metrics['wait_total_ns'])->toBeGreaterThanOrEqual($metrics['wait_max_ns']);
        } else {
            Http2OutboundClient::connect(
                $loop,
                $race,
                $request,
                $onHeaders,
                $onBody,
                static function (?Connection $unused, ?Throwable $error) use (&$completed, &$failure, $loop): void {
                    expect($unused)->toBeNull();
                    ++$completed;
                    $failure = $error;
                    $loop->stop();
                },
                $options,
            );
            $loop->run();
        }
        expect($completed)->toBe($pooled ? 3 : 1)
            ->and($failure)->toBeNull()
            ->and($status)->toBe(200)
            ->and($body)->toBe($pooled ? 'h2-goodh2-goodh2-good' : 'h2-good')
            ->and($peers)->toHaveCount($goAway ? 3 : ($pooled ? 2 : 1))
            ->and($requests)->toHaveCount($pooled ? 3 : 1);
        foreach ($requests as $headers) {
            expect($headers)->toContain([':method', 'GET'], [':path', '/verified']);
        }
    } finally {
        $pool?->close();
        $loop->cancel($watchdog);
        foreach ($peers as $peer) {
            $peer->abort();
        }
        $listener?->abortConnections();
        $listener?->close();
        $race->close();
        $dialer->close();
        $executor->close();
        unlink($certFile);
        unlink($keyFile);
        unlink($config);
        rmdir($directory);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([[false, false], [true, false], [true, true]]);

it('rejects pending PSR HTTP/2 destinations before DNS and TLS admission', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $resolver = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $protocol = new ClientProtocolPolicy(ProtocolVersion::HTTP_2, [ProtocolVersion::HTTP_2]);
    $pending = PsrMessageBridge::outboundRequest(new Request('GET', 'https://example.test/blocked'), $protocol);

    try {
        expect(fn() => Http2OutboundClient::connect(
            $loop, $resolver, $pending,
            static function (): void {}, static function (): void {}, static function (): void {},
        ))->toThrow(InvalidArgumentException::class, 'destination policy');
        expect($resolver->pendingCount())->toBe(0)
            ->and($numeric->pendingCount())->toBe(0)
            ->and($executor->diagnostics()['submitted'])->toBe(0);
    } finally {
        $resolver->close();
        $numeric->close();
        $executor->close();
    }
});
