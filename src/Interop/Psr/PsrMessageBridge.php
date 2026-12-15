<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Interop\Psr;

use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Internal\PendingOutboundUri;
use Infocyph\Runwire\Http\Enum\OutboundUriSource;
use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\RequestDeadline;
use InvalidArgumentException;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Opt-in PSR-7/17 metadata adapter; the Runwire runtime has no required PSR dependencies.
 * PSR stream methods may block: do not read them on the Runwire reactor.
 */
final readonly class PsrMessageBridge
{
    /**
     * Convert bounded PSR-7 HTTP header metadata without consuming the body stream.
     * @throws \InvalidArgumentException
     */
    public static function headers(MessageInterface $message): Headers
    {
        $fields = [];
        $bytes = 0;
        foreach ($message->getHeaders() as $name => $values) {
            if (!is_string($name)) {
                throw new InvalidArgumentException('PSR header names must be strings.');
            }
            foreach ($values as $value) {
                $bytes += strlen($name) + strlen($value) + 4;
                if (count($fields) >= 100 || $bytes > 65_536) {
                    throw new InvalidArgumentException('PSR HTTP header count or size exceeded bounded Runwire limits.');
                }
                $fields[] = new HeaderField($name, $value);
            }
        }

        return new Headers($fields);
    }

    /**
     * Adapt bodyless PSR metadata with an optional exact URI approval.
     *
     * The approved URI must originate from trusted application configuration,
     * never from the incoming PSR request. Comparing the entire URI (including
     * path and query) rejects any substitution when approval is supplied.
     * Without explicit approval, conversion preserves the URI for inspection
     * and the outbound client requires a matching destination policy to send it.
     *
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \InvalidArgumentException
     */
    public static function outboundRequest(
        RequestInterface $request,
        ?ClientProtocolPolicy $policy = null,
        ?CancellationToken $cancellation = null,
        ?RequestDeadline $deadline = null,
        ?string $approvedUri = null,
    ): ClientRequest {
        $body = $request->getBody();
        if (!$body->isSeekable() || $body->getSize() !== 0) {
            throw new RuntimeUnavailableException(
                'PSR stream reads may block the reactor; only bodyless requests are adapted directly.',
            );
        }
        $requestUri = (string) $request->getUri();
        if ($approvedUri !== null && ($approvedUri === '' || $approvedUri !== $requestUri)) {
            throw new InvalidArgumentException(
                'PSR outbound request URI must exactly match the supplied approved URI.',
            );
        }

        self::assertRequestTarget($request, $requestUri);

        return new ClientRequest(
            $request->getMethod(),
            $approvedUri ?? new PendingOutboundUri($requestUri),
            self::headers($request),
            protocol: $policy ?? new ClientProtocolPolicy(),
            cancellation: $cancellation,
            deadline: $deadline,
            uriSource: $approvedUri === null ? OutboundUriSource::PSR_REQUEST : OutboundUriSource::PSR_APPROVAL_MATCH,
        );
    }

    /**
     * Never consumes the body: caller must supply an appropriate off-loop stream bridge.
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \InvalidArgumentException
     */
    public static function requestMetadata(ClientRequest $request, RequestFactoryInterface $factory): RequestInterface
    {
        if ($request->body !== null) {
            throw new RuntimeUnavailableException('Streaming body requires a bounded off-reactor PSR stream adapter.');
        }

        $message = $factory->createRequest($request->method, $request->uri);
        foreach (self::headerMap($request->headers) as $name => $values) {
            $message = $message->withHeader($name, $values);
        }

        return $message;
    }

    /**
     * Creates response headers only; no synchronous PSR stream read or response execution.
     * @throws \InvalidArgumentException
     */
    public static function responseMetadata(int $status, Headers $headers, ResponseFactoryInterface $factory): ResponseInterface
    {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException('Invalid HTTP response status.');
        }
        $message = $factory->createResponse($status);
        foreach (self::headerMap($headers) as $name => $values) {
            $message = $message->withHeader($name, $values);
        }

        return $message;
    }

    /** @throws \InvalidArgumentException */
    private static function assertRequestTarget(RequestInterface $request, string $uri): void
    {
        $parts = parse_url($uri);
        if ($parts === false) {
            throw new InvalidArgumentException('Invalid PSR outbound request URI.');
        }
        $target = $parts['path'] ?? '/';
        if ($target === '') {
            $target = '/';
        }
        if (isset($parts['query'])) {
            $target .= '?' . $parts['query'];
        }
        if ($request->getRequestTarget() !== $target) {
            throw new InvalidArgumentException('PSR request target must match the URI origin-form target.');
        }
    }

    /** @return array<string, list<string>> */
    private static function headerMap(Headers $headers): array
    {
        $map = [];
        foreach ($headers->fields() as $field) {
            $map[$field->name][] = $field->value;
        }

        return $map;
    }
}
