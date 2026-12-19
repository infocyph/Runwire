<?php

declare(strict_types=1);
namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Http\Internal\AcceptEncoding;
use InvalidArgumentException;
use RuntimeException;

it('requires an eligible HTTP payload and enforces independently configured codec bounds', function (): void {
    $policy = new HttpCompressionPolicy(minimumDecodedBytes: 1200, codings: [ContentCoding::GZIP]);
    $headers = Headers::fromArray(['Accept-Encoding' => 'gzip']);

    expect($policy->selectResponse($headers, true, 1200))->toBe(ContentCoding::GZIP)
        ->and($policy->selectResponse($headers, true, 1199))->toBe(ContentCoding::IDENTITY)
        ->and($policy->selectResponse($headers, false, 4096))->toBe(ContentCoding::IDENTITY)
        ->and(fn() => $policy->selectResponse($headers, true, -1))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new HttpCompressionPolicy(maxExpansionRatio: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new HttpCompressionPolicy(maxWireBytes: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new HttpCompressionPolicy(maxDecodedBytes: 4096, maxDecodedTurnBytes: 4097))->toThrow(InvalidArgumentException::class);
});

it('selects a safe response coding from bounded and weighted peer preferences', function (?string $accept, ?ContentCoding $coding): void {
    $policy = new HttpCompressionPolicy(minimumDecodedBytes: 0, codings: [ContentCoding::GZIP]);
    $headers = $accept === null ? new Headers() : Headers::fromArray(['Accept-Encoding' => $accept]);

    expect($policy->selectResponse($headers, true))->toBe($coding);
})->with([
    [null, ContentCoding::IDENTITY],
    ['', ContentCoding::IDENTITY],
    ['gzip', ContentCoding::GZIP],
    ['GZIP; Q=0.5, identity;q=0.4', ContentCoding::GZIP],
    ['gzip;q=0.5, identity;q=0.9', ContentCoding::IDENTITY],
    ['gzip;q=0, *', ContentCoding::IDENTITY],
    ['*;q=0, gzip', ContentCoding::GZIP],
    ['*;q=0, identity', ContentCoding::IDENTITY],
    ['gzip;q=0, identity;q=0', null],
    ['br;q=1, identity;q=0', null],
    [' ,gzip;q=1.,gzip,', ContentCoding::GZIP],
]);

it('rejects malformed or conflicting coding weights and excessive lists', function (string $accept): void {
    $policy = new HttpCompressionPolicy(minimumDecodedBytes: 0, codings: [ContentCoding::GZIP]);

    expect(fn() => $policy->selectResponse(Headers::fromArray(['accept-encoding' => $accept]), true))
        ->toThrow(InvalidArgumentException::class);
})->with(['gzip;q=0.1234', 'gzip;q=1.001', 'gzip;q=0,gzip;q=1', 'gzip;q=-1', str_repeat('x,', 65), str_repeat('x', 4096)]);

it('rejects stacked and unsupported content codings at a single-coding boundary', function (): void {
    expect(ContentCoding::fromHeaders(new Headers()))->toBe(ContentCoding::IDENTITY)
        ->and(ContentCoding::fromHeaders(Headers::fromArray(['content-encoding' => 'GZIP'])))->toBe(ContentCoding::GZIP)
        ->and(fn() => ContentCoding::fromHeaders(Headers::fromArray(['content-encoding' => ['gzip', 'gzip']])))->toThrow(RuntimeException::class)
        ->and(fn() => ContentCoding::fromHeaders(Headers::fromArray(['content-encoding' => 'gzip, br'])))->toThrow(RuntimeException::class);
});

it('uses client weights and breaks equal weights by available server preference', function (): void {
    $server = [ContentCoding::ZSTD, ContentCoding::BROTLI, ContentCoding::GZIP];
    $all = Headers::fromArray(['accept-encoding' => 'gzip, br, zstd']);
    $weighted = Headers::fromArray(['accept-encoding' => 'zstd;q=0.4, br;q=0.8, gzip;q=0.6, identity;q=0']);
    $refused = Headers::fromArray(['accept-encoding' => 'br;q=0, zstd, identity;q=0']);

    expect(AcceptEncoding::select($all, $server))->toBe(ContentCoding::ZSTD)
        ->and(AcceptEncoding::select($all, array_slice($server, 1)))->toBe(ContentCoding::BROTLI)
        ->and(AcceptEncoding::select($all, [ContentCoding::GZIP]))->toBe(ContentCoding::GZIP)
        ->and(AcceptEncoding::select($weighted, $server))->toBe(ContentCoding::BROTLI)
        ->and(AcceptEncoding::select($refused, [ContentCoding::BROTLI]))->toBeNull()
        ->and(AcceptEncoding::select($all, []))->toBe(ContentCoding::IDENTITY);
});
