<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Internal\ExtendedConnectMetadata;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;

/**
 * Represents a normalized HTTP request and its runtime request context.
 */
final readonly class HttpRequest
{
    public RequestContext $context;

    private ?ExtendedConnectMetadata $connectProtocol;

    /**
     * Create an HTTP request from normalized protocol, headers, body, and transport metadata.
     * @throws \OverflowException
     */
    public function __construct(
        public string $method,
        public string $target,
        public ProtocolVersion $version,
        public Headers $headers,
        public RequestBodyInterface $body,
        public ?string $peerAddress = null,
        public ?string $localAddress = null,
        public bool $encrypted = false,
        ?RequestContext $context = null,
    ) {
        $this->context = $context ?? RequestContext::standalone();
        $this->connectProtocol = $method === 'CONNECT' && $version === ProtocolVersion::HTTP_2 ? new ExtendedConnectMetadata() : null;

        if ($body instanceof StreamingRequestBody) {
            $requestContext = $this->context;
            $body->observeCancel(static function () use ($requestContext): void {
                $requestContext->cancel(CancellationReason::TRANSPORT_CANCELLED);
            });
        }
    }

    /**
     * @internal Create normalized HTTP/2 metadata without duplicating request-body ownership.
     * @throws \OverflowException
     */
    public static function fromHttp2(
        string $method,
        string $target,
        Headers $headers,
        RequestBodyInterface $body,
        ?string $peerAddress,
        ?string $localAddress,
        bool $encrypted,
        bool $extended,
    ): self {
        $request = new self($method, $target, ProtocolVersion::HTTP_2, $headers, $body, $peerAddress, $localAddress, $encrypted);
        if ($extended) {
            $selection = $request->connectProtocol ?? throw new \LogicException('Extended CONNECT metadata requires HTTP/2 CONNECT.');
            $selection->value = 'websocket';
        }

        return $request;
    }

    /** Return validated extended CONNECT protocol metadata, never a regular header alias. */
    public function extendedProtocol(): ?string
    {
        return $this->connectProtocol->value ?? null;
    }
}
