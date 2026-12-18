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

    /** @var WeakMap<Connection, int>|null */
    private static ?WeakMap $ports = null;

    /** @var WeakMap<Connection, int>|null */
    private static ?WeakMap $tunnelPorts = null;

    /**
     * Never relabel a Runwire-authenticated connection as another HTTPS authority.
     * Externally adopted transports retain their explicit caller-verification contract.
     * @throws \InvalidArgumentException
     */
    public static function assertOrigin(Connection $connection, string $uri): void
    {
        if ($connection->isEncrypted() && self::tunnelPort($connection) !== null) {
            throw new InvalidArgumentException('Encrypted proxy tunnel is not a verified HTTP origin transport.');
        }
        $peer = self::peerName($connection);
        if ($peer === null) {
            return;
        }
        $parts = parse_url($uri);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        $port = self::port($connection);
        if (!is_string($host) || strcasecmp($peer, trim($host, '[]')) !== 0
            || ($port !== null && ($parts['port'] ?? 443) !== $port)) {
            throw new InvalidArgumentException('Outbound HTTPS origin differs from the authenticated TLS peer or destination port.');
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

    /** Return the native direct TCP or verified tunnel destination port, if known. */
    public static function port(Connection $connection): ?int
    {
        return self::$ports === null ? null : (self::$ports[$connection] ?? null);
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
    public static function registerPolicy(Connection $connection, TlsClientOptions $policy, ?int $port = null): void
    {
        $registeredPort = self::port($connection);
        if ($port !== null && ($port < 1 || $port > 65_535 || ($registeredPort !== null && $registeredPort !== $port))) {
            throw new LogicException('Authenticated TLS destination port cannot be invalid or replaced.');
        }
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
        if ($port !== null) {
            self::$ports ??= new WeakMap();
            self::$ports[$connection] ??= $port;
        }
    }

    /**
     * Record the target port of a successfully negotiated CONNECT or SOCKS5 tunnel.
     * @throws \LogicException
     */
    public static function registerTunnelPort(Connection $connection, int $port): void
    {
        if ($port < 1 || $port > 65_535) {
            throw new LogicException('Proxy tunnel destination port is invalid.');
        }
        $registered = self::tunnelPort($connection);
        if ($registered !== null && $registered !== $port) {
            throw new LogicException('Negotiated proxy tunnel destination port cannot be replaced.');
        }
        self::$tunnelPorts ??= new WeakMap();
        self::$tunnelPorts[$connection] ??= $port;
    }

    /** Return the negotiated proxy target port, distinct from the outer TCP port. */
    public static function tunnelPort(Connection $connection): ?int
    {
        return self::$tunnelPorts === null ? null : (self::$tunnelPorts[$connection] ?? null);
    }
}
