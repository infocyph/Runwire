<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Client\Http1ClientResponseParser;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\Http1\Http1ResponseWriter;
use Infocyph\Runwire\Http\Http2\Http2ResponseWriter;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Http\HttpCompressedResponse;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;

it('streams a negotiated gzip representation into the native H1 writer', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $connection = new Connection($loop, $socket);
    $connection->onClose($loop->stop(...));
    $writer = new Http1ResponseWriter($connection, new Http1Limits(), 'GET', false, $connection->closeGracefully(...));
    $request = new HttpRequest('GET', '/asset', ProtocolVersion::HTTP_1_1, Headers::fromArray(['accept-encoding' => 'gzip']), new BufferedRequestBody(''));
    $payload = str_repeat('compressible public bytes ', 240);
    $headers = Headers::fromArray(['content-type' => 'text/plain', 'content-length' => (string) strlen($payload), 'vary' => 'Accept-Language']);

    $watchdog = $loop->delay(1.0, $loop->stop(...));
    try {
        $runtime->runRequest($request->context, static function (CoroutineScope $scope) use ($request, $writer, $payload, $headers): void {
            HttpCompressedResponse::send($scope, $request, $writer, new BufferedRequestBody($payload), new HttpCompressionPolicy(codings: [ContentCoding::GZIP]), true, headers: $headers);
        });
        $wire = stream_get_contents($peer);
        \PHPUnit\Framework\Assert::assertIsString($wire);
        $body = '';
        $seen = null;
        (new Http1ClientResponseParser())->push(
            $wire,
            static function (int $status, Headers $headers) use (&$seen): void {
                expect($status)->toBe(200);
                $seen = $headers;
            },
            static function (string $bytes) use (&$body): void { $body .= $bytes; },
            static function (): void {},
        );
        \PHPUnit\Framework\Assert::assertInstanceOf(Headers::class, $seen);
        expect($seen->first('content-encoding'))->toBe('gzip')
            ->and($seen->first('content-length'))->toBeNull()
            ->and($seen->all('vary'))->toBe(['Accept-Language', 'Accept-Encoding'])
            ->and(gzdecode($body))->toBe($payload);
    } finally {
        $loop->cancel($watchdog);
        $connection->abort();
        fclose($peer);
    }
});

it('streams bounded gzip bytes and ends one native H2 response', function (): void {
    $runtime = new CoroutineRuntime(new SelectLoop());
    $data = '';
    $fields = [];
    $ends = 0;
    $writer = new Http2ResponseWriter(
        'GET',
        static function (int $status, array $head) use (&$fields): WriteResult {
            \PHPUnit\Framework\Assert::assertSame(200, $status);
            $fields = $head;

            return new WriteResult(WriteState::ACCEPTED, 0);
        },
        static function (string $bytes, bool $final) use (&$data, &$ends): WriteResult {
            $data .= $bytes;
            $ends += $final ? 1 : 0;

            return new WriteResult(WriteState::ACCEPTED, 0);
        },
        static function (): void {},
        static function (): void {},
    );
    $request = new HttpRequest('GET', '/asset', ProtocolVersion::HTTP_2, Headers::fromArray(['accept-encoding' => 'gzip']), new BufferedRequestBody(''));
    $headers = Headers::fromArray(['content-type' => 'application/json']);
    $payload = str_repeat('public', 1300);
    $runtime->runRequest($request->context, static function (CoroutineScope $scope) use ($request, $writer, $headers, $payload): void {
        HttpCompressedResponse::send($scope, $request, $writer, new BufferedRequestBody($payload), new HttpCompressionPolicy(minimumDecodedBytes: 0), true, headers: $headers);
    });

    expect($fields)->toContain(['content-encoding', 'gzip'])
        ->and($ends)->toBe(1)
        ->and(gzdecode($data))->toBe($payload);
});

it('keeps ineligible HTTP responses uncoded and preserves their framing', function (Headers $requestHeaders, Headers $responseHeaders, bool $eligible = true): void {
    $runtime = new CoroutineRuntime(new SelectLoop());
    $captured = null;
    $output = '';
    $writer = new CallbackResponseWriter(
        static function (int $status, Headers $headers) use (&$captured): void {
            \PHPUnit\Framework\Assert::assertSame(200, $status);
            $captured = $headers;
        },
        static function (string $bytes) use (&$output): void { $output .= $bytes; },
        static function (): void {},
        4096,
    );
    $payload = str_repeat('bytes', 300);
    $request = new HttpRequest(
        'GET', '/page', ProtocolVersion::HTTP_1_1,
        new Headers([new HeaderField('accept-encoding', 'gzip'), ...$requestHeaders->fields()]),
        new BufferedRequestBody(''),
    );
    $fields = [...$responseHeaders->fields(), new HeaderField('content-length', (string) strlen($payload))];
    if (!$responseHeaders->has('content-type')) {
        $fields[] = new HeaderField('content-type', 'text/plain');
    }
    $headers = new Headers($fields);
    $runtime->runRequest($request->context, static function (CoroutineScope $scope) use ($request, $writer, $payload, $headers, $eligible): void {
        if ($eligible) {
            HttpCompressedResponse::send($scope, $request, $writer, new BufferedRequestBody($payload), new HttpCompressionPolicy(codings: [ContentCoding::GZIP]), true, headers: $headers);
        } else {
            HttpCompressedResponse::send($scope, $request, $writer, new BufferedRequestBody($payload), new HttpCompressionPolicy(codings: [ContentCoding::GZIP]), headers: $headers);
        }
    });

    \PHPUnit\Framework\Assert::assertInstanceOf(Headers::class, $captured);
    expect($captured->first('content-encoding'))->toBeNull()
        ->and($captured->first('content-length'))->toBe((string) strlen($payload))
        ->and($output)->toBe($payload);
})->with([
    [new Headers(), new Headers(), false],
    [Headers::fromArray(['authorization' => 'example']), new Headers()],
    [Headers::fromArray(['cookie' => 'example=1']), new Headers()],
    [Headers::fromArray(['range' => 'bytes=0-49']), new Headers()],
    [new Headers(), Headers::fromArray(['set-cookie' => 'example=1'])],
    [new Headers(), Headers::fromArray(['etag' => '"example"'])],
    [new Headers(), Headers::fromArray(['cache-control' => 'no-transform'])],
    [new Headers(), Headers::fromArray(['content-type' => 'application/octet-stream'])],
]);
