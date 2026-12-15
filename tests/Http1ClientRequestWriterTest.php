<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Client\ClientBodySourceInterface;
use Infocyph\Runwire\Http\Client\ClientDestinationPolicy;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http1ClientRequestWriter;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Interop\Psr\PsrMessageBridge;
use Nyholm\Psr7\Request;

/**
 * @throws \InvalidArgumentException
 */
function runwireHttp1ClientPolicy(): ClientProtocolPolicy
{
    return new ClientProtocolPolicy(
        preferred: ProtocolVersion::HTTP_1_1,
        allowedVersions: [ProtocolVersion::HTTP_1_1],
        allowPlaintext: true,
    );
}

it('emits a bounded HTTP/1.1 request line and canonical authority without a body', function (): void {
    $request = new ClientRequest('GET', 'http://example.test:8080/path?a=1', protocol: runwireHttp1ClientPolicy());
    $writer = new Http1ClientRequestWriter($request);
    expect($writer->next())->toBe("GET /path?a=1 HTTP/1.1\r\nHost: example.test:8080\r\n\r\n")
        ->and($writer->done())->toBeTrue()
        ->and($writer->next())->toBe('');
});

it('streams chunked binary uploads and validates final trailers', function (int $bodyLimit): void {
    $source = new class implements ClientBodySourceInterface {
        private string $remaining = "ab\0cd";

        #[\Override]
        public function eof(): bool
        {
            return $this->remaining === '';
        }

        #[\Override]
        public function read(int $maxBytes = PHP_INT_MAX): string
        {
            $result = substr($this->remaining, 0, $maxBytes);
            $this->remaining = substr($this->remaining, strlen($result));

            return $result;
        }

        /**
         * @throws \InvalidArgumentException
         */
        #[\Override]
        public function trailers(): Headers
        {
            return Headers::fromArray(['x-end' => 'yes']);
        }
    };
    $request = new ClientRequest('POST', 'http://example.test/upload', body: $source, protocol: runwireHttp1ClientPolicy());
    $writer = new Http1ClientRequestWriter($request, maxBodyBytes: $bodyLimit);
    expect($writer->next())->toContain("Transfer-Encoding: chunked\r\n\r\n")
        ->and($writer->next(3))->toBe("3\r\nab\0\r\n")
        ->and($writer->next(3))->toBe("2\r\ncd\r\n")
        ->and($writer->done())->toBeFalse()
        ->and($writer->next())->toBe("0\r\nx-end: yes\r\n\r\n")
        ->and($writer->done())->toBeTrue();
})->with([16_777_216, PHP_INT_MAX]);

it('rejects unauthorized HTTP downgrade, mismatched Host and ambiguous request framing', function (): void {
    expect(fn() => new Http1ClientRequestWriter(new ClientRequest('GET', 'https://example.test/')))
        ->toThrow(InvalidArgumentException::class, 'explicit protocol preference')
        ->and(fn() => new Http1ClientRequestWriter(new ClientRequest(
            'GET',
            'http://example.test/',
            Headers::fromArray(['host' => 'attacker.test']),
            protocol: runwireHttp1ClientPolicy(),
        )))->toThrow(InvalidArgumentException::class, 'Host header')
        ->and(fn() => new Http1ClientRequestWriter(new ClientRequest(
            'GET',
            'http://example.test/',
            Headers::fromArray(['transfer-encoding' => 'chunked']),
            protocol: runwireHttp1ClientPolicy(),
        )))->toThrow(InvalidArgumentException::class, 'framing');
});


it('refuses proxy credentials on a direct origin HTTP/1.1 request before any bytes can be emitted', function (): void {
    $policy = new \Infocyph\Runwire\Http\Client\ClientProtocolPolicy(
        \Infocyph\Runwire\Http\Enum\ProtocolVersion::HTTP_1_1,
        [\Infocyph\Runwire\Http\Enum\ProtocolVersion::HTTP_1_1],
        allowPlaintext: true,
    );
    foreach (['proxy-authorization', 'proxy-connection'] as $name) {
        $request = new \Infocyph\Runwire\Http\Client\ClientRequest(
            'GET',
            'http://127.0.0.1:8080/sensitive',
            headers: \Infocyph\Runwire\Http\Headers::fromArray([$name => 'Basic never-to-origin']),
            protocol: $policy,
        );
        expect(fn() => new \Infocyph\Runwire\Http\Client\Http1ClientRequestWriter($request))
            ->toThrow(InvalidArgumentException::class, 'Proxy credentials');
    }
});

