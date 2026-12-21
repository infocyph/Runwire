<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2\Internal;

use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Frame;

/** @internal Common HTTP/2 frame field and payload validation. */
final readonly class FramePayload
{
    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     */
    public static function headersFragment(Frame $frame): string
    {
        $payload = $frame->payload;
        $length = strlen($payload);
        $offset = $frame->hasFlag(0x8) ? 1 : 0;
        $padding = $offset === 1 && $length > 0 ? ord($payload[0]) : 0;
        if ($offset === 1 && $length === 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Padded HTTP/2 HEADERS frame is missing pad length.');
        }
        if ($frame->hasFlag(0x20)) {
            $offset = self::consumePriorityFields($frame, $payload, $length, $offset);
        }
        if ($padding > $length - $offset) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 HEADERS padding exceeds payload length.');
        }

        return substr($payload, $offset, $length - $offset - $padding);
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     */
    public static function paddedData(Frame $frame): array
    {
        $length = strlen($frame->payload);
        if ($length === 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Padded HTTP/2 DATA frame is missing pad length.');
        }
        $padding = ord($frame->payload[0]);
        if ($padding > $length - 1) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 DATA padding exceeds payload length.');
        }
        $dataBytes = $length - 1 - $padding;

        return [substr($frame->payload, 1, $dataBytes), $length, 1 + $padding];
    }

    /**
     * Read a four-byte unsigned network-order field on a 64-bit PHP build.
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     */
    public static function unsigned32(string $bytes, int $offset = 0): int
    {
        if ($offset < 0 || $offset > strlen($bytes) - 4) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 unsigned field requires four available bytes.');
        }

        return (ord($bytes[$offset]) << 24)
            | (ord($bytes[$offset + 1]) << 16)
            | (ord($bytes[$offset + 2]) << 8)
            | ord($bytes[$offset + 3]);
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     */
    private static function consumePriorityFields(Frame $frame, string $payload, int $length, int $offset): int
    {
        if ($length - $offset < 5) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 HEADERS priority fields are truncated.');
        }
        /** @var array{1: int} $decoded */
        $decoded = unpack('N', substr($payload, $offset, 4));
        $dependency = $decoded[1] & 0x7FFF_FFFF;
        if ($dependency === $frame->streamId) {
            throw new StreamError($frame->streamId, ErrorCode::PROTOCOL_ERROR, 'HTTP/2 stream cannot depend on itself.');
        }

        return $offset + 5;
    }
}
