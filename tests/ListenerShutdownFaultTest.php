<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\DatagramListener;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\UnixListener;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use RuntimeException;

it('closes the native listener despite rejected reactor cancellation', function (string $transport): void {
    $path = sys_get_temp_dir() . '/runwire-retire-' . bin2hex(random_bytes(6)) . '.sock';
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $listener = match ($transport) {
        'tcp' => TcpListener::bind('127.0.0.1:0'),
        'udp' => DatagramListener::bind('127.0.0.1:0'),
        'unix' => UnixListener::bind($path),
        default => throw new RuntimeException('Unexpected listener fixture transport.'),
    };
    $address = $listener instanceof UnixListener ? $path : $listener->address();
    $listener->start($loop, static function (): void {
        throw new RuntimeException('A retired listener must not dispatch.');
    });

    try {
        $reactor->rejectDeleteIn = 1;
        expect($listener->close(...))->toThrow(RuntimeException::class)
            ->and($listener->isClosed())->toBeTrue()
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
        $listener->close();
        $replacement = match ($transport) {
            'tcp' => TcpListener::bind($address),
            'udp' => DatagramListener::bind($address),
            'unix' => UnixListener::bind($path),
            default => throw new RuntimeException('Unexpected listener fixture transport.'),
        };
        $replacement->close();
    } finally {
        $listener->close();
    }
})->with(['tcp', 'udp', 'unix']);

it('preserves master Unix path ownership when worker close is retried', function (): void {
    $path = sys_get_temp_dir() . '/runwire-retire-' . bin2hex(random_bytes(6)) . '.sock';
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $listener = UnixListener::bind($path);
    $listener->start($loop, static function (): void {});

    try {
        $reactor->rejectDeleteIn = 1;
        expect(fn() => $listener->close(false))->toThrow(RuntimeException::class);
        $listener->close(true);
        clearstatcache(true, $path);
        expect(file_exists($path))->toBeTrue()
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $listener->close(false);
        if (file_exists($path)) {
            unlink($path);
        }
    }
});
