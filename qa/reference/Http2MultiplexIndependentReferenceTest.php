<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http2MultiplexConnection;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Tests\Support\ReferenceManagedPool;
use Infocyph\Runwire\Tests\Support\ReferenceUploadSource;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/Support/ReferenceUploadSource.php';
require_once __DIR__ . '/Support/ReferenceManagedPool.php';

foreach ([
    'reversed independent responses' => 'default',
    'fixed H2 pool with independent siblings' => 'managed-fixed-h2',
    'dynamic negotiated H2 pool with independent siblings' => 'managed-h2',
    'dynamic H1 ALPN fallback reuse' => 'managed-h1',
    'dynamic H2 upload with independent sibling' => 'managed-upload',
    'dynamic pooled deadline preserves an authenticated sibling' => 'managed-deadline',
    'dynamic pooled slow response preserves sibling progress' => 'managed-slow',
    'pooled H2 redirect and Retry-After reuse' => 'managed-policy-h2',
    'pooled H1 fallback redirect and Retry-After reuse' => 'managed-policy-h1',
    'flow-controlled upload with independent GET sibling' => 'upload',
    'large flow-control windows and sibling fairness' => 'flow',
    'authenticated RST cancel with continuing sibling' => 'cancel',
    'slow H2 stream does not starve live sibling' => 'slow',
    'peer PING acknowledgment on the same TLS socket' => 'ping',
    'request deadline resets only its own stream' => 'deadline',
    'HEAD metadata and sibling GET body' => 'head',
    'peer reset isolates a live sibling' => 'reset',
    'graceful GOAWAY drains the accepted stream' => 'goaway',
] as $scenario => $mode) {
    it('interoperates with upstream hyper-h2 over real TLS for parallel streams and flow credit: ' . $scenario, function () use ($mode): void {
        if (!function_exists('proc_open') || !extension_loaded('openssl')) {
            throw new RuntimeException('Independent H2 multiplexer QA requires process and OpenSSL tooling.');
        }
        $probe = [];
        $status = 0;
        exec('python3 -c ' . escapeshellarg('import h2.connection'), $probe, $status);
        Assert::assertSame(0, $status, 'Independent upstream hyper-h2 is mandatory.');

        $dir = sys_get_temp_dir() . '/runwire-h2-multiplex-' . bin2hex(random_bytes(6));
        Assert::assertTrue(mkdir($dir, 0700));
        $config = $dir . '/openssl.cnf';
        $cert = $dir . '/cert.pem';
        $keyFile = $dir . '/key.pem';
        file_put_contents($config, "[req]\ndistinguished_name=req_dn\nreq_extensions=v3_req\n[req_dn]\n[v3_req]\nsubjectAltName=IP:127.0.0.1,DNS:localhost\n");
        $loop = null;
        $dialer = null;
        $state = new class {
            /** @var array<string, string> */
            public array $bodies = [];

            /** @var array<string, ?Throwable> */
            public array $errors = [];

            /** @var array<string, array{int, ?string}> */
            public array $headers = [];

            public ?Http2MultiplexConnection $owner = null;

            public int $ready = 0;

            public function close(): void
            {
                $this->owner?->close();
            }
        };
        $watchdog = null;
        $process = null;
        $pipes = [];

        try {
            $key = openssl_pkey_new(['private_key_bits' => 2_048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if (!$key instanceof OpenSSLAsymmetricKey) {
                throw new RuntimeException('Independent H2 multiplexer fixture key generation failed.');
            }

            $csrPrivateKey = $key;
            $csr = openssl_csr_new(['commonName' => 'localhost'], $csrPrivateKey, [
                'config' => $config, 'req_extensions' => 'v3_req', 'digest_alg' => 'sha256',
            ]);
            if (!$csr instanceof OpenSSLCertificateSigningRequest) {
                throw new RuntimeException('Independent H2 multiplexer fixture CSR generation failed.');
            }

            $signed = openssl_csr_sign($csr, null, $key, 1, [
                'config' => $config, 'x509_extensions' => 'v3_req', 'digest_alg' => 'sha256',
            ]);
            if (!$signed instanceof OpenSSLCertificate) {
                throw new RuntimeException('Independent H2 multiplexer certificate signing failed.');
            }
            openssl_x509_export($signed, $certificate);

            openssl_pkey_export($key, $private);
            file_put_contents($cert, $certificate);
            file_put_contents($keyFile, $private);

            $peerCommand = [
                'python3',
                '-u',
                dirname(__DIR__, 2) . '/tests/fixtures/h2_multiplex_reference_peer.py',
                $cert,
                $keyFile,
            ];
            if ($mode !== 'default') {
                $peerCommand[] = $mode;
            }

            $process = proc_open(
                $peerCommand,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            Assert::assertTrue(is_resource($process));
            stream_set_timeout($pipes[1], 5);
            $portText = fgets($pipes[1]);
            Assert::assertIsString($portText);
            $port = (int) trim($portText);
            Assert::assertGreaterThan(0, $port);
            Assert::assertLessThanOrEqual(65_535, $port);

            $loop = new SelectLoop();
            $dialer = new Dialer($loop);
            $watchdog = $loop->delay(7.0, static function () use ($loop): void {
                $loop->stop();
            });
            if (str_starts_with($mode, 'managed-')) {
                new ReferenceManagedPool()->verify($loop, $dialer, $port, $cert, $mode);
            } else {
                $dialer->connect(
                    'tcp://127.0.0.1:' . $port,
                    static function (?Connection $connection, ?Throwable $failure) use (
                        $loop,
                        $port,
                        $state,
                        $mode,
                    ): void {
                        if ($connection === null || $failure !== null) {
                            $state->errors['dial'] = $failure ?? new RuntimeException('Missing TLS connection.');
                            $loop->stop();

                            return;
                        }
                        Assert::assertTrue($connection->isEncrypted());
                        Assert::assertSame('h2', $connection->negotiatedProtocol());
                        $state->owner = new Http2MultiplexConnection(
                            $loop,
                            $connection,
                            static function (Http2MultiplexConnection $transport) use (
                                $state,
                                $loop,
                                $port,
                                $mode,
                            ): void {
                                ++$state->ready;
                                $firstStreamId = 0;
                                foreach (['one', 'two'] as $path) {
                                    $upload = $mode === 'upload' && $path === 'one';
                                    $streamId = $transport->request(
                                        new ClientRequest(
                                            $upload ? 'POST' : ($mode === 'head' && $path === 'one' ? 'HEAD' : 'GET'),
                                            'https://127.0.0.1:' . $port . '/multiplex/' . $path,
                                            body: $upload ? new ReferenceUploadSource() : null,
                                            deadline: $mode === 'deadline' && $path === 'one'
                                                ? RequestDeadline::afterSeconds(0.5, hrtime(true))
                                                : null,
                                        ),
                                        static function (int $status, Headers $received) use ($state, $path, $mode): void {
                                            if ($mode === 'head' && $path === 'one') {
                                                Assert::assertSame('4096', $received->first('content-length'));
                                            }
                                            $state->headers[$path] = [$status, $received->first('x-reference-server')];
                                        },
                                        static function (string $chunk) use ($state, $path): void {
                                            $state->bodies[$path] = ($state->bodies[$path] ?? '') . $chunk;
                                        },
                                        static function (?Throwable $error) use ($state, $path, $loop): void {
                                            $state->errors[$path] = $error;
                                            if (array_key_exists('one', $state->errors) && array_key_exists('two', $state->errors)) {
                                                $loop->stop();
                                            }
                                        },
                                    );
                                    if ($path === 'one') {
                                        $firstStreamId = $streamId;
                                    }
                                }
                                if ($mode === 'cancel') {
                                    $transport->cancel($firstStreamId);
                                }
                            },
                            maxConcurrentStreams: 2,
                        );
                        $state->owner->start();
                    },
                    new DialOptions(tls: new TlsClientOptions('127.0.0.1', caFile: $cert, alpnProtocols: ['h2'])),
                );
                $loop->run();
                Assert::assertSame(1, $state->ready);
                Assert::assertCount(2, $state->errors);
                if (!array_key_exists('one', $state->errors) || !array_key_exists('two', $state->errors)) {
                    throw new RuntimeException('Multiplex reference did not complete both requested streams.');
                }
                if (in_array($mode, ['cancel', 'deadline', 'reset'], true)) {
                    Assert::assertInstanceOf(RuntimeException::class, $state->errors['one']);
                    if ($mode === 'deadline') {
                        Assert::assertStringContainsString('deadline', $state->errors['one']->getMessage());
                    } elseif ($mode === 'reset') {
                        Assert::assertStringContainsString('RST_STREAM', $state->errors['one']->getMessage());
                    }
                    Assert::assertNull($state->errors['two']);
                    Assert::assertSame(['two' => [200, 'hyper-h2-multiplex']], $state->headers);
                    Assert::assertSame(['two' => 'hyper-h2-second'], $state->bodies);
                } elseif ($mode === 'goaway') {
                    Assert::assertNull($state->errors['one']);
                    Assert::assertInstanceOf(RuntimeException::class, $state->errors['two']);
                    Assert::assertStringContainsString('GOAWAY', $state->errors['two']->getMessage());
                    Assert::assertSame(['one' => [200, 'hyper-h2-multiplex']], $state->headers);
                    Assert::assertSame(['one' => 'hyper-h2-first'], $state->bodies);
                } else {
                    Assert::assertNull($state->errors['one']);
                    Assert::assertNull($state->errors['two']);
                    Assert::assertSame([
                        'two' => [200, 'hyper-h2-multiplex'],
                        'one' => [200, 'hyper-h2-multiplex'],
                    ], $state->headers);
                    Assert::assertSame(match ($mode) {
                        'flow' => ['two' => str_repeat('3', 131_072), 'one' => str_repeat('1', 131_072)],
                        'head' => ['two' => 'hyper-h2-second'],
                        'slow' => ['two' => 'slow-second', 'one' => 'hyper-h2-first'],
                        default => ['two' => 'hyper-h2-second', 'one' => 'hyper-h2-first'],
                    }, $state->bodies);
                }
                Assert::assertInstanceOf(Http2MultiplexConnection::class, $state->owner);
                Assert::assertSame(0, $state->owner->activeCount());
            }

            // A successful PHP callback sequence alone is not the independent
            // peer's verdict. Require its natural successful exit before teardown.
            $peerDeadline = hrtime(true) + 2_000_000_000;
            do {
                $peerStatus = proc_get_status($process);
                if (!$peerStatus['running']) {
                    break;
                }
                usleep(10_000);
            } while (hrtime(true) < $peerDeadline);
            Assert::assertFalse($peerStatus['running'], 'Independent reference peer did not finish.');
            Assert::assertSame(0, $peerStatus['exitcode'], 'Independent reference peer rejected the exchange.');
        } finally {
            $state->close();
            $dialer?->close();
            if ($loop instanceof SelectLoop && $watchdog !== null) {
                $loop->cancel($watchdog);
            }
            if (is_resource($process)) {
                $processState = proc_get_status($process);
                if ($processState['running']) {
                    proc_terminate($process);
                }
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if (is_resource($process)) {
                proc_close($process);
            }
            foreach ([$keyFile, $cert, $config] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir);
        }
        Assert::assertSame(0, $loop->diagnostics()->readWatchers);
        Assert::assertSame(0, $loop->diagnostics()->writeWatchers);
        Assert::assertSame(0, $loop->diagnostics()->timersActive);
    });
}
