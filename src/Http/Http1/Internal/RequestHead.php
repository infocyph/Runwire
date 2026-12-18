<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http1\Internal;

use Infocyph\Runwire\Http\Http1\Enum\ParserState;

/**
 * Holds validated HTTP/1.1 request framing metadata.
 */
final readonly class RequestHead
{
    /**
     * Create validated request-head framing metadata.
     */
    public function __construct(
        public int $contentLength,
        public bool $chunked,
        public bool $expectContinue,
        public bool $closeRequested,
    ) {}

    /** @internal Select the parser state from validated framing. */
    public function bodyState(): ParserState
    {
        return match (true) {
            $this->chunked => ParserState::CHUNK_SIZE,
            $this->contentLength > 0 => ParserState::FIXED_BODY,
            default => ParserState::WAIT_RESPONSE,
        };
    }

    /** @internal A bodyless request does not need a Continue response. */
    public function expectsContinue(): bool
    {
        return $this->expectContinue && ($this->chunked || $this->contentLength > 0);
    }
}
