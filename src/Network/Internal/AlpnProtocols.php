<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use InvalidArgumentException;

/** @internal Shared native ALPN vector validation for server and client TLS. */
final readonly class AlpnProtocols
{
    /**
     * @param list<string> $protocols
     * @throws \InvalidArgumentException
     */
    public static function validate(array $protocols): void
    {
        $bytes = 0;
        foreach ($protocols as $protocol) {
            $length = strlen($protocol);
            if ($length === 0 || $length > 255 || str_contains($protocol, ',') || str_contains($protocol, "\0")) {
                throw new InvalidArgumentException('Every ALPN protocol must be a nonempty identifier of at most 255 bytes without delimiters.');
            }
            $bytes += $length + 1;
            if ($bytes > 65_535) {
                throw new InvalidArgumentException('ALPN protocol vector exceeds the TLS wire length.');
            }
        }
        if (count(array_unique($protocols)) !== count($protocols)) {
            throw new InvalidArgumentException('ALPN protocols must be unique.');
        }
    }
}
