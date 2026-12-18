<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Filesystem\ScopedFiles;
use Infocyph\Runwire\Coroutine\Filesystem\ScopedFileTransfer;
use Infocyph\Runwire\Coroutine\Network\AsyncConnection;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Filesystem\AsyncFileSystem;
use Infocyph\Runwire\Filesystem\Enum\FileAccessMode;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;
use InvalidArgumentException;


it('sends a 128 KiB binary file to a real socket with hash parity and worker cleanup', function (bool $persistent): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-transfer-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    $payload = str_repeat("A\0\xfeB", 32_768);
    file_put_contents($path, $payload);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    stream_set_blocking($peer, false);

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $connection = new Connection($loop, $stream, new ConnectionLimits(
        sendLowWatermarkBytes: 4_096,
        sendHighWatermarkBytes: 8_192,
        maxSendBufferBytes: 16_384,
        maxWriteBytesPerTick: 4_096,
    ));
    $wire = '';
    $watcher = $loop->onReadable($peer, static function ($socket) use (&$wire): void {
        while (($chunk = fread($socket, 65_536)) !== false && $chunk !== '') {
            $wire .= $chunk;
        }
    });
    try {
        $runtime = new CoroutineRuntime($loop);
        $sent = $runtime->run(static function (CoroutineScope $scope) use ($connection, $executor, $path, $loop, $watcher, $persistent): int {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $network = new AsyncConnection($connection, $scope);
            $streamer = new ScopedFileTransfer($files, $network);
            expect(static fn() => $streamer->send($path, 2, offset: PHP_INT_MAX))
                ->toThrow(InvalidArgumentException::class);
            if ($persistent) {
                $handle = $files->open($path, FileAccessMode::READ);
                $bytes = $streamer->sendFromHandle($handle, 131_072, chunkBytes: 4_096);
                $handle->close();
            } else {
                $bytes = $streamer->send($path, 131_072, chunkBytes: 4_096);
            }
            $network->close();
            $loop->cancel($watcher);

            return $bytes;
        });
        while (($chunk = fread($peer, 65_536)) !== false && $chunk !== '') {
            $wire .= $chunk;
        }
        expect($sent)->toBe(strlen($payload))
            ->and(hash('sha256', $wire))->toBe(hash('sha256', $payload))
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $loop->cancel($watcher);
        $executor->close();
        $connection->abort();
        fclose($peer);
        unlink($path);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
})->with(['path' => false, 'persistent descriptor' => true]);

it('receives real binary socket frames directly through scoped offset file writes', function (bool $persistent): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-recv-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    $payload = str_repeat("a\0\xffB", 4_096);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    stream_set_blocking($peer, false);
    fwrite($peer, $payload);
    stream_socket_shutdown($peer, STREAM_SHUT_WR);

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $connection = new Connection($loop, $stream);
    try {
        $runtime = new CoroutineRuntime($loop);
        $bytes = $runtime->run(static function (CoroutineScope $scope) use ($connection, $executor, $path, $persistent): int {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $network = new AsyncConnection($connection, $scope);

            $transfer = new ScopedFileTransfer($files, $network);
            if (!$persistent) {
                return $transfer->receive($path, 20_000, chunkBytes: 2_048);
            }
            $handle = $files->open($path, FileAccessMode::WRITE);
            $bytes = $transfer->receiveToHandle($handle, 20_000, chunkBytes: 2_048);
            $handle->close();

            return $bytes;
        });
        expect($bytes)->toBe(strlen($payload))
            ->and(hash_file('sha256', $path))->toBe(hash('sha256', $payload))
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        $connection->abort();
        fclose($peer);
        unlink($path);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
})->with(['path' => false, 'persistent descriptor' => true]);

