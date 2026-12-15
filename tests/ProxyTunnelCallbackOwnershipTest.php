<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionFactory;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackOwnership;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\Network\Proxy\HttpConnectHandshake;
use Infocyph\Runwire\Network\Proxy\HttpConnectTunnel;
use Infocyph\Runwire\Network\Proxy\Socks5Handshake;
use Infocyph\Runwire\Network\Proxy\Socks5Tunnel;
use LogicException;
use stdClass;
use Throwable;

it('exposes an owner-specific callback query without revealing or changing other owners', function (): void {
    runwireOwnedProxyTunnelCallbackOwnershipTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedProxyTunnelCallbackOwnershipTestCase01(): void
{
    $ownership = new ConnectionCallbackOwnership();
    $first = new stdClass();
    $other = new stdClass();
    expect($ownership->ownedBy($first))->toBeFalse();
    $ownership->claim($first, false, false);
    expect($ownership->ownedBy($first))->toBeTrue()
        ->and($ownership->ownedBy($other))->toBeFalse()
        ->and(fn() => $ownership->release($other))->toThrow(LogicException::class);
    $ownership->release($first);
    expect($ownership->unclaimed())->toBeTrue();
}

it('never releases or aborts another owner when either proxy cannot claim callbacks', function (): void {
    runwireOwnedProxyTunnelCallbackOwnershipTestCase02();
});

/**
 * @throws \Throwable
 */
function runwireOwnedProxyTunnelCallbackOwnershipTestCase02(): void
{
    foreach (['http', 'socks5'] as $protocol) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        \PHPUnit\Framework\Assert::assertIsArray($pair);
        \PHPUnit\Framework\Assert::assertCount(2, $pair);
        [$stream, $peer] = $pair;
        $loop = new SelectLoop();
        $connection = ConnectionFactory::accepted($loop, $stream);
        $owner = new stdClass();
        $acceptedBytes = '';
        $result = [];
        $onData = static function (Connection $existing) use (&$acceptedBytes, $loop): void {
            $acceptedBytes .= $existing->read();
            $loop->stop();
        };
        $onDrain = static function (Connection $existing): void {
            expect($existing->state())->not->toBe(ConnectionState::CLOSED);
        };
        $connection->claimCallbacks($owner, $onData, $onDrain, $onDrain);
        try {
            $completed = static function (?Connection $ready, ?Throwable $error) use (&$result): void {
                $result[] = [$ready, $error];
            };
            $tunnel = $protocol === 'http'
                ? new HttpConnectTunnel(
                    $loop, $connection, new HttpConnectHandshake(), 'example.com', 443, $completed,
                )
                : new Socks5Tunnel(
                    $loop, $connection, new Socks5Handshake(), '127.0.0.1', 443, $completed,
                );
            $tunnel->start();
            expect($result)->toHaveCount(1)
                ->and($result[0][0])->toBeNull()
                ->and($result[0][1])->toBeInstanceOf(LogicException::class)
                ->and($connection->callbacksOwnedBy($owner))->toBeTrue()
                ->and($connection->callbacksOwnedBy($tunnel))->toBeFalse()
                ->and($connection->state())->not->toBe(ConnectionState::CLOSED)
                ->and($tunnel->cancel())->toBeFalse();
            fwrite($peer, 'original-owner-continues');
            $watchdog = $loop->delay(0.25, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();
            $loop->cancel($watchdog);
            expect($acceptedBytes)->toBe('original-owner-continues')
                ->and($connection->callbacksOwnedBy($owner))->toBeTrue();
        } finally {
            if ($connection->callbacksOwnedBy($owner)) {
                $connection->releaseCallbacks($owner);
            }
            $connection->abort();
            fclose($peer);
        }
        expect($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    }
}


it('preserves an existing unclaimed direct data callback when proxy tunnel claim is refused', function (): void {
    runwireOwnedProxyTunnelCallbackOwnershipTestCase03();
});

/**
 * @throws \Throwable
 */
function runwireOwnedProxyTunnelCallbackOwnershipTestCase03(): void
{
    foreach (['http', 'socks5'] as $protocol) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        \PHPUnit\Framework\Assert::assertIsArray($pair);
        \PHPUnit\Framework\Assert::assertCount(2, $pair);
        [$stream, $peer] = $pair;
        $loop = new SelectLoop();
        $connection = ConnectionFactory::accepted($loop, $stream);
        $observed = '';
        $outcomes = [];
        $connection->onData(static function (Connection $existing) use (&$observed, $loop): void {
            $observed .= $existing->read();
            $loop->stop();
        });
        try {
            $done = static function (?Connection $ready, ?Throwable $error) use (&$outcomes): void {
                $outcomes[] = [$ready, $error];
            };
            $tunnel = $protocol === 'http'
                ? new HttpConnectTunnel($loop, $connection, new HttpConnectHandshake(), 'origin.example', 443, $done)
                : new Socks5Tunnel($loop, $connection, new Socks5Handshake(), '127.0.0.1', 443, $done);
            $tunnel->start();
            expect($outcomes)->toHaveCount(1)
                ->and($outcomes[0][0])->toBeNull()
                ->and($outcomes[0][1])->toBeInstanceOf(LogicException::class)
                ->and($connection->callbacksOwnedBy($tunnel))->toBeFalse()
                ->and($connection->state())->not->toBe(ConnectionState::CLOSED);
            fwrite($peer, 'direct-callback-still-active');
            $watchdog = $loop->delay(0.2, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();
            $loop->cancel($watchdog);
            expect($observed)->toBe('direct-callback-still-active');
        } finally {
            $connection->abort();
            fclose($peer);
        }
        expect($loop->diagnostics()->readWatchers)->toBe(0);
    }
}


it('releases a callback owner and allows a later owner without preserving stale identities', function (): void {
    runwireOwnedProxyTunnelCallbackOwnershipTestCase04();
});

/**
 * @throws \Throwable
 */
function runwireOwnedProxyTunnelCallbackOwnershipTestCase04(): void
{
    $ownership = new ConnectionCallbackOwnership();
    $first = new stdClass();
    $second = new stdClass();
    $ownership->claim($first, false, false);
    expect($ownership->ownedBy($first))->toBeTrue()
        ->and($ownership->ownedBy($second))->toBeFalse();
    $ownership->release($first);
    expect($ownership->unclaimed())->toBeTrue();
    $ownership->handoff($second, false);
    expect($ownership->ownedBy($second))->toBeTrue()
        ->and($ownership->ownedBy($first))->toBeFalse();
    $ownership->release($second);
    expect($ownership->unclaimed())->toBeTrue();
}

it('refuses another negotiation on an already established proxy tunnel without sending bytes', function (bool $http): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$stream, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = ConnectionFactory::accepted($loop, $stream);
    $calls = 0;
    $complete = static function () use (&$calls): void {
        ++$calls;
    };
    $tunnel = $http
        ? new HttpConnectTunnel($loop, $connection, new HttpConnectHandshake(), 'example.com', 8443, $complete)
        : new Socks5Tunnel($loop, $connection, new Socks5Handshake(), '127.0.0.1', 8443, $complete);

    try {
        VerifiedOutboundTlsPeers::registerTunnelPort($connection, 443);
        expect($tunnel->start(...))->toThrow(LogicException::class, 'already transferred')
            ->and($calls)->toBe(0)
            ->and(VerifiedOutboundTlsPeers::tunnelPort($connection))->toBe(443)
            ->and($connection->callbacksOwnedBy($tunnel))->toBeFalse()
            ->and($connection->state())->not->toBe(ConnectionState::CLOSED);
        expect(fn() => VerifiedOutboundTlsPeers::registerTunnelPort($connection, 8443))->toThrow(LogicException::class);
        stream_set_blocking($peer, false);
        expect(fread($peer, 1))->toBe('');
    } finally {
        $connection->abort();
        fclose($peer);
    }
})->with([true, false]);