it('rejects pending or disallowed PSR destinations before serializing any HTTP/1 bytes', function (): void {
    $uri = 'https://example.test/allowed';
    $protocol = new ClientProtocolPolicy(
        preferred: ProtocolVersion::HTTP_1_1,
        allowedVersions: [ProtocolVersion::HTTP_1_1],
    );
    $pending = PsrMessageBridge::outboundRequest(new Request('GET', $uri), $protocol);
    expect(fn() => new Http1ClientRequestWriter($pending))
        ->toThrow(InvalidArgumentException::class, 'destination policy');

    $allowedProtocol = new ClientProtocolPolicy(
        preferred: ProtocolVersion::HTTP_1_1,
        allowedVersions: [ProtocolVersion::HTTP_1_1],
        destinationPolicy: new ClientDestinationPolicy([$uri]),
    );
    $accepted = PsrMessageBridge::outboundRequest(new Request('GET', $uri), $allowedProtocol);
    $serialized = (new Http1ClientRequestWriter($accepted))->next();
    expect($serialized)->toStartWith("GET /allowed HTTP/1.1\r\nHost: example.test\r\n");

    $rejected = PsrMessageBridge::outboundRequest(
        new Request('GET', 'https://example.test/other'),
        $allowedProtocol,
    );
    expect(fn() => new Http1ClientRequestWriter($rejected))
        ->toThrow(InvalidArgumentException::class, 'not approved');
});

it('rejects an upload source exceeding the remaining body budget before accounting', function (): void {
    $source = new class implements ClientBodySourceInterface {
        #[\Override]
        public function eof(): bool
        {
            return false;
        }

        #[\Override]
        public function read(int $maxBytes = PHP_INT_MAX): string
        {
            expect($maxBytes)->toBeIn([2, 4]);

            return 'abcd';
        }

        #[\Override]
        public function trailers(): ?Headers
        {
            return null;
        }
    };
    $request = new ClientRequest('POST', 'http://example.test/upload', body: $source, protocol: runwireHttp1ClientPolicy());
    $writer = new Http1ClientRequestWriter($request, maxBodyBytes: 5);
    $writer->next();
    expect($writer->next(4))->toBe("4\r\nabcd\r\n");
    expect(fn() => $writer->next(4))->toThrow(RuntimeException::class, 'byte budget')
        ->and($writer->done())->toBeTrue()
        ->and($writer->next())->toBe('');
});

it('rejects spaces in HTTP1 request targets while preserving encoded spaces', function (): void {
    $protocol = runwireHttp1ClientPolicy();
    foreach (['/a b', '/path?q=a b'] as $target) {
        $request = new ClientRequest('GET', 'http://example.test' . $target, protocol: $protocol);
        expect(fn() => new Http1ClientRequestWriter($request))
            ->toThrow(InvalidArgumentException::class, 'origin-form request target');
    }
    $valid = new ClientRequest('GET', 'http://example.test/a%20b', protocol: $protocol);
    expect((new Http1ClientRequestWriter($valid))->next())->toStartWith("GET /a%20b HTTP/1.1\r\n");
});

it('does not implicitly negotiate content compression on outbound requests', function (): void {
    $request = new ClientRequest('GET', 'http://example.test/', protocol: runwireHttp1ClientPolicy());
    expect(strtolower(new Http1ClientRequestWriter($request)->next()))->not->toContain('accept-encoding:');
    $encoded = new ClientRequest('GET', 'http://example.test/', Headers::fromArray(['accept-encoding' => 'gzip']), protocol: runwireHttp1ClientPolicy());
    expect(strtolower(new Http1ClientRequestWriter($encoded)->next()))->toContain("accept-encoding: gzip\r\n");
});

it('rejects late upload security and content fields before emitting final framing', function (string $field): void {
    $source = new class ($field) implements ClientBodySourceInterface {
        public function __construct(private readonly string $field) {}

        #[\Override]
        public function eof(): bool
        {
            return true;
        }

        #[\Override]
        public function read(int $maxBytes = PHP_INT_MAX): string
        {
            expect($maxBytes)->toBeGreaterThan(0);

            return '';
        }

        /** @throws \InvalidArgumentException */
        #[\Override]
        public function trailers(): Headers
        {
            return Headers::fromArray([$this->field => 'late']);
        }
    };
    $writer = new Http1ClientRequestWriter(new ClientRequest('POST', 'http://example.test/upload', body: $source, protocol: runwireHttp1ClientPolicy()));
    expect($writer->next())->toContain("Transfer-Encoding: chunked\r\n")
        ->and(fn() => $writer->next())->toThrow(RuntimeException::class, 'prohibited');
})->with(['authorization', 'content-type', 'content-encoding', 'cookie', 'proxy-authorization', 'host']);
