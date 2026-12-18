<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Host;

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\ContentLengthParser;
use InvalidArgumentException;
use RuntimeException;

/**
 * Normalizes host-provided request metadata and bodies into Runwire HTTP requests.
 */
final class HostRequestFactory
{
    /**
     * Validate only the framing metadata exposed by the host, not reconstructed raw wire.
     * @internal
     * @param array<string, string|list<string>> $fields
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public static function headersForBody(array $fields, int $maxBodyBytes): Headers
    {
        $headers = Headers::fromArray($fields);
        $length = null;
        foreach ($headers->all('content-length') as $value) {
            foreach (explode(',', $value) as $part) {
                $next = ContentLengthParser::parse($part);
                if ($next > $maxBodyBytes || ($length !== null && $length !== $next)) {
                    throw new InvalidArgumentException('Conflicting or excessive host Content-Length.');
                }
                $length = $next;
            }
        }

        return $headers;
    }

    /**
     * Builds an HTTP request from PHP superglobals and php://input.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function fromGlobals(int $maxBodyBytes): HttpRequest
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;
        // CGI/SAPI may expose a missing Content-Length as an empty metavariable.
        if (($server['CONTENT_LENGTH'] ?? null) === '') {
            unset($server['CONTENT_LENGTH']);
        }

        return $this->fromServer($server, $this->readInput($maxBodyBytes), $maxBodyBytes);
    }

    /**
     * @param array<string, mixed> $server
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function fromServer(array $server, string $body, int $maxBodyBytes): HttpRequest
    {
        if ($maxBodyBytes < 1) {
            throw new InvalidArgumentException('Maximum host request body size must be positive.');
        }
        if (strlen($body) > $maxBodyBytes) {
            throw new InvalidArgumentException('Host request body exceeds the configured limit.');
        }

        return new HttpRequest(
            method: $this->serverString($server, 'REQUEST_METHOD', 'GET'),
            target: $this->serverString($server, 'REQUEST_URI', '/'),
            version: HostProtocolVersion::from($this->serverString($server, 'SERVER_PROTOCOL', 'HTTP/1.1')),
            headers: self::headersForBody($this->headers($server), $maxBodyBytes),
            body: new BufferedRequestBody($body),
            peerAddress: $this->address($server, 'REMOTE_ADDR', 'REMOTE_PORT'),
            localAddress: $this->address($server, 'SERVER_ADDR', 'SERVER_PORT'),
            encrypted: $this->encrypted($server),
        );
    }

    /** @throws \InvalidArgumentException */
    private static function lengthValue(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Invalid exposed host Content-Length.');
        }

        return (string) $value;
    }

    /** @param array<string, mixed> $server */
    private function address(array $server, string $addressKey, string $portKey): ?string
    {
        $address = $server[$addressKey] ?? null;
        if (!is_string($address) || $address === '') {
            return null;
        }

        $port = $server[$portKey] ?? null;
        if (!is_int($port) && !is_string($port)) {
            return $address;
        }
        $portString = (string) $port;
        if ($portString === '' || preg_match('/^\d+$/D', $portString) !== 1 || (int) $portString > 65_535) {
            return $address;
        }

        return str_contains($address, ':') ? sprintf('[%s]:%s', $address, $portString) : $address . ':' . $portString;
    }

    /** @param array<string, mixed> $server */
    private function encrypted(array $server): bool
    {
        $https = $server['HTTPS'] ?? null;
        if (is_string($https) && !in_array(strtolower($https), ['', 'off', '0'], true)) {
            return true;
        }

        return strtolower($this->serverString($server, 'REQUEST_SCHEME')) === 'https';
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, string|list<string>>
     * @throws \InvalidArgumentException
     */
    private function headers(array $server): array
    {
        $headers = [];
        $lengths = [];
        foreach ($server as $key => $value) {
            $name = match (true) {
                $key === 'CONTENT_LENGTH' => 'content-length',
                $key === 'CONTENT_TYPE' => 'content-type',
                str_starts_with($key, 'HTTP_') => str_replace('_', '-', strtolower(substr($key, 5))),
                default => null,
            };
            if ($name === 'content-length') {
                $lengths[] = self::lengthValue($value);
            } elseif ($name !== null && (is_string($value) || is_int($value) || is_float($value))) {
                $headers[$name] = (string) $value;
            }
        }

        if ($lengths !== []) {
            $headers['content-length'] = $lengths;
        }

        return $headers;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function readInput(int $maxBodyBytes): string
    {
        if ($maxBodyBytes < 1) {
            throw new InvalidArgumentException('Maximum host request body size must be positive.');
        }

        $stream = fopen('php://input', 'rb');
        if (!is_resource($stream)) {
            throw new RuntimeException('Unable to open the host request body stream.');
        }

        try {
            $body = '';
            while (!feof($stream)) {
                $readBytes = 1 + min(8_191, max(0, $maxBodyBytes - strlen($body)));
                $chunk = fread($stream, $readBytes);
                if ($chunk === false) {
                    throw new RuntimeException('Unable to read the host request body stream.');
                }
                $body .= $chunk;
                if (strlen($body) > $maxBodyBytes) {
                    throw new InvalidArgumentException('Host request body exceeds the configured limit.');
                }
                if ($chunk === '') {
                    break;
                }
            }

            return $body;
        } finally {
            fclose($stream);
        }
    }

    /** @param array<string, mixed> $server */
    private function serverString(array $server, string $key, string $default = ''): string
    {
        $value = $server[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
