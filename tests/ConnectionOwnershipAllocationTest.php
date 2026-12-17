<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use LogicException;
use ReflectionProperty;
use stdClass;

it('allocates exclusive callback state only for adapters and retains exact ownership through reuse', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    if ($pair === false) {
        throw new \RuntimeException('Socket pair unavailable.');
    }
    [$stream, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $stream);
    $owner = new stdClass();
    $other = new stdClass();
    $property = new ReflectionProperty(Connection::class, 'callbackOwnership');
    $callback = static function (): void {};
    try {
        expect($property->getValue($connection))->toBeNull()
            ->and($connection->callbacksOwnedBy($owner))->toBeFalse();
        expect(fn() => $connection->releaseCallbacks($owner))->toThrow(LogicException::class);
        $connection->claimCallbacks($owner, $callback, $callback, $callback);
        $state = $property->getValue($connection);
        expect($state)->not->toBeNull()
            ->and($connection->callbacksOwnedBy($owner))->toBeTrue();
        expect(fn() => $connection->releaseCallbacks($other))->toThrow(LogicException::class);
        $connection->releaseCallbacks($owner);
        expect($connection->callbacksOwnedBy($owner))->toBeFalse();
        $connection->handoffCallbacks($other, $callback, $callback, $callback);
        expect($property->getValue($connection))->toBe($state)
            ->and($connection->callbacksOwnedBy($other))->toBeTrue();
        $connection->releaseCallbacks($other);
    } finally {
        $connection->abort();
        fclose($peer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
});
