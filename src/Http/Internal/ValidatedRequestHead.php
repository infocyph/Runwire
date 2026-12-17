<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Headers;

/**
 * Carries normalized request-line metadata after protocol header validation.
 */
final readonly class ValidatedRequestHead
{
    private ?ExtendedConnectMetadata $connectScheme;

    /**
     * Create a validated request head.
     */
    public function __construct(
        public string $method,
        public string $target,
        public Headers $headers,
        public ?int $contentLength,
    ) {
        $this->connectScheme = $method === 'CONNECT' ? new ExtendedConnectMetadata() : null;
    }

    /** Return the extended CONNECT transport scheme only for validated WebSocket requests. */
    public function webSocketScheme(): ?string
    {
        return $this->connectScheme->value ?? null;
    }

    /** @internal Retain the validated extended CONNECT scheme separately from regular fields. */
    public function withWebSocketConnect(string $scheme): self
    {
        if ($this->webSocketScheme() !== null) {
            return $this;
        }
        $head = new self($this->method, $this->target, $this->headers, $this->contentLength);
        $selection = $head->connectScheme ?? throw new \LogicException('Extended CONNECT metadata requires CONNECT.');
        $selection->value = $scheme;

        return $head;
    }
}
