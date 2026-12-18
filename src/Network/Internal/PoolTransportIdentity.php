<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\Network\Connection;
use LogicException;
use WeakMap;

/** @internal Immutable pool partition provenance over a connection's lifetime. */
final class PoolTransportIdentity
{
    /** @var WeakMap<Connection, string>|null */
    private static ?WeakMap $identities = null;

    /**
     * Bind the first admitted pool partition; never relabel a borrowed socket.
     * @throws \LogicException
     */
    public static function bind(Connection $connection, string $identity): void
    {
        if (!self::matches($connection, $identity)) {
            throw new LogicException('Pooled transport identity cannot be replaced.');
        }
        self::$identities ??= new WeakMap();
        self::$identities[$connection] ??= $identity;
    }

    /** Check an existing binding without creating one for unpooled connections. */
    public static function matches(Connection $connection, string $identity): bool
    {
        $bound = self::$identities === null ? null : (self::$identities[$connection] ?? null);

        return $bound === null || hash_equals($bound, $identity);
    }
}
