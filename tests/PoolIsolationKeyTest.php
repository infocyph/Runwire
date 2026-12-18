<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Network\DialEndpoint;
use Infocyph\Runwire\Network\PoolIsolationKey;
use Infocyph\Runwire\Network\TlsClientOptions;
use InvalidArgumentException;
use LogicException;

it('canonicalizes only DNS host casing while keeping endpoint and scope boundaries distinct', function (): void {
    $one = new PoolIsolationKey(DialEndpoint::parse('tcp://Example.test:443'), 'tenant-one');
    $same = new PoolIsolationKey(DialEndpoint::parse('tcp://example.test:443'), 'tenant-one');
    $otherPort = new PoolIsolationKey(DialEndpoint::parse('tcp://example.test:8443'), 'tenant-one');
    $otherScope = new PoolIsolationKey(DialEndpoint::parse('tcp://example.test:443'), 'tenant-two');
    $unix = new PoolIsolationKey(DialEndpoint::parse('unix:///tmp/runwire-pool.sock'), 'tenant-one');

    expect($one->equals($same))->toBeTrue()
        ->and($one->id())->toBe($same->id())
        ->and(strlen($one->id()))->toBe(64)
        ->and($one->equals($otherPort))->toBeFalse()
        ->and($one->equals($otherScope))->toBeFalse()
        ->and($one->equals($unix))->toBeFalse();
});

it('separates TLS trust, peer identity, ALPN, proxy and proxy authentication revisions', function (): void {
    $endpoint = DialEndpoint::parse('tcp://example.test:443');
    $tls = new TlsClientOptions('example.test');
    $profile = new PoolIsolationKey($endpoint, 'tenant', $tls, 'trust-r1', 'h2');
    $same = new PoolIsolationKey($endpoint, 'tenant', $tls, 'trust-r1', 'h2');
    $rotated = new PoolIsolationKey($endpoint, 'tenant', $tls, 'trust-r2', 'h2');
    $h1 = new PoolIsolationKey($endpoint, 'tenant', $tls, 'trust-r1', 'http/1.1');
    $otherPeer = new PoolIsolationKey($endpoint, 'tenant', new TlsClientOptions('other.test'), 'trust-r1', 'h2');
    $proxy = DialEndpoint::parse('tcp://proxy.test:3128');
    $proxied = new PoolIsolationKey($endpoint, 'tenant', $tls, 'trust-r1', 'h2', $proxy, 'proxy-auth-a');
    $otherAuth = new PoolIsolationKey($endpoint, 'tenant', $tls, 'trust-r1', 'h2', $proxy, 'proxy-auth-b');

    expect($profile->equals($same))->toBeTrue()
        ->and($profile->equals($rotated))->toBeFalse()
        ->and($profile->equals($h1))->toBeFalse()
        ->and($profile->equals($otherPeer))->toBeFalse()
        ->and($profile->equals($proxied))->toBeFalse()
        ->and($proxied->equals($otherAuth))->toBeFalse();
});

it('rejects missing security and tenant boundaries rather than using unsafe defaults', function (): void {
    $endpoint = DialEndpoint::parse('tcp://example.test:443');
    $tls = new TlsClientOptions('example.test');
    $proxy = DialEndpoint::parse('tcp://proxy.test:3128');

    expect(fn() => new PoolIsolationKey($endpoint, ''))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new PoolIsolationKey($endpoint, "scope\0bad"))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new PoolIsolationKey($endpoint, 'tenant', $tls))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new PoolIsolationKey($endpoint, 'tenant', tlsPolicyIdentity: 'r1'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new PoolIsolationKey($endpoint, 'tenant', negotiatedAlpn: 'h2'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new PoolIsolationKey($endpoint, 'tenant', $tls, 'r1', 'h3'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new PoolIsolationKey($endpoint, 'tenant', proxy: $proxy))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new PoolIsolationKey($endpoint, 'tenant', proxyPolicyIdentity: 'auth'))->toThrow(InvalidArgumentException::class);
});

