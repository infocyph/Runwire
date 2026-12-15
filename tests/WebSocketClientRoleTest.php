<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use Infocyph\Runwire\WebSocket\Internal\WebSocketFrameParser;
use Infocyph\Runwire\WebSocket\Internal\WebSocketWireCodec;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use RuntimeException;


it('reuses one session lifecycle with correct masking when a verified client role is adopted', function (): void {
    runwireOwnedWebSocketClientRoleTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedWebSocketClientRoleTestCase01(): void
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    expect($pair)->toHaveCount(2);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);

    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket, new ConnectionLimits());
    $session = new WebSocketSession(
        $loop,
        $connection,
        new WebSocketOptions(heartbeatIntervalSeconds: 1.0, idleTimeoutSeconds: 2.0),
        clientMode: true,
    );
    $received = [];
    $wire = '';
    $session->onMessage(static function (WebSocketSession $owner, $message) use (&$received, $session): void {
        \PHPUnit\Framework\Assert::assertSame($session, $owner);
        $received[] = $message->data;
    });
    $watcher = $loop->onReadable($peer, static function ($stream) use (&$wire): void {
        $next = fread($stream, 4_096);
        if (is_string($next)) {
            $wire .= $next;
        }
    });
    $stop = $loop->delay(0.07, static function () use ($loop): void {
        $loop->stop();
    });

    try {
        expect($session->sendText('client-hello')->accepted())->toBeTrue();
        fwrite($peer, WebSocketWireCodec::frame(0x1, 'server-hello'));
        $loop->run();

        $parser = new WebSocketFrameParser(new WebSocketOptions());
        $parser->append($wire);
        $frames = $parser->parse(1);
        expect($received)->toBe(['server-hello'])
            ->and($frames)->toHaveCount(1)
            ->and($frames[0]->payload)->toBe('client-hello');
    } finally {
        $loop->cancel($watcher);
        $loop->cancel($stop);
        $connection->abort();
        fclose($peer);
    }
}

it('aborts a WebSocket close handshake when its deadline cannot be registered', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $connection = new Connection($loop, $socket);
    $session = new WebSocketSession($loop, $connection);
    try {
        $reactor->rejectNextAfter = true;
        expect(fn() => $session->close())->toThrow(RuntimeException::class, 'Injected host timer rejection.');
        expect($session->isClosed())->toBeTrue()
            ->and($connection->state())->toBe(ConnectionState::CLOSED)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});

it('keeps client streaming fragments masked and prevents invalid interleaving', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket);
    $session = new WebSocketSession($loop, $connection, clientMode: true);

    try {
        expect($session->sendMessageFragment('first', true, false)->accepted())->toBeTrue();
        expect(fn() => $session->sendText('interleaved'))->toThrow(\LogicException::class);
        expect(fn() => $session->sendMessageFragment('wrong', false, true))->toThrow(\LogicException::class);
        expect($session->sendMessageFragment('last', true, true)->accepted())->toBeTrue();
        expect($session->sendMessageFragment('', false, true)->accepted())->toBeTrue();
        $wire = stream_get_contents($peer);
        \PHPUnit\Framework\Assert::assertIsString($wire);
        $parser = new WebSocketFrameParser(new WebSocketOptions());
        $parser->append($wire);
        $frames = $parser->parse(3);
        expect($frames)->toHaveCount(3)
            ->and([$frames[0]->opcode, $frames[0]->fin, $frames[0]->payload])->toBe([0x2, false, 'first'])
            ->and([$frames[1]->opcode, $frames[1]->fin, $frames[1]->payload])->toBe([0x0, true, 'last'])
            ->and([$frames[2]->opcode, $frames[2]->fin, $frames[2]->payload])->toBe([0x1, true, '']);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});
