<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\WebSocket\Internal\WebSocketFrameParser;
use Infocyph\Runwire\WebSocket\Internal\WebSocketWireCodec;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use PHPUnit\Framework\Assert;

it('preserves complete UTF-8 codepoints split at every byte boundary in either masking role', function (bool $clientMode): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $budget = new ByteBudget(4_096);
    $connection = new Connection($loop, $socket, bufferBudget: $budget);
    $session = new WebSocketSession($loop, $connection, clientMode: $clientMode);
    $messages = [];
    $session->onMessage(static function (WebSocketSession $owner, WebSocketMessage $message) use (&$messages): void {
        expect($owner->isClosed())->toBeFalse();
        $messages[] = $message->data;
    });
    $expected = [];
    $wire = '';
    foreach (["\xC2\xA2", "\xE2\x82\xAC", "\xF0\x9F\x98\x80"] as $text) {
        for ($split = 1; $split < strlen($text); ++$split) {
            $wire .= runwireUtf8RoleFrame($clientMode, 0x1, substr($text, 0, $split), false)
                . runwireUtf8RoleFrame($clientMode, 0x9, 'ping', true)
                . runwireUtf8RoleFrame($clientMode, 0x0, substr($text, $split), true);
            $expected[] = $text;
        }
    }
    try {
        expect(fwrite($peer, $wire))->toBe(strlen($wire));
        $stop = $loop->delay(0.05, static fn() => $loop->stop());
        $loop->run();
        $loop->cancel($stop);
        expect($messages)->toBe($expected);
        stream_set_blocking($peer, false);
        $response = stream_get_contents($peer);
        Assert::assertIsString($response);
        $parser = new WebSocketFrameParser(new WebSocketOptions(), expectMasked: $clientMode);
        $parser->append($response);
        $pongs = $parser->parse(16);
        expect($pongs)->toHaveCount(count($expected));
        foreach ($pongs as $pong) {
            expect($pong->opcode)->toBe(0xA)->and($pong->payload)->toBe('ping');
        }
    } finally {
        $connection->abort();
        fclose($peer);
    }
    expect($budget->used())->toBe(0)->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([false, true]);

it('rejects invalid fragmented text and releases retained bytes without delivering later messages', function (bool $clientMode, string $first, string $last): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $budget = new ByteBudget(4_096);
    $connection = new Connection($loop, $socket, bufferBudget: $budget);
    $session = new WebSocketSession($loop, $connection, clientMode: $clientMode);
    $messages = 0;
    $session->onMessage(static function () use (&$messages): void {
        ++$messages;
    });
    try {
        $wire = runwireUtf8RoleFrame($clientMode, 0x1, $first, false)
            . runwireUtf8RoleFrame($clientMode, 0x0, $last, true)
            . runwireUtf8RoleFrame($clientMode, 0x1, 'not delivered', true);
        fwrite($peer, $wire);
        $stop = $loop->delay(0.05, static fn() => $loop->stop());
        $loop->run();
        $loop->cancel($stop);
        stream_set_blocking($peer, false);
        $response = stream_get_contents($peer);
        Assert::assertIsString($response);
        $parser = new WebSocketFrameParser(new WebSocketOptions(), expectMasked: $clientMode);
        $parser->append($response);
        $frames = $parser->parse(2);
        expect($messages)->toBe(0)
            ->and($session->isClosing())->toBeTrue()
            ->and($frames)->toHaveCount(1)
            ->and($frames[0]->opcode)->toBe(0x8)
            ->and(substr($frames[0]->payload, 0, 2))->toBe(pack('n', 1007))
            ->and($budget->used())->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
})->with([false, true])->with([
    ["\xC0", "\xAF"],
    ["\xED", "\xA0\x80"],
    ["\xF4\x90", "\x80\x80"],
    ["\xF0\x9F", "\x98"],
    ["\xE2", 'x'],
]);

/**
 * Encode a fixture frame in the peer's masking direction.
 * @throws \InvalidArgumentException
 */
function runwireUtf8RoleFrame(bool $clientMode, int $opcode, string $payload, bool $fin): string
{
    if ($opcode < 0 || $opcode > 15 || strlen($payload) > 125) {
        throw new \InvalidArgumentException('UTF-8 fixture requires a short WebSocket frame.');
    }

    return $clientMode
        ? chr(($fin ? 0x80 : 0) | $opcode) . chr(strlen($payload)) . $payload
        : WebSocketWireCodec::clientFrame($opcode, $payload, $fin);
}
