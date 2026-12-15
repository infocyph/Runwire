<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;

/** @internal Shared ordered TLS offer without an implicit fallback. */
final readonly class ClientAlpnOffer
{
    /** @return list<string> */
    public static function forPolicy(ClientProtocolPolicy $policy): array
    {
        $offered = [$policy->preferred === ProtocolVersion::HTTP_2 ? 'h2' : 'http/1.1'];
        if (!$policy->allowFallback) {
            return $offered;
        }
        foreach ($policy->allowedVersions as $version) {
            $alpn = $version === ProtocolVersion::HTTP_2 ? 'h2' : 'http/1.1';
            if (!in_array($alpn, $offered, true)) {
                $offered[] = $alpn;
            }
        }

        return $offered;
    }

    /** Compare exact wire permissions without reusing destination authorization. */
    public static function samePolicy(ClientProtocolPolicy $a, ClientProtocolPolicy $b): bool
    {
        return $a->preferred === $b->preferred && $a->allowedVersions === $b->allowedVersions
            && $a->allowFallback === $b->allowFallback && $a->allowPlaintext === $b->allowPlaintext;
    }
}
