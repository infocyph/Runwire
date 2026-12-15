<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

/**
 * Reject fields whose semantics cannot safely be applied after the body.
 * Custom end-to-end metadata retains its order and multiplicity.
 *
 * @internal
 */
final readonly class TrailerFieldPolicy
{
    /** @var array<string, true> */
    private const array FORBIDDEN = [
        'authorization' => true,
        'connection' => true,
        'content-encoding' => true,
        'content-length' => true,
        'content-range' => true,
        'content-type' => true,
        'cookie' => true,
        'expect' => true,
        'host' => true,
        'keep-alive' => true,
        'proxy-authenticate' => true,
        'proxy-authorization' => true,
        'proxy-connection' => true,
        'range' => true,
        'set-cookie' => true,
        'te' => true,
        'trailer' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
        'www-authenticate' => true,
    ];

    /** Check a field name already normalized by the transport header validator. */
    public static function allows(string $name): bool
    {
        return !isset(self::FORBIDDEN[$name]);
    }
}
