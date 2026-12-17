<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

use InvalidArgumentException;

/**
 * Encodes server frames and validates/decodes close payloads.
 *
 * @internal
 */
final readonly class WebSocketWireCodec
{
    /**
     * Validate a close code allowed on the wire.
     * @throws \InvalidArgumentException
     */
    public static function assertCloseCode(int $code): void
    {
        $standard = $code >= 1000
            && $code <= 1014
            && !in_array($code, [1004, 1005, 1006], true);
        $application = $code >= 3000 && $code <= 4999;
        if (!$standard && !$application) {
            throw new InvalidArgumentException('WebSocket close code is not valid for transmission.');
        }
    }

    /**
     * Validate UTF-8 required by text and close-reason fields.
     * @throws \InvalidArgumentException
     */
    public static function assertUtf8(string $value, string $label): void
    {
        if (!self::validUtf8($value)) {
            throw new InvalidArgumentException(sprintf('%s must contain valid UTF-8.', $label));
        }
    }

    /**
     * Encode a client-to-server frame with a fresh cryptographic masking key.
     * @throws \InvalidArgumentException
     */
    public static function clientFrame(int $opcode, string $payload, bool $fin = true): string
    {
        return self::clientFragment($opcode, $payload, $fin, false);
    }

    /**
     * Encode a masked client data or control fragment with explicit RSV1 state.
     * @throws \InvalidArgumentException
     */
    public static function clientFragment(int $opcode, string $payload, bool $fin, bool $compressed): string
    {
        if (!in_array($opcode, [0x0, 0x1, 0x2, 0x8, 0x9, 0xA], true)
            || ($compressed && !in_array($opcode, [0x1, 0x2], true))) {
            throw new InvalidArgumentException('WebSocket client opcode is reserved or unsupported.');
        }

        $length = strlen($payload);
        if ($length > 1_048_576 || ($opcode >= 0x8 && (!$fin || $length > 125))) {
            throw new InvalidArgumentException('WebSocket client control or payload limits exceeded.');
        }

        $header = self::header(($fin ? 0x80 : 0) + ($compressed ? 0x40 : 0) + $opcode, $length, 0x80);

        $mask = random_bytes(4);

        return $header . $mask . ($payload ^ str_repeat($mask, intdiv($length + 3, 4)));
    }

    /**
     * Encode one unmasked server-to-client frame.
     * @throws \InvalidArgumentException
     */
    public static function frame(int $opcode, string $payload): string
    {
        if ($opcode < 0 || $opcode > 15) {
            throw new InvalidArgumentException('WebSocket opcode must be between 0 and 15.');
        }

        return self::header(0x80 + $opcode, strlen($payload), 0) . $payload;
    }

    /**
     * Decode and validate a peer close payload.
     *
     * @return array{0: int, 1: string}
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     */
    public static function parseClosePayload(string $payload): array
    {
        $length = strlen($payload);
        if ($length === 0) {
            return [1005, ''];
        }
        if ($length === 1) {
            throw new WebSocketProtocolException(1002, 'WebSocket close payload cannot contain one byte.');
        }

        $code = (ord($payload[0]) << 8) | ord($payload[1]);

        try {
            self::assertCloseCode($code);
        } catch (InvalidArgumentException) {
            throw new WebSocketProtocolException(1002, 'Peer sent an invalid WebSocket close code.');
        }

        $reason = substr($payload, 2);
        if (!self::validUtf8($reason)) {
            throw new WebSocketProtocolException(1007, 'Peer sent an invalid UTF-8 WebSocket close reason.');
        }

        return [$code, $reason];
    }

    /**
     * Encode a server data fragment or a complete control frame.
     * @throws \InvalidArgumentException
     */
    public static function serverFragment(int $opcode, string $payload, bool $final, bool $compressed = false): string
    {
        if (!in_array($opcode, [0x0, 0x1, 0x2, 0x8, 0x9, 0xA], true)
            || ($compressed && !in_array($opcode, [0x1, 0x2], true))
            || ($opcode >= 0x8 && (!$final || strlen($payload) > 125))) {
            throw new InvalidArgumentException('Invalid WebSocket fragment or control frame.');
        }

        return self::header(($final ? 0x80 : 0) + ($compressed ? 0x40 : 0) + $opcode, strlen($payload), 0) . $payload;
    }

    /** Validate complete text messages and close reasons with the same native UTF-8 rule. */
    public static function validUtf8(string $value): bool
    {
        return $value === '' || preg_match('//u', $value) === 1;
    }

    /**
     * @param int<0, 255> $first
     * @param non-negative-int $length
     * @param int<0, 128> $maskFlag Zero for server frames or 128 for client frames.
     */
    private static function header(int $first, int $length, int $maskFlag): string
    {
        $prefix = chr($first);
        if ($length < 126) {
            return $prefix . chr($maskFlag + $length);
        }
        if ($length <= 65_535) {
            return $prefix . chr($maskFlag + 126) . pack('n', $length);
        }

        return $prefix . chr($maskFlag + 127) . pack('NN', 0, $length);
    }
}
