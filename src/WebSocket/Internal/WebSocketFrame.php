<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

/**
 * Carries one validated and unmasked WebSocket frame.
 *
 * @internal
 */
final readonly class WebSocketFrame
{
    /** Set only by the internal negotiated-frame factory. */
    private ?bool $compressed;

    /**
     * Create one validated, unmasked WebSocket frame.
     */
    public function __construct(
        public bool $fin,
        public int $opcode,
        public string $payload,
    ) {}

    /** Construct a frame with its negotiated RSV1 state. */
    public static function fromWire(bool $fin, int $opcode, string $payload, bool $compressed): self
    {
        $frame = new self($fin, $opcode, $payload);
        if ($compressed) {
            $frame->compressed = true;
        }

        return $frame;
    }

    /** Whether the initial frame carries a negotiated compressed message. */
    public function isCompressed(): bool
    {
        return $this->compressed ?? false;
    }
}
