<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Client\ClientDecodedResponse;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Internal\ClientPullResponse;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Loop\SelectLoop;
use LogicException;
use PHPUnit\Framework\Assert;
use RuntimeException;

it('decodes the scoped pull body without publishing wire length or digests as decoded metadata', function (bool $truncated): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $policy = new HttpCompressionPolicy(maxConcurrentContexts: 1);
    $request = new ClientRequest('GET', 'https://example.test/')->withAcceptedCompression($policy);
    $wire = gzencode('decoded response');
    Assert::assertIsString($wire);
    if ($truncated) {
        $wire = substr($wire, 0, -3);
    }
    $headers = Headers::fromArray([
        'content-encoding' => 'gzip',
        'content-length' => (string) strlen($wire),
        'etag' => '"wire"',
        'content-type' => 'text/plain',
    ]);
    $trailers = Headers::fromArray(['content-digest' => 'wire-digest', 'x-complete' => 'yes']);

    $runtime->run(static function (CoroutineScope $scope) use ($loop, $request, $policy, $headers, $trailers, $wire, $truncated): void {
        $response = new ClientPullResponse($scope);
        $response->publishHeaders(200, $headers);
        $download = new ClientDecodedResponse($request, $response, $policy);
        expect($download->wireHeaders())->toBe($headers)
            ->and($download->headers()->first('content-type'))->toBe('text/plain')
            ->and($download->headers()->first('content-encoding'))->toBeNull()
            ->and($download->headers()->first('content-length'))->toBeNull()
            ->and($download->headers()->first('etag'))->toBeNull();

        $observer = $response->responseObserver();
        $loop->defer(static function () use ($response, $observer, $wire, $trailers): void {
            $observer($wire);
            $observer->trailers($trailers);
            $response->complete(null);
        });
        $text = '';
        $consume = static function () use ($scope, $download, &$text): ?Headers {
            return $download->consume($scope, static function (string $bytes) use (&$text): void {
                $text .= $bytes;
            });
        };

        if ($truncated) {
            expect($consume)->toThrow(RuntimeException::class, 'Truncated gzip');
        } else {
            $decodedTrailers = $consume();
            expect($decodedTrailers?->first('content-digest'))->toBeNull()
                ->and($decodedTrailers?->first('x-complete'))->toBe('yes');
        }
        expect($text)->toBe('decoded response')
            ->and($consume)->toThrow(LogicException::class)
            ->and($response->bufferedBytes())->toBe(0);
    });
    $release = $policy->reserveContext(ContentCoding::GZIP, false);
    $release();
})->with([false, true]);

it('preserves identity preference and metadata-only responses and rejects partial or unrequested gzip', function (): void {
    $runtime = new CoroutineRuntime(new SelectLoop());
    $policy = new HttpCompressionPolicy();
    $header = Headers::fromArray(['content-encoding' => 'gzip', 'content-length' => '23']);
    $identity = new ClientRequest('GET', 'https://example.test/', Headers::fromArray(['accept-encoding' => 'identity']));
    expect($identity->withAcceptedCompression($policy))->toBe($identity);

    $runtime->run(static function (CoroutineScope $scope) use ($header, $policy, $identity): void {
        $response = new ClientPullResponse($scope);
        $response->publishHeaders(200, $header);
        expect(fn() => new ClientDecodedResponse($identity, $response, $policy))->toThrow(RuntimeException::class);
        $response->complete(null);

        $head = new ClientRequest('HEAD', 'https://example.test/');
        expect(new ClientDecodedResponse($head, $response, $policy)->headers())->toBe($header);

        $partial = new ClientPullResponse($scope);
        $partial->publishHeaders(206, $header);
        expect(fn() => new ClientDecodedResponse($identity->withAcceptedCompression($policy), $partial, $policy))->toThrow(RuntimeException::class);
        $partial->complete(null);
    });
});
