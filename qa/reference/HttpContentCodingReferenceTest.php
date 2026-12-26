<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Client\ClientCompressedUpload;
use Infocyph\Runwire\Http\Client\ClientDecodedResponse;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientStreamingBody;
use Infocyph\Runwire\Http\Client\Internal\ClientPullResponse;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpCompressedRequest;
use Infocyph\Runwire\Http\HttpCompressedResponse;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Http\Internal\ContentEncoderFactory;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Loop\SelectLoop;
use PHPUnit\Framework\Assert;
use RuntimeException;

/** Invoke the pinned independent codec with deterministic bounded test data. */
function referenceHttpCoding(ContentCoding $coding, string $operation, string $payload): string
{
    $process = proc_open(
        ['python3', __DIR__ . '/http_content_coding.py', $coding->value, $operation],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    Assert::assertIsResource($process);

    try {
        Assert::assertSame(strlen($payload), fwrite($pipes[0], $payload));
        fclose($pipes[0]);
        $result = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
    } finally {
        if (is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        if (is_resource($pipes[1])) {
            fclose($pipes[1]);
        }
        if (is_resource($pipes[2])) {
            fclose($pipes[2]);
        }
        $status = proc_close($process);
    }
    Assert::assertSame('', $errors);
    Assert::assertSame(0, $status);
    Assert::assertIsString($result);

    return $result;
}

it('negotiates the best installed HTTP encoding and emits independent stream bytes', function (ContentCoding $coding): void {
    $policy = new HttpCompressionPolicy(codings: [$coding]);
    $runtime = new CoroutineRuntime(new SelectLoop());
    $payload = str_repeat('public compression reference 0123456789 ', 512);
    $wire = '';
    $headers = null;
    $writer = new CallbackResponseWriter(
        static function (int $status, Headers $sent) use (&$headers): void {
            Assert::assertSame(200, $status);
            $headers = $sent;
        },
        static function (string $bytes) use (&$wire): void {
            $wire .= $bytes;
        },
        static function (): void {},
        32_768,
    );
    $request = new HttpRequest(
        'GET',
        '/public',
        ProtocolVersion::HTTP_1_1,
        Headers::fromArray(['accept-encoding' => 'gzip, br, zstd']),
        new BufferedRequestBody(''),
    );
    $runtime->runRequest($request->context, static function (CoroutineScope $scope) use ($policy, $payload, $request, $writer): void {
        HttpCompressedResponse::send(
            $scope,
            $request,
            $writer,
            new BufferedRequestBody($payload),
            $policy,
            true,
            headers: Headers::fromArray(['content-type' => 'text/plain', 'content-length' => (string) strlen($payload)]),
        );
    });

    Assert::assertInstanceOf(Headers::class, $headers);
    expect($headers->first('content-encoding'))->toBe($coding->value)
        ->and($headers->first('content-length'))->toBeNull()
        ->and($headers->first('vary'))->toBe('Accept-Encoding')
        ->and(referenceHttpCoding($coding, 'decode', $wire))->toBe($payload);
})->with([ContentCoding::ZSTD, ContentCoding::BROTLI]);

it('keeps policy-selected compressed uploads single-use and publishes trailers after the final bytes', function (ContentCoding $coding): void {
    $body = new StreamingRequestBody(4, 8192, 32_768, static function (): void {});
    $payload = str_repeat('public payload ', 512);
    $request = new ClientRequest('POST', 'https://example.test/', body: new ClientStreamingBody($body));
    $policy = new HttpCompressionPolicy(codings: [$coding]);
    $encoded = $request->withCompressedUpload($policy, true, strlen($payload), $coding);
    Assert::assertInstanceOf(ClientCompressedUpload::class, $encoded->body);
    $upload = $encoded->body;
    expect($encoded->headers->first('content-encoding'))->toBe($coding->value)
        ->and($upload->read(1024))->toBe('');
    $body->push($payload);
    $body->finish(Headers::fromArray(['x-end' => 'yes']));
    $wire = '';
    for ($turn = 0; $turn < 32 && !$upload->eof(); ++$turn) {
        $wire .= $upload->read(1024);
    }

    expect($upload->eof())->toBeTrue()
        ->and($upload->trailers()?->first('x-end'))->toBe('yes')
        ->and(referenceHttpCoding($coding, 'decode', $wire))->toBe($payload);
})->with([ContentCoding::ZSTD, ContentCoding::BROTLI]);

it('returns the sole native codec reservation on byte-limit failure and final output', function (ContentCoding $coding): void {
    $policy = new HttpCompressionPolicy(
        maxDecodedBytes: 1_024,
        maxDecodedTurnBytes: 1_024,
        maxConcurrentContexts: 1,
        codings: [$coding],
    );
    $encoder = ContentEncoderFactory::open($coding, $policy);
    expect(static fn() => $encoder->push(str_repeat('x', 1_025)))
        ->toThrow(RuntimeException::class, 'HTTP encoder input exceeds its budget or has already ended.');

    $next = ContentEncoderFactory::open($coding, $policy);
    expect(referenceHttpCoding($coding, 'decode', $next->push('ok', final: true)))->toBe('ok');
    ContentEncoderFactory::open($coding, $policy)->close();
})->with([ContentCoding::ZSTD, ContentCoding::BROTLI]);

it('keeps encoding available without advertising or decoding an unbounded representation', function (ContentCoding $coding): void {
    $runtime = new CoroutineRuntime(new SelectLoop());
    $policy = new HttpCompressionPolicy(codings: [$coding]);
    $payload = str_repeat('public reference payload ', 256);
    $wire = referenceHttpCoding($coding, 'encode', $payload);
    $metadata = Headers::fromArray(['content-encoding' => $coding->value]);
    $request = new HttpRequest('POST', '/ingress', ProtocolVersion::HTTP_2, $metadata, new BufferedRequestBody($wire));
    $consumerCalls = 0;
    $consume = static function () use ($runtime, $request, $policy, &$consumerCalls): void {
        $runtime->runRequest($request->context, static function (CoroutineScope $scope) use ($request, $policy, &$consumerCalls): void {
            HttpCompressedRequest::consume($scope, $request, $policy, static function () use (&$consumerCalls): void {
                ++$consumerCalls;
            });
        });
    };
    $outbound = new ClientRequest('GET', 'https://example.test/')->withAcceptedCompression($policy);
    expect($policy->canEncode($coding))->toBeTrue()
        ->and($policy->canDecode($coding))->toBeFalse()
        ->and($outbound->headers->first('accept-encoding'))->toBeNull()
        ->and($consume)->toThrow(RuntimeException::class)
        ->and($consumerCalls)->toBe(0);

    $runtime->run(static function (CoroutineScope $scope) use ($metadata, $policy, $coding): void {
        $response = new ClientPullResponse($scope);
        $response->publishHeaders(200, $metadata);
        $request = new ClientRequest('GET', 'https://example.test/', Headers::fromArray(['accept-encoding' => $coding->value]));
        expect(fn() => new ClientDecodedResponse($request, $response, $policy))->toThrow(RuntimeException::class);
    });
})->with([ContentCoding::ZSTD, ContentCoding::BROTLI]);

it('prefers Zstandard over Brotli and gzip only at equal client weights', function (): void {
    $policy = new HttpCompressionPolicy();
    $headers = static fn(string $value): Headers => Headers::fromArray(['accept-encoding' => $value]);

    expect($policy->canEncode(ContentCoding::ZSTD))->toBeTrue()
        ->and($policy->canEncode(ContentCoding::BROTLI))->toBeTrue()
        ->and($policy->selectResponse($headers('gzip, br, zstd'), true, 4096))->toBe(ContentCoding::ZSTD)
        ->and($policy->selectResponse($headers('zstd;q=0.4, br, gzip;q=0.5'), true, 4096))->toBe(ContentCoding::BROTLI)
        ->and($policy->selectResponse($headers('zstd;q=0, br;q=0, gzip'), true, 4096))->toBe(ContentCoding::GZIP)
        ->and($policy->selectResponse($headers('zstd, br, gzip'), false, 4096))->toBe(ContentCoding::IDENTITY);
});