it('rejects native TLS pool provenance mismatches even with the same encryption and ALPN', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $connection = new \Infocyph\Runwire\Network\Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    $endpoint = DialEndpoint::parse('tcp://example.test:443');
    $actual = new TlsClientOptions('example.test');
    $same = new PoolIsolationKey($endpoint, 'tenant', new TlsClientOptions('EXAMPLE.test'), 'r1', 'h2');
    $different = new PoolIsolationKey($endpoint, 'tenant', new TlsClientOptions('other.test'), 'r1', 'h2');
    $trust = new TlsClientOptions('example.test', caFile: __FILE__);
    $wrongTrust = new PoolIsolationKey($endpoint, 'tenant', $trust, 'r1', 'h2');
    $wrongPort = new PoolIsolationKey(DialEndpoint::parse('tcp://example.test:8443'), 'tenant', $actual, 'r1', 'h2');
    try {
        \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::registerPolicy($connection, $actual, 443);
        expect($same->acceptsTransport($connection))->toBeTrue()
            ->and($different->acceptsTransport($connection))->toBeFalse()
            ->and($wrongTrust->acceptsTransport($connection))->toBeFalse()
            ->and($wrongPort->acceptsTransport($connection))->toBeFalse();
        expect(fn() => \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::registerPolicy($connection, $actual, 8443))
            ->toThrow(LogicException::class);
        expect(fn() => \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::registerPolicy($connection, $trust))
            ->toThrow(LogicException::class);
        $pool = new \Infocyph\Runwire\Network\IdleConnectionPool($loop);
        try {
            expect($pool->store($wrongTrust, $connection))->toBeFalse()
                ->and($pool->count())->toBe(0)
                ->and($pool->take($same))->toBeNull();
        } finally {
            $pool->close();
        }
    } finally {
        $connection->abort();
        fclose($peer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('retains immutable tenant and route provenance after an idle socket is borrowed', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $connection = new \Infocyph\Runwire\Network\Connection($loop, $socket);
    $first = new \Infocyph\Runwire\Network\IdleConnectionPool($loop);
    $second = new \Infocyph\Runwire\Network\IdleConnectionPool($loop);
    $endpoint = DialEndpoint::parse('tcp://example.test:80');
    $tenant = new PoolIsolationKey($endpoint, 'tenant-a');
    $other = new PoolIsolationKey($endpoint, 'tenant-b');
    $proxy = new PoolIsolationKey($endpoint, 'tenant-a', proxy: DialEndpoint::parse('tcp://proxy.test:3128'), proxyPolicyIdentity: 'revision-1');

    try {
        expect($proxy->acceptsTransport($connection))->toBeFalse()
            ->and($first->store($tenant, $connection))->toBeTrue()
            ->and($first->take($tenant))->toBe($connection)
            ->and($tenant->acceptsTransport($connection))->toBeTrue()
            ->and($other->acceptsTransport($connection))->toBeFalse()
            ->and($proxy->acceptsTransport($connection))->toBeFalse()
            ->and($second->store($tenant, $connection))->toBeTrue()
            ->and($second->take($tenant))->toBe($connection)
            ->and($second->store($other, $connection))->toBeFalse()
            ->and($second->count())->toBe(0)
            ->and($connection->state())->toBe(\Infocyph\Runwire\Network\Enum\ConnectionState::CLOSED);
    } finally {
        $first->close();
        $second->close();
        $connection->abort();
        fclose($peer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('refuses pool admission for a raw negotiated proxy tunnel before origin TLS transfer', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $connection = new \Infocyph\Runwire\Network\Connection($loop, $socket);
    $key = new PoolIsolationKey(DialEndpoint::parse('tcp://example.test:80'), 'tenant-a');
    try {
        \Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers::registerTunnelPort($connection, 80);
        expect($key->acceptsTransport($connection))->toBeFalse();
    } finally {
        $connection->abort();
        fclose($peer);
    }
});
