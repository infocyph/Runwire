<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Internal\HeaderValidationException;
use Infocyph\Runwire\Http\Internal\RequestHeaderValidator;

it('normalizes authority through the shared HTTP/2 and HTTP/3 request rules', function (): void {
    $fields = [
        [':method', 'GET'],
        [':scheme', 'https'],
        [':authority', 'Example.Test'],
        [':path', '/resource'],
    ];

    $http2 = new RequestHeaderValidator('HTTP/2')->request($fields);
    $http3 = new RequestHeaderValidator('HTTP/3')->request($fields);

    expect($http2->target)->toBe('/resource')
        ->and($http2->headers->first('host'))->toBe('Example.Test')
        ->and($http3->target)->toBe('/resource')
        ->and($http3->headers->first('host'))->toBe('Example.Test');
});

it('requires authority or Host for HTTP schemes in both protocols', function (): void {
    $fields = [
        [':method', 'GET'],
        [':scheme', 'https'],
        [':path', '/resource'],
    ];

    expect(fn () => new RequestHeaderValidator('HTTP/2')->request($fields))
        ->toThrow(HeaderValidationException::class)
        ->and(fn () => new RequestHeaderValidator('HTTP/3')->request($fields))
        ->toThrow(HeaderValidationException::class);
});

it('rejects empty or userinfo authority values', function (): void {
    $validator = new RequestHeaderValidator('HTTP/3');
    $base = [
        [':method', 'GET'],
        [':scheme', 'https'],
        [':path', '/resource'],
    ];

    expect(fn () => $validator->request([...$base, [':authority', '']]))
        ->toThrow(HeaderValidationException::class)
        ->and(fn () => $validator->request([...$base, [':authority', 'user@example.test']]))
        ->toThrow(HeaderValidationException::class)
        ->and(fn () => $validator->request([...$base, ['host', '']]))
        ->toThrow(HeaderValidationException::class);
});

it('rejects malformed HTTP authority syntax in HTTP/2 and HTTP/3', function (string $authority): void {
    $fields = [
        [':method', 'GET'],
        [':scheme', 'https'],
        [':authority', $authority],
        [':path', '/resource'],
    ];

    expect(fn() => new RequestHeaderValidator('HTTP/2')->request($fields))
        ->toThrow(HeaderValidationException::class)
        ->and(fn() => new RequestHeaderValidator('HTTP/3')->request($fields))
        ->toThrow(HeaderValidationException::class);
})->with([
    'whitespace' => 'bad host',
    'non-numeric port' => 'example.test:garbage',
    'unterminated IPv6' => '[::1',
    'unbracketed IPv6' => '::1',
    'out-of-range port' => 'example.test:65536',
]);

it('canonicalizes default ports when comparing authority and Host', function (): void {
    $head = new RequestHeaderValidator('HTTP/3')->request([
        [':method', 'GET'],
        [':scheme', 'https'],
        [':authority', 'Example.Test:443'],
        [':path', '/resource'],
        ['host', 'example.test'],
    ]);

    expect($head->headers->first('host'))->toBe('example.test');
});

it('keeps non-HTTP schemes valid while enforcing HTTP path rules', function (): void {
    $validator = new RequestHeaderValidator('HTTP/3');
    $custom = $validator->request([
        [':method', 'FETCH'],
        [':scheme', 'urn'],
        [':path', ''],
    ]);

    expect($custom->target)->toBe('')
        ->and(fn () => $validator->request([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', 'relative'],
        ]))->toThrow(HeaderValidationException::class)
        ->and(fn () => $validator->request([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '*'],
        ]))->toThrow(HeaderValidationException::class);
});

