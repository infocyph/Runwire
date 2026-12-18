<?php

declare(strict_types=1);

use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\Http\Client\ClientDestinationPolicy;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Enum\OutboundUriSource;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Interop\Psr\PsrMessageBridge;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;

it('adapts bodyless PSR-7 requests to Runwire without blocking the reactor', function (): void {
    $psr = new Request('GET', 'https://example.com/path', ['accept' => ['a', 'b']]);
    $request = PsrMessageBridge::outboundRequest($psr);
    expect($request->uri)->toBe('https://example.com/path')
        ->and($request->uriSource)->toBe(OutboundUriSource::PSR_REQUEST)
        ->and($request->headers->all('accept'))->toBe(['a', 'b']);
    expect($request->uriForSend(...))->toThrow(InvalidArgumentException::class, 'destination policy');
    $restored = PsrMessageBridge::requestMetadata($request, new Psr17Factory());
    expect($restored->getMethod())->toBe('GET')
        ->and($restored->getHeader('accept'))->toBe(['a', 'b']);
});

it('requires explicit plaintext policy and rejects blocking PSR bodies', function (): void {
    $request = new Request('POST', 'https://example.com/path', [], 'nonempty');
    expect(fn() => PsrMessageBridge::outboundRequest($request))->toThrow(RuntimeUnavailableException::class);
    expect(fn() => PsrMessageBridge::outboundRequest(new Request('GET', 'http://example.com/'), approvedUri: 'http://example.com/'))
        ->toThrow(InvalidArgumentException::class);

    $policy = new ClientProtocolPolicy(
        ProtocolVersion::HTTP_1_1,
        [ProtocolVersion::HTTP_1_1],
        allowPlaintext: true,
    );
    expect(PsrMessageBridge::outboundRequest(new Request('GET', 'http://example.com/'), $policy, approvedUri: 'http://example.com/')->uri)
        ->toBe('http://example.com/');
});

it('requires supplied approval to match the complete PSR URI', function (): void {
    $source = new Request('GET', 'https://example.com/path?token=a');

    foreach ([
        '',
        'https://attacker.example/path?token=a',
        'https://example.com:8443/path?token=a',
        'http://example.com/path?token=a',
        'https://example.com/other?token=a',
        'https://example.com/path?token=b',
        'https://example.com/path?token=a#fragment',
        'https://example.com@127.0.0.1/path?token=a',
    ] as $approved) {
        expect(fn() => PsrMessageBridge::outboundRequest($source, approvedUri: $approved))
            ->toThrow(InvalidArgumentException::class);
    }

    $authorized = PsrMessageBridge::outboundRequest(
        $source,
        approvedUri: 'https://example.com/path?token=a',
    );
    expect($authorized->uri)->toBe('https://example.com/path?token=a')
        ->and($authorized->uriSource)->toBe(OutboundUriSource::PSR_APPROVAL_MATCH)
        ->and($authorized->uriForSend())->toBe('https://example.com/path?token=a');
});

it('authorizes a PSR URI against the complete configured destination', function (): void {
    $uri = 'https://example.com/path?filter=active';
    $policy = new ClientProtocolPolicy(destinationPolicy: new ClientDestinationPolicy([$uri]));
    $approved = PsrMessageBridge::outboundRequest(new Request('GET', $uri), $policy);
    $differentQuery = PsrMessageBridge::outboundRequest(new Request('GET', 'https://example.com/path?filter=all'), $policy);

    expect($approved->uriForSend())->toBe($uri)
        ->and($approved->uriSource)->toBe(OutboundUriSource::PSR_REQUEST);
    expect($differentQuery->uriForSend(...))->toThrow(InvalidArgumentException::class, 'not approved');
});

it('rejects private-network target substitution when caller approved a public URI', function (): void {
    $private = new Request('GET', 'https://127.0.0.1/admin');
    expect(fn() => PsrMessageBridge::outboundRequest(
        $private,
        approvedUri: 'https://api.example.com/admin',
    ))->toThrow(InvalidArgumentException::class);

    expect(fn() => PsrMessageBridge::outboundRequest(
        new Request('GET', 'https://api.example.com@127.0.0.1/admin'),
        approvedUri: 'https://api.example.com/admin',
    ))->toThrow(InvalidArgumentException::class);
});

it('produces PSR-17 response metadata without consuming or altering message bodies', function (): void {
    $response = PsrMessageBridge::responseMetadata(202, Headers::fromArray([
        'x-test' => ['one', 'two'],
    ]), new Psr17Factory());
    expect($response->getStatusCode())->toBe(202)
        ->and($response->getHeader('x-test'))->toBe(['one', 'two'])
        ->and(PsrMessageBridge::headers($response)->all('x-test'))->toBe(['one', 'two']);
});

it('rejects oversized header collections before creating Runwire headers', function (): void {
    $header = new Request('GET', 'https://example.com/', ['x-large' => str_repeat('a', 65536)]);
    expect(fn() => PsrMessageBridge::headers($header))->toThrow(InvalidArgumentException::class);
});

it('rejects overridden targets instead of silently rewriting outbound requests', function (): void {
    $uri = 'https://example.com/path?x=1';
    $request = new Request('GET', $uri);
    expect(PsrMessageBridge::outboundRequest($request, approvedUri: $uri)->uri)->toBe($uri);
    foreach (['/other', '*', 'https://example.com/path?x=1'] as $target) {
        expect(fn() => PsrMessageBridge::outboundRequest($request->withRequestTarget($target), approvedUri: $uri))
            ->toThrow(InvalidArgumentException::class, 'origin-form target');
    }
});

it('rejects nonseekable PSR bodies without reading them', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$reader, $writer] = $pair;
    $body = Stream::create($reader);
    try {
        expect($body->isSeekable())->toBeFalse();
        expect(fwrite($writer, 'data'))->toBe(4);
        $request = new Request('GET', 'https://example.com/', [], $body);
        expect(fn() => PsrMessageBridge::outboundRequest($request))->toThrow(RuntimeUnavailableException::class);
        expect(fread($reader, 4))->toBe('data');
    } finally {
        $body->close();
        fclose($writer);
    }
});

it('preserves repeated metadata without duplicating factory generated host fields', function (): void {
    $request = PsrMessageBridge::outboundRequest(new Request('GET', 'https://example.com/', [
        'host' => 'example.com',
        'accept' => ['a', 'b'],
    ]));
    $restored = PsrMessageBridge::requestMetadata($request, new Psr17Factory());
    expect($restored->getHeader('host'))->toBe(['example.com'])
        ->and($restored->getHeader('accept'))->toBe(['a', 'b']);
    $response = PsrMessageBridge::responseMetadata(200, Headers::fromArray([
        'set-cookie' => ['a=1', 'b=2'],
    ]), new Psr17Factory());
    expect(PsrMessageBridge::headers($response)->all('set-cookie'))->toBe(['a=1', 'b=2']);
});

it('enforces exact field-count and byte boundaries', function (): void {
    expect(PsrMessageBridge::headers(new Response(200, ['x' => array_fill(0, 100, 'a')]))->all('x'))->toHaveCount(100);
    expect(fn() => PsrMessageBridge::headers(new Response(200, ['x' => array_fill(0, 101, 'a')])))
        ->toThrow(InvalidArgumentException::class);
    expect(PsrMessageBridge::headers(new Response(200, ['x' => str_repeat('a', 65_531)]))->all('x'))
        ->toBe([str_repeat('a', 65_531)]);
    expect(fn() => PsrMessageBridge::headers(new Response(200, ['x' => str_repeat('a', 65_532)])))
        ->toThrow(InvalidArgumentException::class);
});
