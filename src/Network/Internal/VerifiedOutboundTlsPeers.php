<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\TlsClientOptions;
use InvalidArgumentException;
use LogicException;
use WeakMap;

/**
 * @internal
 * Only the verified outbound TLS dialer records an authenticated peer.
 * Weak keys retire identity when a connection goes out of scope.
 */
final class VerifiedOutboundTlsPeers
{
    /** @var WeakMap<Connection, string>|null */
    private static ?WeakMap $names = null;

    /** @var WeakMap<Connection, string>|null */
    private static ?WeakMap $policies = null;

    /**
     * Never relabel a Runwire-authenticated connection as another HTTPS host.
     * Externally adopted transports retain their explicit caller-verification contract.
     * @throws \InvalidArgumentException
     */
    public static function assertOrigin(Connection $connection, string $uri): void
    {
        $peer = self::peerName($connection);
        if ($peer === null) {
            return;
        }
        $host = parse_url($uri, PHP_URL_HOST);
        if (!is_string($host) || strcasecmp($peer, trim($host, '[]')) !== 0) {
            throw new InvalidArgumentException('Outbound HTTPS origin differs from the authenticated TLS peer.');
        }
    }

    /**
     * Compute the immutable configured trust identity without retaining a passphrase.
     * File contents and tenant policy revisions remain explicit caller-owned boundaries.
     */
    public static function fingerprint(TlsClientOptions $policy): string
    {
        return hash('sha3-256', serialize([
            strtolower($policy->peerName),
            $policy->caFile,
            $policy->caPath,
            $policy->clientCertificate,
            $policy->clientPrivateKey,
            $policy->alpnProtocols,
        ]));
    }

    /** Return null for plain, accepted or otherwise unverified streams. */
    public static function peerName(Connection $connection): ?string
    {
        return self::$names === null ? null : (self::$names[$connection] ?? null);
    }

    /** Return the captured native trust configuration identity, if available. */
    public static function policyFingerprint(Connection $connection): ?string
    {
        return self::$policies === null ? null : (self::$policies[$connection] ?? null);
    }

    /**
     * Record the peer only after the dialer's secure client TLS handshake succeeded.
     * @throws \LogicException
     */
    public static function register(Connection $connection, string $peerName): void
    {
        if (!$connection->isEncrypted() || $peerName === '') {
            throw new LogicException('Verified outbound TLS requires an authenticated encrypted connection.');
        }

        if (self::$names === null) {
            /** @var WeakMap<Connection, string> $names */
            $names = new WeakMap();
            self::$names = $names;
        }
        $registered = self::$names[$connection] ?? null;
        if ($registered !== null && strcasecmp($registered, $peerName) !== 0) {
            throw new LogicException('Authenticated TLS peer identity cannot be replaced.');
        }
        self::$names[$connection] ??= $peerName;
    }

    /**
     * Register complete native TLS configuration provenance after verified negotiation.
     * @throws \LogicException
     */
    public static function registerPolicy(Connection $connection, TlsClientOptions $policy): void
    {
        self::register($connection, $policy->peerName);
        $fingerprint = self::fingerprint($policy);
        $existing = self::policyFingerprint($connection);
        if ($existing !== null && !hash_equals($existing, $fingerprint)) {
            throw new LogicException('Authenticated TLS policy cannot be replaced.');
        }
        if (self::$policies === null) {
            /** @var WeakMap<Connection, string> $policies */
            $policies = new WeakMap();
            self::$policies = $policies;
        }
        self::$policies[$connection] ??= $fingerprint;
    }
}
