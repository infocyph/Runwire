<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2\Internal;

use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\Http2\PeerSettings;

/**
 * Encodes bounded HTTP/2 response header blocks and compact initial responses.
 * @internal
 */
final readonly class ResponseHeaderEncoder
{
    private const int OUTBOUND_FRAME_SIZE = 16_384;

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @throws \InvalidArgumentException
     */
    public static function encodeInitialResponse(Encoder $encoder, Http2Stream $stream, array $headers, string $data): string
    {
        $dataBytes = strlen($data);
        $block = $encoder->encode($headers);
        $wire = FrameWriter::encode(new Frame(
            FrameType::HEADERS->value,
            $dataBytes === 0 ? 0x5 : 0x4,
            $stream->id,
            $block,
        ));
        if ($dataBytes > 0) {
            $wire .= FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, $stream->id, $data));
        }

        return $wire;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return list<Frame>|null
     * @throws \InvalidArgumentException
     */
    public static function headerFrames(
        Encoder $encoder,
        Http2Limits $limits,
        PeerSettings $peerSettings,
        Http2Stream $stream,
        array $headers,
    ): ?array {
        $bytes = self::headerListBytes($headers);
        $peerLimit = $peerSettings->maxHeaderListSize ?? PHP_INT_MAX;
        if ($bytes > min($peerLimit, $limits->maxHeaderListBytes)) {
            return null;
        }

        $block = $encoder->encode($headers);
        if (strlen($block) > $limits->maxHeaderBlockBytes) {
            return null;
        }

        $frameSize = max(1, min($peerSettings->maxFrameSize, self::OUTBOUND_FRAME_SIZE));
        $chunks = str_split($block, $frameSize) ?: [''];
        $frames = [];
        $type = FrameType::HEADERS;
        foreach ($chunks as $index => $chunk) {
            $last = $index === count($chunks) - 1;
            $frames[] = new Frame($type->value, $last ? 0x4 : 0, $stream->id, $chunk);
            $type = FrameType::CONTINUATION;
        }

        return $frames;
    }

    /** @param list<array{0: string, 1: string}> $headers */
    public static function headerListBytes(array $headers): int
    {
        $bytes = 0;
        foreach ($headers as [$name, $value]) {
            $bytes += 32 + strlen($name) + strlen($value);
        }

        return $bytes;
    }
}
