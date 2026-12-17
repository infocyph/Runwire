<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

/**
 * Carries the validated initial RSV1 data frame of a compressed message.
 *
 * @internal
 */
final readonly class WebSocketCompressedFrame
{
    /** Create one validated compressed data frame. */
    public function __construct(
        public bool $fin,
        public int $opcode,
        public string $payload,
    ) {}
}
