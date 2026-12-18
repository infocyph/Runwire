<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

use InvalidArgumentException;

/** @internal Validate a UTF-8 stream with at most three retained bytes. */
final readonly class WebSocketUtf8Stream
{
    /**
     * Return an incomplete code-point suffix; reject invalid completed prefixes.
     * @throws \InvalidArgumentException
     */
    public static function tail(string $previous, string $bytes, bool $final): string
    {
        $text = $previous === '' ? $bytes : $previous . $bytes;
        if (WebSocketWireCodec::validUtf8($text)) {
            return '';
        }
        if (!$final) {
            for ($length = 1; $length <= min(3, strlen($text)); ++$length) {
                $suffix = substr($text, -$length);
                if (preg_match('/^(?:[\xC2-\xDF]|[\xE0-\xEF]|\xE0[\xA0-\xBF]|[\xE1-\xEC\xEE-\xEF][\x80-\xBF]|\xED[\x80-\x9F]|[\xF0-\xF4]|\xF0[\x90-\xBF][\x80-\xBF]?|[\xF1-\xF3][\x80-\xBF]{1,2}|\xF4[\x80-\x8F][\x80-\xBF]?)$/D', $suffix) === 1
                    && WebSocketWireCodec::validUtf8(substr($text, 0, -$length))) {
                    return $suffix;
                }
            }
        }

        throw new InvalidArgumentException('WebSocket text fragment contains invalid UTF-8.');
    }
}
