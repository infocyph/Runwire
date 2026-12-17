<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Headers;

/**
 * Carries normalized request-line metadata after protocol header validation.
 */
final readonly class ValidatedRequestHead
{
    private string $connectScheme;

    /**
     * Create a validated request head.
     */
    public function __construct(
        public string $method,
        public string $target,
        public Headers $headers,
        public ?int $contentLength,
    ) {}
    /** Return the extended CONNECT transport scheme only for validated WebSocket requests. */
    public function webSocketScheme(): ?string
    {
        return $this->connectScheme ?? null;
    }

    /** @internal Retain the validated extended CONNECT scheme separately from regular fields. */
    public function withWebSocketConnect(string $scheme): self
    {
        if (isset($this->connectScheme)) {
            return $this;
        }
        $head = clone $this;
        $head->connectScheme = $scheme;

        return $head;
    }
}
