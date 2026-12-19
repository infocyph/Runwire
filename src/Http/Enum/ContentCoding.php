<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Enum;

use Infocyph\Runwire\Http\Headers;
use RuntimeException;

/** Representation codings available to the explicit HTTP policy. */
enum ContentCoding: string
{
    case BROTLI = 'br';

    case GZIP = 'gzip';

    case IDENTITY = 'identity';

    case ZSTD = 'zstd';

    /** @throws \RuntimeException */
    public static function fromHeaders(Headers $headers): self
    {
        $fields = $headers->all('content-encoding');
        if ($fields === []) {
            return self::IDENTITY;
        }
        if (count($fields) !== 1) {
            throw new RuntimeException('Ambiguous HTTP content coding.');
        }

        return self::tryFrom(strtolower(trim($fields[0], " \t")))
            ?? throw new RuntimeException('Unsupported HTTP content coding.');
    }
}