it('holds disk reads behind a deliberately stalled socket and remains timer-responsive', function (int $sendBudget): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-pressure-file-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    $payload = str_repeat("p\0q\xee", 524_288);
    file_put_contents($path, $payload);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    stream_set_blocking($peer, false);

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $connection = new Connection($loop, $stream, new ConnectionLimits(
        sendLowWatermarkBytes: 4_096,
        sendHighWatermarkBytes: 8_192,
        maxSendBufferBytes: $sendBudget,
        maxWriteBytesPerTick: 4_096,
    ));
    $wire = '';
    $watcher = null;
    $ticks = 0;
    $heartbeat = $loop->repeat(0.004, static function () use (&$ticks): void {
        ++$ticks;
    });
    $readerStart = $loop->repeat(0.004, static function (int $id) use ($loop, $peer, $connection, &$ticks, &$wire, &$watcher): void {
        if ($ticks < 4 || !$connection->isWritePressured()) {
            return;
        }
        $loop->cancel($id);
        $watcher = $loop->onReadable($peer, static function ($socket) use (&$wire): void {
            while (($chunk = fread($socket, 65_536)) !== false && $chunk !== '') {
                $wire .= $chunk;
            }
        });
    });

    try {
        $runtime = new CoroutineRuntime($loop);
        $sent = $runtime->run(static function (CoroutineScope $scope) use ($connection, $executor, $path, $loop, $heartbeat, $readerStart, &$watcher): int {
            $scope->registerShutdown(static function () use ($executor, $loop, $heartbeat, $readerStart, &$watcher): void {
                $loop->cancel($heartbeat);
                $loop->cancel($readerStart);
                if (is_int($watcher)) {
                    $loop->cancel($watcher);
                }
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $network = new AsyncConnection($connection, $scope);
            $streamer = new ScopedFileTransfer($files, $network);
            $total = $streamer->send($path, 2_097_152, chunkBytes: 16_384);
            $network->close();

            return $total;
        });
        while (($chunk = fread($peer, 65_536)) !== false && $chunk !== '') {
            $wire .= $chunk;
        }
        expect($sent)->toBe(strlen($payload))
            ->and(hash('sha256', $wire))->toBe(hash('sha256', $payload))
            ->and($connection->backpressureEvents())->toBeGreaterThan(0)
            ->and($connection->rejectedWrites())->toBe(0)
            ->and($ticks)->toBeGreaterThan(3)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $loop->cancel($heartbeat);
        $loop->cancel($readerStart);
        if (is_int($watcher)) {
            $loop->cancel($watcher);
        }
        $executor->close();
        $connection->abort();
        fclose($peer);
        unlink($path);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with(['full-size queue' => 16_384, 'queue smaller than a file chunk' => 8_192]);

it('rejects incompatible or closed persistent transfer handles before consuming network data', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-transfer-mode-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, 'original');
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    fwrite($peer, "a\0b");
    stream_socket_shutdown($peer, STREAM_SHUT_WR);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $connection = new Connection($loop, $stream);
    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($connection, $executor, $path): void {
            $scope->registerShutdown($executor->close(...));
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $network = new AsyncConnection($connection, $scope);
            $transfer = new ScopedFileTransfer($files, $network);
            $handle = $files->open($path, FileAccessMode::READ);
            expect(fn() => $transfer->receiveToHandle($handle, 3))->toThrow(\LogicException::class, 'mode forbids');
            $handle->close();
            expect(fn() => $transfer->receiveToHandle($handle, 3))->toThrow(\LogicException::class, 'closed');
            expect($network->receive(3))->toBe("a\0b");
        });
        expect(file_get_contents($path))->toBe('original')
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        $connection->abort();
        fclose($peer);
        unlink($path);
    }
});

it('rejects a retired persistent session before consuming network data and allows fresh work', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-transfer-retired-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, 'original');
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    fwrite($peer, "a\0b");
    stream_socket_shutdown($peer, STREAM_SHUT_WR);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $connection = new Connection($loop, $stream);

    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($connection, $executor, $path): void {
            $scope->registerShutdown($executor->close(...));
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $network = new AsyncConnection($connection, $scope);
            $transfer = new ScopedFileTransfer($files, $network);
            $handle = $files->open($path, FileAccessMode::READ_WRITE);
            $workers = new \ReflectionProperty(ProcessExecutor::class, 'workers')->getValue($executor);
            \PHPUnit\Framework\Assert::assertIsArray($workers);
            $worker = reset($workers);
            \PHPUnit\Framework\Assert::assertIsArray($worker);
            $process = $worker['process'];
            \PHPUnit\Framework\Assert::assertIsResource($process);
            expect(proc_terminate($process, 9))->toBeTrue();
            $deadline = hrtime(true) + 2_000_000_000;
            while ($executor->resourceSnapshot()['workers'] !== 0 && hrtime(true) < $deadline) {
                $scope->sleep(0.01);
            }
            expect($executor->resourceSnapshot()['workers'])->toBe(0)
                ->and(fn() => $transfer->receiveToHandle($handle, 3))->toThrow(\LogicException::class, 'closed or unavailable')
                ->and($network->receive(3))->toBe("a\0b")
                ->and($files->read($path, 8))->toBe('original');
            $handle->close();
        });
        expect(file_get_contents($path))->toBe('original')
            ->and($executor->resourceSnapshot()['retiring'])->toBe(0)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        $connection->abort();
        fclose($peer);
        unlink($path);
    }
});