it('validates method and scheme syntax while allowing OPTIONS asterisk-form', function (): void {
    $validator = new RequestHeaderValidator('HTTP/3');
    $options = $validator->request([
        [':method', 'OPTIONS'],
        [':scheme', 'https'],
        [':authority', 'example.test'],
        [':path', '*'],
    ]);

    expect($options->target)->toBe('*')
        ->and(fn () => $validator->request([
            [':method', "GET\n"],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]))->toThrow(HeaderValidationException::class)
        ->and(fn () => $validator->request([
            [':method', 'GET'],
            [':scheme', '1https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]))->toThrow(HeaderValidationException::class);
});

it('does not advertise or accept HTTP/2 extended CONNECT while retaining ordinary CONNECT validation', function (): void {
    $settings = \Infocyph\Runwire\Http\Http2\PeerSettings::local(new \Infocyph\Runwire\Http\Http2\Http2Limits());
    $validator = new RequestHeaderValidator('HTTP/2');
    $ordinary = $validator->request([[':method', 'CONNECT'], [':authority', 'example.test:443']]);
    expect(array_key_exists(0x8, $settings))->toBeFalse()
        ->and($ordinary->target)->toBe('example.test:443')
        ->and(fn() => $validator->request([
            [':method', 'CONNECT'], [':protocol', 'websocket'], [':scheme', 'https'],
            [':authority', 'example.test'], [':path', '/ws'],
        ]))->toThrow(HeaderValidationException::class, 'Unsupported')
        ->and(fn() => $validator->request([
            [':method', 'CONNECT'], [':authority', 'example.test:443'], [':path', '/ws'],
        ]))->toThrow(HeaderValidationException::class);
});

it('preserves ordered H2 trailer metadata and rejects late routing authentication and content fields', function (): void {
    $validator = new RequestHeaderValidator('HTTP/2');
    $trailers = $validator->trailers([['x-proof', 'first'], ['x-proof', 'second']]);
    expect($trailers->all('x-proof'))->toBe(['first', 'second']);
    foreach (['authorization', 'cookie', 'content-type', 'content-encoding', 'trailer', 'te', 'host', 'content-length', ':path'] as $name) {
        expect(fn() => $validator->trailers([[$name, 'late']]))->toThrow(HeaderValidationException::class);
    }
});

it('rejects HTTP/2 leading or trailing field whitespace before normalization', function (string $value): void {
    $validator = new RequestHeaderValidator('HTTP/2');
    $head = [
        [':method', 'GET'], [':scheme', 'https'], [':authority', 'example.test'], [':path', '/'],
    ];
    expect(fn() => $validator->request([...$head, ['x-test', $value]]))->toThrow(HeaderValidationException::class)
        ->and(fn() => $validator->trailers([['x-test', $value]]))->toThrow(HeaderValidationException::class)
        ->and($validator->request([...$head, ['x-test', 'a b']])->headers->first('x-test'))->toBe('a b')
        ->and($validator->request([...$head, ['x-test', '']])->headers->first('x-test'))->toBe('');
})->with([" leading", "trailing ", "\tleading", "trailing\t"]);

it('retains exact duplicate length agreement and rejects conflicts in H1 and H2', function (): void {
    $h1 = new \Infocyph\Runwire\Http\Http1\Internal\RequestHeadValidator();
    $h2 = new RequestHeaderValidator('HTTP/2');
    $pseudo = [[':method', 'POST'], [':scheme', 'https'], [':authority', 'example.test'], [':path', '/']];
    $headers = \Infocyph\Runwire\Http\Headers::fromArray(['host' => 'example.test', 'content-length' => ['2, 02', '002']]);
    expect($h1->validate($headers, 16)->contentLength)->toBe(2)
        ->and($h2->request([...$pseudo, ['content-length', '2'], ['content-length', '02']])->contentLength)->toBe(2);
    $conflict = \Infocyph\Runwire\Http\Headers::fromArray(['host' => 'example.test', 'content-length' => ['2', '3']]);
    expect(fn() => $h1->validate($conflict, 16))->toThrow(\Infocyph\Runwire\Http\Http1\Internal\ParseFailure::class)
        ->and(fn() => $h2->request([...$pseudo, ['content-length', '2'], ['content-length', '3']]))->toThrow(HeaderValidationException::class);
});

it('does not disclose arbitrary peer pseudo-header names in diagnostics', function (): void {
    $validator = new RequestHeaderValidator('HTTP/2');
    expect(fn() => $validator->request([[':private-token-marker', 'value']]))
        ->toThrow(HeaderValidationException::class, 'Unsupported HTTP/2 pseudo-header.');
});
