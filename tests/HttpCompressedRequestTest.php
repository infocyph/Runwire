<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Http\HttpCompressedRequest;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Loop\SelectLoop;
use RuntimeException;

it('consumes split gzip ingress under a request scope and returns validated trailers', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $body = new StreamingRequestBody(16, 32, 256, static function (): void {});
    $request = new HttpRequest('POST', '/upload', ProtocolVersion::HTTP_2, Headers::fromArray(['Content-Encoding' => 'gzip']), $body);
    $first = gzencode('first member');
    $second = gzencode(' second member');
    \PHPUnit\Framework\Assert::assertIsString($first);
    \PHPUnit\Framework\Assert::assertIsString($second);
    $wire = $first . $second;
    $trailers = Headers::fromArray(['x-complete' => 'yes']);
    $value = '';

    $receivedTrailers = $runtime->runRequest($request->context, static function (CoroutineScope $scope) use ($loop, $request, $body, $wire, $trailers, &$value): ?Headers {
        $loop->defer(static function () use ($loop, $body, $wire, $trailers): void {
            $body->push(substr($wire, 0, 15));
            $loop->defer(static function () use ($body, $wire, $trailers): void {
                $body->push(substr($wire, 15));
                $body->finish($trailers);
            });
        });

        return HttpCompressedRequest::consume($scope, $request, new HttpCompressionPolicy(), static function (string $part) use (&$value): void {
            $value .= $part;
        });
    });

    expect($value)->toBe('first member second member')
        ->and($receivedTrailers)->toBe($trailers)
        ->and($request->headers->first('content-encoding'))->toBe('gzip')
        ->and($body->bufferedBytes())->toBe(0);
});

it('rejects incomplete gzip and over-limit decoded input before successful request settlement', function (bool $incomplete): void {
    $runtime = new CoroutineRuntime(new SelectLoop());
    $data = gzencode($incomplete ? 'sample' : str_repeat('sample', 1024));
    \PHPUnit\Framework\Assert::assertIsString($data);
    $body = new BufferedRequestBody($incomplete ? substr($data, 0, -2) : $data);
    $request = new HttpRequest('POST', '/upload', ProtocolVersion::HTTP_1_1, Headers::fromArray(['content-encoding' => 'gzip']), $body);
    $policy = new HttpCompressionPolicy(minimumDecodedBytes: 0, maxDecodedBytes: 4096, maxDecodedTurnBytes: 4096, maxExpansionRatio: 2);
    $seen = 0;

    expect(static function () use ($runtime, $request, $policy, &$seen): void {
        $runtime->runRequest($request->context, static function (CoroutineScope $scope) use ($request, $policy, &$seen): ?Headers {
            return HttpCompressedRequest::consume($scope, $request, $policy, static function (string $bytes) use (&$seen): void {
                $seen += strlen($bytes);
            });
        });
    })->toThrow(RuntimeException::class);
    expect($seen)->toBeLessThanOrEqual(1024);
})->with([true, false]);
