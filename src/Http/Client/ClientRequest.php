<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Http\Client\Internal\PendingOutboundUri;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Enum\OutboundUriSource;
use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\RequestDeadline;
use InvalidArgumentException;

/** Immutable outbound request envelope; incremental uploads use a body source. */
final readonly class ClientRequest
{
    /** The requested URI. Use uriForSend() at outbound transport boundaries. */
    public string $uri;

    /** The caller-owned URI is absent while the destination awaits authorization. */
    private ?string $suppliedUri;

    /**
     * Validate an absolute origin, method token, streaming body and explicit protocol policy.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $method,
        string|PendingOutboundUri $uri,
        public Headers $headers = new Headers(),
        public ?ClientBodySourceInterface $body = null,
        public ClientProtocolPolicy $protocol = new ClientProtocolPolicy(),
        public ?CancellationToken $cancellation = null,
        public ?RequestDeadline $deadline = null,
        public OutboundUriSource $uriSource = OutboundUriSource::DIRECT,
    ) {
        if ($uri instanceof PendingOutboundUri) {
            $this->suppliedUri = null;
            $uri = $uri->value;
        } else {
            $this->suppliedUri = $uri;
        }
        $this->uri = $uri;
        if (preg_match("/^[!#$%&'*+.^_\x60|~0-9A-Za-z-]+$/D", $method) !== 1) {
            throw new InvalidArgumentException('Outbound HTTP method must be a valid token.');
        }
        $parts = parse_url($uri);
        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['https', 'http'], true)
            || $parts['host'] === ''
            || (isset($parts['port']) && $parts['port'] === 0)
            || isset($parts['user'])
            || isset($parts['pass'])
            || preg_match('/[\\x00-\\x20\\x7F]/', $parts['host']) === 1
            || str_contains($uri, "\r")
            || str_contains($uri, "\n")
            || str_contains($uri, '#')) {
            throw new InvalidArgumentException('Outbound HTTP URI must use an absolute http(s) origin without fragment or credentials.');
        }
        if (strtolower($parts['scheme']) === 'http' && !$protocol->allowPlaintext) {
            throw new InvalidArgumentException('Plaintext HTTP URI requires an explicit client protocol policy opt-in.');
        }
    }

    /**
     * @internal Require destination approval before sending to a new origin.
     * @throws \InvalidArgumentException
     */
    public function pendingRedirect(string $uri, Headers $headers): self
    {
        return $this->copyForRedirect(new PendingOutboundUri($uri), $headers);
    }

    /**
     * @internal Carry the destination requirement to a verified same-origin target.
     * @throws \InvalidArgumentException
     */
    public function redirected(string $uri, Headers $headers): self
    {
        if ($this->suppliedUri === null || $this->uriSource === OutboundUriSource::PSR_APPROVAL_MATCH) {
            return $this->pendingRedirect($uri, $headers);
        }

        return $this->copyForRedirect($uri, $headers);
    }

    /**
     * Resolve the current destination before a dial or send on an existing transport.
     * @throws \InvalidArgumentException
     */
    public function uriForSend(): string
    {
        if ($this->protocol->destinationPolicy !== null) {
            return $this->protocol->destinationPolicy->authorize($this->uri);
        }
        if ($this->suppliedUri === null) {
            throw new InvalidArgumentException('Outbound requests need an approved URI or a configured destination policy.');
        }

        return $this->suppliedUri;
    }

    /**
     * Advertise available bounded decoders, preserving an explicit caller preference.
     * @throws \InvalidArgumentException
     */
    public function withAcceptedCompression(HttpCompressionPolicy $policy): self
    {
        $codings = $policy->decodedCodings();
        if ($codings === [] || $this->headers->has('accept-encoding')) {
            return $this;
        }
        $fields = $this->headers->fields();
        $fields[] = new HeaderField('accept-encoding', implode(', ', array_map(static fn(ContentCoding $coding): string => $coding->value, $codings)));

        return new self(
            $this->method,
            $this->suppliedUri ?? new PendingOutboundUri($this->uri),
            new Headers($fields),
            $this->body,
            $this->protocol,
            $this->cancellation,
            $this->deadline,
            $this->uriSource,
        );
    }

    /**
     * @internal Give a client-owned copy its linked cancellation token.
     * @throws \InvalidArgumentException
     */
    public function withCancellation(CancellationToken $cancellation): self
    {
        return new self(
            $this->method,
            $this->suppliedUri ?? new PendingOutboundUri($this->uri),
            $this->headers,
            $this->body,
            $this->protocol,
            $cancellation,
            $this->deadline,
            $this->uriSource,
        );
    }

    /**
     * Use the selected codec policy for an explicitly eligible upload without existing coding or length metadata.
     * @throws \Throwable
     */
    public function withCompressedUpload(HttpCompressionPolicy $policy, bool $eligible, ?int $decodedLength = null, ContentCoding $coding = ContentCoding::GZIP): self
    {
        if ($decodedLength !== null && $decodedLength < 0) {
            throw new InvalidArgumentException('HTTP upload representation length cannot be negative.');
        }
        if (!$eligible || $coding === ContentCoding::IDENTITY || ($decodedLength ?? 0) < $policy->minimumDecodedBytes
            || ($decodedLength ?? 0) > $policy->maxDecodedBytes
            || $this->body === null || $this->body instanceof ClientGzipUpload || $this->body instanceof ClientCompressedUpload
            || $this->hasUploadRepresentationMetadata()) {
            return $this;
        }

        return $this->withEncodedUpload(ClientCompressedUpload::forPolicy($this->body, $policy, $coding), $coding);
    }

    /**
     * Opt in to bounded gzip upload; existing coding or encoded length is not rewritten.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    public function withGzipBody(int $maxInputBytes = 16_777_216): self
    {
        if ($this->body === null || $this->body instanceof ClientGzipUpload
            || $this->headers->has('content-encoding') || $this->headers->has('content-length')) {
            throw new InvalidArgumentException('Gzip upload requires an uncoded streaming body without an encoded Content-Length.');
        }

        return $this->withEncodedUpload(new ClientGzipUpload($this->body, $maxInputBytes), ContentCoding::GZIP);
    }

    /** @throws \InvalidArgumentException */
    private function copyForRedirect(string|PendingOutboundUri $uri, Headers $headers): self
    {
        return new self(
            method: $this->method,
            uri: $uri,
            headers: $headers,
            protocol: $this->protocol,
            cancellation: $this->cancellation,
            deadline: $this->deadline,
            uriSource: OutboundUriSource::REDIRECT,
        );
    }

    private function hasUploadRepresentationMetadata(): bool
    {
        return array_any(
            ['content-encoding', 'content-length', 'content-range', 'content-digest', 'repr-digest', 'digest', 'content-md5'],
            fn(string $field): bool => $this->headers->has($field),
        );
    }

    /** @throws \InvalidArgumentException */
    private function withEncodedUpload(ClientBodyReadyInterface $body, ContentCoding $coding): self
    {
        $fields = $this->headers->fields();
        $fields[] = new HeaderField('content-encoding', $coding->value);

        return new self(
            $this->method,
            $this->suppliedUri ?? new PendingOutboundUri($this->uri),
            new Headers($fields),
            $body,
            $this->protocol,
            $this->cancellation,
            $this->deadline,
            $this->uriSource,
        );
    }
}
