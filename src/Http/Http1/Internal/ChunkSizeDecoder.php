<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http1\Internal;

/**
 * Decodes bounded HTTP/1.1 chunk-size lines.
 */
final class ChunkSizeDecoder
{
    // RFC 9112 section 7.1.1. Token and quoted-pair runs never backtrack.
    private const string EXTENSIONS = <<<'REGEX'
        @\G(?:
            [ \t]*+ ; [ \t]*+ [!#$%&'*+.^_`|~0-9A-Za-z-]++
            (?: [ \t]*+ = [ \t]*+ (?:
                [!#$%&'*+.^_`|~0-9A-Za-z-]++
                | " (?: [\x09\x20\x21\x23-\x5B\x5D-\x7E\x80-\xFF]++ | \\ [\x09\x20-\x7E\x80-\xFF] )*+ "
            ))?
        )++\z@x
        REGEX;

    /**
     * Decode a chunk-size line while enforcing the remaining body limit.
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     */
    public function decode(string $line, int $maxBodyBytes, int $bodyReceived): int
    {
        $semicolon = strpos($line, ';');
        $sizeText = $semicolon === false ? $line : rtrim(substr($line, 0, $semicolon), " \t");
        if ($sizeText === '' || preg_match('/^[0-9A-Fa-f]+$/D', $sizeText) !== 1) {
            throw new ParseFailure(400, 'Malformed chunk size.');
        }

        if ($semicolon !== false && preg_match(self::EXTENSIONS, $line, offset: $semicolon) !== 1) {
            throw new ParseFailure(400, 'Malformed chunk extension.');
        }

        return $this->hexToInt($sizeText, $maxBodyBytes - $bodyReceived);
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     */
    private function hexToInt(string $hex, int $remainingBodyBytes): int
    {
        $value = 0;
        $length = strlen($hex);
        for ($index = 0; $index < $length; ++$index) {
            $byte = ord($hex[$index]);
            $nibble = $byte <= 57 ? $byte - 48 : (($byte | 32) - 87);
            // Enforce the body bound before multiplication; this also prevents
            // overflow because the remaining limit cannot exceed PHP_INT_MAX.
            if ($remainingBodyBytes < $nibble || $value > intdiv($remainingBodyBytes - $nibble, 16)) {
                throw new ParseFailure(413, 'Chunked request body exceeds configured limit.');
            }

            $value = ($value * 16) + $nibble;
        }

        return $value;
    }
}
