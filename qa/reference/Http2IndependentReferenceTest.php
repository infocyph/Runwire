<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Client\ClientGzipResponse;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRedirectRetryPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Client\Http2OutboundClient;
use Infocyph\Runwire\Http\Client\HttpNegotiatingOutboundClient;
use Infocyph\Runwire\Http\Client\HttpPolicyClient;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\Tests\Support\ReferenceUploadSource;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/Support/ReferenceUploadSource.php';

foreach ([
    'strict H2 only' => 'strict-h2',
    'independent padded H2 response and trailers' => 'response-trailers',
    'strict H2 upload with flow-credit replenishment and trailers' => 'upload-strict',
    'independently gzip-coded H1 upload and response' => 'gzip-h1',
    'independently gzip-coded H2 upload and response' => 'gzip-h2',
    'negotiated H2 upload with flow-credit replenishment and trailers' => 'upload-auto',
    'verified H2 with explicit H1 fallback permission' => 'auto-h2',
    'verified H1 fallback when TLS peer cannot negotiate H2' => 'fallback-h1',
    'strict H2 rejects H1-only peer without publishing request' => 'reject-h1',
    'omitted server push setting' => 'omit-push',
    'independent H2 provisional heads before final response' => 'informational-h2',
    'independent H2 redirect to a second verified connection' => 'redirect-h2',
    'independent H2 Retry-After on a second verified connection' => 'retry-h2',
    'independent DNS identity SNI and ALPN negotiation' => 'sni-h2',
    'independent H1 provisional heads before final response' => 'informational-h1',
    'strict H2 rejects nonzero push' => 'push-one-strict',
    'negotiated H2 rejects nonzero push without downgrade' => 'push-one-auto',
    'malformed SETTINGS length' => 'malformed-settings',
    'SETTINGS on a nonzero stream' => 'wrong-stream',
    'ACK as first server frame' => 'first-ack',
] as $scenario => $mode) {
    it('interoperates over real verified TLS h2 with strict and explicitly negotiated client ALPN: ' . $scenario, function () use ($mode): void {
        $auto = !in_array($mode, ['strict-h2', 'push-one-strict', 'upload-strict'], true);
        $gzip = str_starts_with($mode, 'gzip-');
        $upload = $gzip || str_starts_with($mode, 'upload-');
        $expectedError = match ($mode) {
            'push-one-strict', 'push-one-auto', 'wrong-stream', 'first-ack' => ErrorCode::PROTOCOL_ERROR,
            'malformed-settings' => ErrorCode::FRAME_SIZE_ERROR,
            default => null,
        };
        $fallbackH1 = in_array($mode, ['fallback-h1', 'informational-h1', 'gzip-h1'], true);
        $rejectH1 = $mode === 'reject-h1';
        if (!function_exists('proc_open') || !extension_loaded('openssl')) {
            throw new RuntimeException('Independent H2 QA requires process and OpenSSL tooling.');
        }
        $probe = [];
        $status = 0;
        exec('python3 -c ' . escapeshellarg('import h2.connection'), $probe, $status);
        Assert::assertSame(0, $status, 'Independent H2 QA must provide hyper-h2.');

        $dir = sys_get_temp_dir() . '/runwire-hyper-h2-' . bin2hex(random_bytes(6));
        Assert::assertTrue(mkdir($dir, 0700));
        $cfg = $dir . '/openssl.cnf';
        $cert = $dir . '/cert.pem';
        $keyFile = $dir . '/key.pem';
        file_put_contents($cfg, "[req]\ndistinguished_name=req_dn\nreq_extensions=v3_req\n[req_dn]\n[v3_req]\nsubjectAltName=IP:127.0.0.1,DNS:localhost\n");

        $root = dirname(__DIR__, 2);
        $loop = null;
        $executor = null;
        $dialer = null;
        $race = null;
        $watchdog = null;
        $process = null;
        $pipes = [];

        try {
            $key = openssl_pkey_new(['private_key_bits' => 2_048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if (!$key instanceof OpenSSLAsymmetricKey) {
                throw new RuntimeException('Independent H2 TLS fixture private key generation failed.');
            }

            $csrPrivateKey = $key;
            $csr = openssl_csr_new(['commonName' => 'localhost'], $csrPrivateKey, [
                'config' => $cfg, 'req_extensions' => 'v3_req', 'digest_alg' => 'sha256',
            ]);
            if (!$csr instanceof OpenSSLCertificateSigningRequest) {
                throw new RuntimeException('Independent H2 TLS fixture CSR generation failed.');
            }

            $signed = openssl_csr_sign($csr, null, $key, 1, [
                'config' => $cfg, 'x509_extensions' => 'v3_req', 'digest_alg' => 'sha256',
            ]);
            if (!$signed instanceof OpenSSLCertificate) {
                throw new RuntimeException('Independent H2 TLS fixture certificate signing failed.');
            }

            openssl_x509_export($signed, $certificate);

            openssl_pkey_export($key, $private);
            file_put_contents($cert, $certificate);
            file_put_contents($keyFile, $private);

            $script = $root . '/tests/fixtures/h2_reference_peer.py';
            $peerCommand = ['python3', '-u', $script, $cert, $keyFile];
            if ($fallbackH1 || $rejectH1) {
                $peerCommand[] = $rejectH1 ? 'deny' : (in_array($mode, ['informational-h1', 'gzip-h1'], true) ? $mode : 'http1');
            } elseif ($expectedError !== null || in_array($mode, ['omit-push', 'informational-h2', 'redirect-h2', 'retry-h2', 'sni-h2', 'upload-strict', 'upload-auto', 'response-trailers', 'gzip-h2'], true)) {
                $peerCommand[] = $mode;
            }
            $process = proc_open(
                $peerCommand,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            Assert::assertTrue(is_resource($process));
            stream_set_timeout($pipes[1], 5);
            $line = fgets($pipes[1]);
            Assert::assertIsString($line);
            $port = (int) trim($line);
            Assert::assertGreaterThan(0, $port);
            Assert::assertLessThanOrEqual(65_535, $port);

            $loop = new SelectLoop();
            $executor = new ProcessExecutor($loop, 1, 2);
            $dialer = new Dialer($loop);
            $race = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
            $statusCode = null;
            $publishedStatuses = [];
            $type = null;
            $reference = null;
            $body = '';
            $trailers = [];
            $completed = 0;
            $failure = null;
            $watchdog = $loop->delay(5.0, static function () use ($loop): void {
                $loop->stop();
            });

            $client = $auto ? HttpNegotiatingOutboundClient::class : Http2OutboundClient::class;
            $policy = new ClientProtocolPolicy(
                ProtocolVersion::HTTP_2,
                [ProtocolVersion::HTTP_2, ProtocolVersion::HTTP_1_1],
                allowFallback: $auto && !$rejectH1,
            );
            $host = $mode === 'sni-h2' ? 'localhost' : '127.0.0.1';
            $request = new ClientRequest(
                $upload ? 'POST' : 'GET',
                'https://' . $host . ':' . $port . ($mode === 'redirect-h2' ? '/redirect' : '/independent'),
                body: $upload ? new ReferenceUploadSource() : null,
                protocol: $policy,
                deadline: $mode === 'retry-h2' ? \Infocyph\Runwire\RequestDeadline::afterSeconds(4.0, hrtime(true)) : null,
            );
            if ($gzip) {
                $gzipPolicy = new HttpCompressionPolicy(minimumDecodedBytes: 0);
                $request = $request->withCompressedUpload($gzipPolicy, eligible: true)->withAcceptedCompression($gzipPolicy);
            }
            $onHeaders = static function (int $code, Headers $headers) use (&$statusCode, &$type, &$reference, &$publishedStatuses): void {
                $statusCode = $code;
                $publishedStatuses[] = $code;
                $type = $headers->first('content-type');
                $reference = $headers->first('x-reference-server');
            };
            $consume = static function (string $chunk) use (&$body): void {
                $body .= $chunk;
            };
            $observeTrailers = static function (Headers $fields) use (&$trailers): void {
                $trailers[] = $fields->first('x-end');
            };
            if ($gzip) {
                $response = new ClientGzipResponse($request, $onHeaders, $consume, $observeTrailers);
                $onHeaders = $response->headers(...);
                $onBody = $response->observer();
            } else {
                $onBody = new ClientResponseBodyObserver($consume, $observeTrailers);
            }
            $onComplete = static function (?Connection $unused, ?Throwable $error) use (&$completed, &$failure, $loop): void {
                Assert::assertNull($unused);
                $failure = $error;
                ++$completed;
                $loop->stop();
            };
            $options = new DialOptions(tls: new TlsClientOptions(
                $host,
                caFile: $cert,
                alpnProtocols: $auto && !$rejectH1 ? ['h2', 'http/1.1'] : ['h2'],
            ));
            if (in_array($mode, ['redirect-h2', 'retry-h2'], true)) {
                new HttpPolicyClient($loop, $race, $request, new ClientRedirectRetryPolicy(maxRedirects: 1), $onHeaders, $onBody, $onComplete, $options, maxRetryAfterSeconds: 1)->start();
            } else {
                $client::connect($loop, $race, $request, $onHeaders, $onBody, $onComplete, $options);
            }
            $loop->run();
            Assert::assertSame(1, $completed);
            if ($expectedError !== null) {
                Assert::assertInstanceOf(ConnectionError::class, $failure);
                Assert::assertSame($expectedError, $failure->errorCode);
                Assert::assertNull($statusCode);
                Assert::assertSame('', $body);
                stream_set_timeout($pipes[2], 5);
                Assert::assertSame("reference-ok\n", fgets($pipes[2]), 'Peer must observe the exact GOAWAY code and no request.');
            } elseif ($rejectH1) {
                Assert::assertInstanceOf(Throwable::class, $failure);
                Assert::assertNull($statusCode);
                Assert::assertSame('', $body);
            } else {
                Assert::assertNull($failure);
                Assert::assertSame(200, $statusCode);
                Assert::assertSame([200], $publishedStatuses);
                Assert::assertSame('text/plain', $type);
                Assert::assertSame($fallbackH1 ? 'hyper-h2-fallback' : 'hyper-h2', $reference);
                Assert::assertSame($fallbackH1 ? 'hyper-h2-h1-fallback' : 'hyper-h2-reference', $body);
                if (in_array($mode, ['response-trailers', 'gzip-h2'], true)) {
                    Assert::assertSame(['yes'], $trailers);
                }
            }
        } finally {
            if ($loop instanceof SelectLoop && $watchdog !== null) {
                $loop->cancel($watchdog);
            }
            $race?->close();
            $dialer?->close();
            $executor?->close();
            if (is_resource($process)) {
                $state = proc_get_status($process);
                if ($state['running']) {
                    proc_terminate($process);
                }
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if (is_resource($process)) {
                proc_close($process);
            }
            foreach ([$keyFile, $cert, $cfg] as $file) {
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
