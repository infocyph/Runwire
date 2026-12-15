<?php

declare(strict_types=1);

use Infocyph\Runwire\Exception\ListenerException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\UnixListener;
use Infocyph\Runwire\Network\UnixListenerOptions;

it('accepts Unix-domain stream connections and removes its owned socket path', function (): void {
    $path = sys_get_temp_dir() . '/runwire-' . bin2hex(random_bytes(6)) . '.sock';
    $listener = UnixListener::bind($path);
    $loop = new SelectLoop();

    $listener->start($loop, static function (Connection $connection) use ($loop): void {
        $connection->onData(static function (Connection $connection) use ($loop): void {
            $connection->write('echo:' . $connection->read());
            $connection->closeGracefully();
            $loop->delay(0.02, static fn () => $loop->stop());
        });
    });

    $client = stream_socket_client('unix://' . $path, $errno, $error, 1.0);
    if (!is_resource($client)) {
        $listener->close();
        throw new RuntimeException(sprintf('Unable to create Unix client: %s (%d).', $error, $errno));
    }
    fwrite($client, 'ok');
    $loop->delay(0.5, static fn () => $loop->stop());
    $loop->run();
    stream_set_timeout($client, 1);
    $reply = fread($client, 7);
    fclose($client);
    $listener->close();

    expect($reply)->toBe('echo:ok')->and(file_exists($path))->toBeFalse();
});

it('never removes an ordinary file when stale-socket cleanup is requested', function (): void {
    $path = sys_get_temp_dir() . '/runwire-' . bin2hex(random_bytes(6)) . '.sock';
    file_put_contents($path, 'keep');

    try {
        expect(fn () => UnixListener::bind(
            $path,
            new UnixListenerOptions(removeStaleSocket: true),
        ))->toThrow(ListenerException::class);
        expect(file_get_contents($path))->toBe('keep');
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
});


it('refuses to replace a live Unix-domain socket when stale cleanup is enabled', function (): void {
    $path = sys_get_temp_dir() . '/runwire-' . bin2hex(random_bytes(6)) . '.sock';
    $owner = UnixListener::bind($path);

    try {
        expect(fn () => UnixListener::bind(
            $path,
            new UnixListenerOptions(removeStaleSocket: true),
        ))->toThrow(ListenerException::class, 'Refusing to replace live Unix socket path');

        expect(file_exists($path))->toBeTrue();
    } finally {
        $owner->close();
    }
});

it('preserves a replacement endpoint and rejects symlink stale cleanup', function (): void {
    $path = sys_get_temp_dir() . '/runwire-' . bin2hex(random_bytes(6)) . '.sock';
    $moved = $path . '.old';
    $listener = UnixListener::bind($path);

    try {
        expect(rename($path, $moved))->toBeTrue()
            ->and(symlink($moved, $path))->toBeTrue();
        expect(fn() => UnixListener::bind($path, new UnixListenerOptions(removeStaleSocket: true)))
            ->toThrow(ListenerException::class);
        $listener->close();
        expect(is_link($path))->toBeTrue()
            ->and(file_exists($moved))->toBeTrue();
    } finally {
        $listener->close();
        if (is_link($path)) {
            unlink($path);
        }
        if (file_exists($moved)) {
            unlink($moved);
        }
    }
});

it('restores caller umask and safely reclaims an unchanged refused socket', function (): void {
    $path = sys_get_temp_dir() . '/runwire-' . bin2hex(random_bytes(6)) . '.sock';
    $mask = umask(0);
    $listener = null;

    try {
        $listener = UnixListener::bind($path, new UnixListenerOptions(permissions: 0600));
        clearstatcache(true, $path);
        $permissions = fileperms($path);
        \PHPUnit\Framework\Assert::assertIsInt($permissions);
        expect(umask())->toBe(0)
            ->and($permissions & 0777)->toBe(0600);
        $listener->close(false);
        $listener = UnixListener::bind($path, new UnixListenerOptions(removeStaleSocket: true, permissions: 0600));
        expect(umask())->toBe(0)
            ->and(file_exists($path))->toBeTrue();
    } finally {
        umask($mask);
        $listener?->close();
        if (file_exists($path)) {
            unlink($path);
        }
    }
});

it('charges accepted Unix connection queues to the same configured worker budget', function (): void {
    $path = sys_get_temp_dir() . '/runwire-' . bin2hex(random_bytes(6)) . '.sock';
    $listener = UnixListener::bind($path);
    $loop = new SelectLoop();
    $budget = new \Infocyph\Runwire\Network\Internal\ByteBudget(1_024);
    $listener->setBufferBudget($budget);
    $connections = [];
    $listener->start($loop, static function (Connection $connection) use (&$connections): void {
        $connections[] = $connection;
    });
    $clients = [];

    try {
        for ($i = 0; $i < 2; ++$i) {
            $client = stream_socket_client('unix://' . $path, $errno, $error, 1.0);
            \PHPUnit\Framework\Assert::assertIsResource($client);
            $clients[] = $client;
            fwrite($client, str_repeat('x', 256));
        }
        $loop->delay(0.05, $loop->stop(...));
        $loop->run();
        expect($connections)->toHaveCount(2)
            ->and($budget->used())->toBe(512);
        foreach ($connections as $connection) {
            expect($connection->bufferBudget())->toBe($budget)
                ->and($connection->read())->toBe(str_repeat('x', 256));
        }
        expect($budget->used())->toBe(0);
        expect(fn() => $listener->setBufferBudget($budget))->toThrow(LogicException::class);
    } finally {
        $listener->abortConnections();
        $listener->close();
        foreach ($clients as $client) {
            fclose($client);
        }
    }
    expect($budget->used())->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0);
});
