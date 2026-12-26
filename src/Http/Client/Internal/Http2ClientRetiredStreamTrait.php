<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\Internal\FramePayload;
use RuntimeException;

/** @internal Drain in-flight peer frames for canceled multiplex streams. */
trait Http2ClientRetiredStreamTrait
{
    /** @var array<int, Http2ClientResponseParser> */
    private array $retired = [];

    /**
     * Drain previously canceled response frames without publishing callbacks.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function retiredFrame(Frame $frame, Http2ClientResponseParser $response): string
    {
        if ($frame->knownType() === FrameType::RST_STREAM) {
            if ($frame->flags !== 0 || strlen($frame->payload) !== 4) {
                throw new RuntimeException('H2 retired stream RST_STREAM requires four bytes and no flags.');
            }
            unset($this->retired[$frame->streamId]);

            return '';
        }
        if ($frame->knownType() === FrameType::HEADERS || $frame->knownType() === FrameType::CONTINUATION) {
            $this->trackHeaderBlock($frame);
            if ($response->discardHeaders($frame)) {
                unset($this->retired[$frame->streamId]);
            }

            return '';
        }
        if ($frame->knownType() !== FrameType::DATA || ($frame->flags & ~0x9) !== 0) {
            throw new RuntimeException('H2 retired stream received an unsafe control/header frame.');
        }
        if ($frame->hasFlag(0x8)) {
            FramePayload::paddedData($frame);
        }
        if ($frame->hasFlag(0x1)) {
            unset($this->retired[$frame->streamId]);
        }

        return self::credit($frame, false);
    }
}
