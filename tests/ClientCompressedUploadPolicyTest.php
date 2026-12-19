<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Client\ClientCompressedUpload;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientStreamingBody;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use PHPUnit\Framework\Assert;
use RuntimeException;

it('keeps raw upload requests intact unless they qualify for the explicit gzip policy', function (): void {
    $body = new StreamingRequestBody(2, 4, 64, static function (): void {});
    $source = new ClientStreamingBody($body);
    $request = new ClientRequest('POST', 'https://example.test/', body: $source);
    $policy = new HttpCompressionPolicy(minimumDecodedBytes: 4, maxDecodedBytes: 64, maxDecodedTurnBytes: 64);
    expect($request->withCompressedUpload($policy, false, 6))->toBe($request)
        ->and($request->withCompressedUpload($policy, true, 3))->toBe($request)
        ->and($request->withCompressedUpload($policy, true, 65))->toBe($request);
    foreach (['content-encoding', 'content-length', 'content-digest', 'content-range'] as $field) {
        $raw = new ClientRequest('POST', 'https://example.test/', Headers::fromArray([$field => 'preserve']), $source);
        expect($raw->withCompressedUpload($policy, true, 6))->toBe($raw);
    }

    $coded = $request->withCompressedUpload($policy, true, 6);
    Assert::assertInstanceOf(ClientCompressedUpload::class, $coded->body);
    $upload = $coded->body;
    expect($coded->headers->first('content-encoding'))->toBe('gzip')
        ->and($request->headers->has('content-encoding'))->toBeFalse()
        ->and($upload->read())->toBe('');
    $body->push('public');
    $body->finish(Headers::fromArray(['x-complete' => 'yes']));
    $wire = $upload->read(5);
    expect($upload->trailers())->toBeNull();
    $wire .= $upload->read();
    expect($upload->eof())->toBeTrue()
        ->and(gzdecode($wire))->toBe('public')
        ->and($upload->trailers()?->first('x-complete'))->toBe('yes');
});

it('releases native capacity after a gzip upload rejects its wire budget', function (): void {
    $body = new StreamingRequestBody(2, 4, 64, static function (): void {});
    $request = new ClientRequest('POST', 'https://example.test/', body: new ClientStreamingBody($body));
    $policy = new HttpCompressionPolicy(minimumDecodedBytes: 0, maxWireBytes: 1, maxConcurrentContexts: 1);
    $coded = $request->withCompressedUpload($policy, true);
    Assert::assertInstanceOf(ClientCompressedUpload::class, $coded->body);
    $upload = $coded->body;
    expect(fn() => $policy->reserveContext(ContentCoding::GZIP, true))->toThrow(RuntimeException::class, 'no free codec capacity');

    $body->push('public');
    $body->finish();
    expect(fn() => $upload->read())->toThrow(RuntimeException::class, 'byte budget');
    $upload->close();

    $release = $policy->reserveContext(ContentCoding::GZIP, true);
    $release();
});
