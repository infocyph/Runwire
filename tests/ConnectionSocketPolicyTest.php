<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;


require_once __DIR__ . '/Support/SocketFixture.php';

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\ConnectionFactory;
use Infocyph\Runwire\Network\Enum\DialAttemptPhase;
use Infocyph\Runwire\Network\Internal\DialAttemptLifecycle;
use RuntimeException;


it('applies explicit TCP_NODELAY consistently for adopted and dialed TCP streams', function (): void {
    foreach ([true, false] as $policy) {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
        if (!is_resource($listener)) {
            throw \Infocyph\Runwire\Tests\Support\socketFailure($message, 'TCP fixture could not connect.');
        }
        $address = stream_socket_get_name($listener, false);
        if (!is_string($address)) {
            fclose($listener);
            throw new RuntimeException('Missing TCP listener address.');
        }
        $outbound = stream_socket_client('tcp://' . $address, $errno, $message, 1.0);
        if (!is_resource($outbound)) {
            fclose($listener);
            throw \Infocyph\Runwire\Tests\Support\socketFailure($message, 'TCP fixture could not connect.');
        }
        $incoming = stream_socket_accept($listener, 1.0);
        if (!is_resource($incoming)) {
            fclose($outbound);
            fclose($listener);
            throw new RuntimeException('TCP peer did not accept.');
        }

        $supported = function_exists('socket_import_stream')
            && function_exists('socket_get_option')
            && defined('TCP_NODELAY') && defined('SOL_TCP');
        $loop = new SelectLoop();
        $attempt = new DialAttemptLifecycle();
        $attempt->transition(DialAttemptPhase::CONNECTING);
        $attempt->transition(DialAttemptPhase::READY);
        if (!$supported) {
            expect(fn() => ConnectionFactory::dialed(
                $attempt,
                $loop,
                $outbound,
                tcpTransport: true,
                tcpNoDelayOverride: $policy,
            ))->toThrow(RuntimeException::class);
            expect($attempt->phase())->toBe(DialAttemptPhase::FAILED);
            expect(get_resource_type($outbound))->toBe('Unknown');
            fclose($incoming);
        } else {
            $dialed = ConnectionFactory::dialed(
                $attempt,
                $loop,
                $outbound,
                tcpTransport: true,
                tcpNoDelayOverride: $policy,
            );
            $accepted = ConnectionFactory::accepted(
                $loop,
                $incoming,
                tcpTransport: true,
                tcpNoDelayOverride: !$policy,
            );
            $dialedSocket = socket_import_stream($outbound);
            $acceptedSocket = socket_import_stream($incoming);
            if (!$dialedSocket instanceof \Socket || !$acceptedSocket instanceof \Socket) {
                $dialed->abort();
                $accepted->abort();
                throw new RuntimeException('Unable to inspect adopted TCP sockets.');
            }
            expect(socket_get_option($dialedSocket, SOL_TCP, TCP_NODELAY))->toBe((int) $policy)
                ->and(socket_get_option($acceptedSocket, SOL_TCP, TCP_NODELAY))->toBe((int) !$policy);

            $dialed->applyTcpNoDelayDefault(!$policy);
            $accepted->applyTcpNoDelayDefault($policy);
            expect(socket_get_option($dialedSocket, SOL_TCP, TCP_NODELAY))->toBe((int) $policy)
                ->and(socket_get_option($acceptedSocket, SOL_TCP, TCP_NODELAY))->toBe((int) !$policy);
            $dialed->abort();
            $accepted->abort();
        }
        fclose($listener);
        expect($loop->diagnostics()->readWatchers)->toBe(0);
    }
});

it('does not treat Unix-domain streams as TCP sockets for optional tuning', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if (!is_array($pair) || !isset($pair[0], $pair[1])) {
        throw new RuntimeException('Unable to establish Unix socket pair.');
    }
    [$stream, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = ConnectionFactory::accepted(
        $loop,
        $stream,
        tcpTransport: false,
        tcpNoDelayOverride: true,
    );
    $connection->applyTcpNoDelayDefault(true);
    expect(fn() => $connection->configureTcpKeepalive(true))->toThrow(\LogicException::class);
    $connection->abort();
    fclose($peer);
    expect($loop->diagnostics()->readWatchers)->toBe(0);
});

it('verifies explicit native TCP keepalive without changing no-delay or application deadlines', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
    \PHPUnit\Framework\Assert::assertIsResource($listener);
    $address = stream_socket_get_name($listener, false);
    \PHPUnit\Framework\Assert::assertIsString($address);
    $peer = stream_socket_client('tcp://' . $address, $errno, $message, 1.0);
    \PHPUnit\Framework\Assert::assertIsResource($peer);
    $stream = stream_socket_accept($listener, 1.0);
    \PHPUnit\Framework\Assert::assertIsResource($stream);
    $loop = new SelectLoop();
    $connection = ConnectionFactory::accepted($loop, $stream, tcpTransport: true);

    try {
        if (!\Infocyph\Runwire\Network\SocketCapabilityProbe::supportsTcpKeepalive()) {
            expect(fn() => $connection->configureTcpKeepalive(true))->toThrow(RuntimeException::class);

            return;
        }
        $socket = socket_import_stream($stream);
        \PHPUnit\Framework\Assert::assertInstanceOf(\Socket::class, $socket);
        $noDelay = socket_get_option($socket, SOL_TCP, TCP_NODELAY);
        $connection->configureTcpKeepalive(true);
        expect(socket_get_option($socket, SOL_SOCKET, SO_KEEPALIVE))->toBe(1)
            ->and(socket_get_option($socket, SOL_TCP, TCP_NODELAY))->toBe($noDelay);
        $connection->configureTcpKeepalive(false);
        expect(socket_get_option($socket, SOL_SOCKET, SO_KEEPALIVE))->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
        fclose($listener);
    }
    expect(fn() => $connection->configureTcpKeepalive(true))->toThrow(\LogicException::class);
    expect($loop->diagnostics()->readWatchers)->toBe(0);
});

it('probes native no-delay on an isolated TCP socket without changing existing streams', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
    \PHPUnit\Framework\Assert::assertIsResource($listener);
    $address = stream_socket_get_name($listener, false);
    \PHPUnit\Framework\Assert::assertIsString($address);
    $peer = stream_socket_client('tcp://' . $address, $errno, $message, 1.0);
    \PHPUnit\Framework\Assert::assertIsResource($peer);
    $stream = stream_socket_accept($listener, 1.0);
    \PHPUnit\Framework\Assert::assertIsResource($stream);

    try {
        $socket = socket_import_stream($stream);
        \PHPUnit\Framework\Assert::assertInstanceOf(\Socket::class, $socket);
        $before = socket_get_option($socket, SOL_TCP, TCP_NODELAY);
        expect(\Infocyph\Runwire\Network\SocketCapabilityProbe::supportsTcpNoDelay())->toBeTrue()
            ->and(socket_get_option($socket, SOL_TCP, TCP_NODELAY))->toBe($before);
        $connection = ConnectionFactory::accepted(new SelectLoop(), $stream, tcpTransport: true, tcpNoDelayOverride: false);
        try {
            expect(socket_get_option($socket, SOL_TCP, TCP_NODELAY))->toBe(0);
            $connection->applyTcpNoDelayDefault(true);
            expect(socket_get_option($socket, SOL_TCP, TCP_NODELAY))->toBe(0);
        } finally {
            $connection->abort();
        }
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        fclose($peer);
        fclose($listener);
    }
});
