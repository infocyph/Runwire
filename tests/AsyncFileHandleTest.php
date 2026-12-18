<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Filesystem\AsyncFileHandle;
use Infocyph\Runwire\Filesystem\AsyncFileHandleInterface;
use Infocyph\Runwire\Filesystem\AsyncFileSystem;
use Infocyph\Runwire\Filesystem\Enum\FileAccessMode;
use Infocyph\Runwire\Loop\SelectLoop;
use LogicException;
use OverflowException;
use PHPUnit\Framework\Assert;
use ReflectionProperty;
use Throwable;

it('pins file operations to one worker despite ordinary work waiting for that worker', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-handle-');
    Assert::assertIsString($path);
    file_put_contents($path, '012345');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor);
    $order = [];

    try {
        expect($executor->diagnostics()['workers'])->toBe(0);
        $files->open($path, FileAccessMode::READ_WRITE, static function (?AsyncFileHandleInterface $handle, ?Throwable $error) use ($files, $path, &$order): void {
            expect($error)->toBeNull();
            Assert::assertInstanceOf(AsyncFileHandle::class, $handle);
            expect($handle->mode())->toBe(FileAccessMode::READ_WRITE);
            expect(fn() => $files->open($path, FileAccessMode::READ, static function (): void {}))
                ->toThrow(OverflowException::class, 'session capacity');
            $files->read($path, 6, static function (string $bytes, ?Throwable $failure) use (&$order): void {
                expect($failure)->toBeNull()->and($bytes)->toBe("01a\0b5");
                $order[] = 'ordinary';
            });
            $handle->write("a\0b", static function (int $written, ?Throwable $failure) use ($handle, &$order): void {
                expect($failure)->toBeNull()->and($written)->toBe(3);
                $order[] = 'write';
                $handle->read(6, static function (string $bytes, ?Throwable $failure) use ($handle, &$order): void {
                    expect($failure)->toBeNull()->and($bytes)->toBe("01a\0b5");
                    $order[] = 'read';
                    $handle->stat(static function (array $metadata, ?Throwable $failure) use ($handle, &$order): void {
                        expect($failure)->toBeNull()->and($metadata['size'])->toBe(6);
                        $order[] = 'stat';
                        $handle->flush(static function (bool $synced, ?Throwable $failure) use ($handle, &$order): void {
                            expect($failure)->toBeNull()->and($synced)->toBeTrue();
                            $order[] = 'sync';
                            $handle->close();
                            $handle->close();
                        }, durable: true);
                    });
                });
            }, offset: 2);
            expect(fn() => $handle->read(1, static function (): void {}))
                ->toThrow(LogicException::class, 'one pending operation');
        });
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        expect($order)->toBe(['write', 'read', 'stat', 'sync', 'ordinary'])
            ->and(file_get_contents($path))->toBe("01a\0b5")
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('cancels a queued handle operation once and does not reuse its retired generation', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-handle-cancel-');
    Assert::assertIsString($path);
    file_put_contents($path, 'original');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor);
    $calls = 0;
    $replacementRead = false;

    try {
        $files->open($path, FileAccessMode::READ_WRITE, static function (?AsyncFileHandleInterface $handle, ?Throwable $error) use ($files, $path, &$calls, &$replacementRead): void {
            expect($error)->toBeNull();
            Assert::assertInstanceOf(AsyncFileHandle::class, $handle);
            $handle->write('changed', static function (int $written, ?Throwable $failure) use (&$calls): void {
                ++$calls;
                expect($written)->toBe(0)->and($failure)->toBeInstanceOf(CancelledException::class);
            });
            $handle->close();
            $handle->close();
            expect(fn() => $handle->read(1, static function (): void {}))->toThrow(LogicException::class, 'closed');
            $files->open($path, FileAccessMode::READ, static function (?AsyncFileHandleInterface $next, ?Throwable $failure) use ($handle, &$replacementRead): void {
                expect($failure)->toBeNull();
                Assert::assertInstanceOf(AsyncFileHandle::class, $next);
                $handle->close();
                expect(fn() => $next->write('forbidden', static function (): void {}))->toThrow(LogicException::class, 'forbids writing');
                $next->read(8, static function (string $bytes, ?Throwable $readError) use ($next, &$replacementRead): void {
                    expect($readError)->toBeNull()->and($bytes)->toBe('original');
                    $replacementRead = true;
                    $next->close();
                });
            });
        });
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        expect($calls)->toBe(1)
            ->and($replacementRead)->toBeTrue()
            ->and(file_get_contents($path))->toBe('original')
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('keeps a persistent descriptor bound to the original file after pathname replacement', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-handle-identity-');
    Assert::assertIsString($path);
    $moved = $path . '.moved';
    file_put_contents($path, 'old');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 2, 4);
    $files = new AsyncFileSystem($executor);
    $observed = null;

    try {
        $files->open($path, FileAccessMode::READ, static function (?AsyncFileHandleInterface $handle, ?Throwable $error) use ($files, $path, $moved, &$observed): void {
            expect($error)->toBeNull();
            Assert::assertInstanceOf(AsyncFileHandle::class, $handle);
            $files->rename($path, $moved, static function (bool $renamed, ?Throwable $failure) use ($files, $path, $handle, &$observed): void {
                expect($failure)->toBeNull()->and($renamed)->toBeTrue();
                $files->write($path, 'new', static function (int $written, ?Throwable $writeError) use ($handle, &$observed): void {
                    expect($writeError)->toBeNull()->and($written)->toBe(3);
                    $handle->read(3, static function (string $bytes, ?Throwable $readError) use ($handle, &$observed): void {
                        expect($readError)->toBeNull();
                        $observed = $bytes;
                        $handle->close();
                    });
                });
            });
        });
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        expect($observed)->toBe('old')
            ->and(file_get_contents($path))->toBe('new')
            ->and(file_get_contents($moved))->toBe('old');
    } finally {
        $executor->close();
        foreach ([$path, $moved] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});

it('copies a bounded file range on one worker without IPC chunks and rejects aliases', function (): void {
    $source = tempnam(sys_get_temp_dir(), 'runwire-native-copy-source-');
    Assert::assertIsString($source);
    $target = tempnam(sys_get_temp_dir(), 'runwire-native-copy-target-');
    Assert::assertIsString($target);
    $alias = $source . '.hard';
    $symlink = $source . '.symlink';
    file_put_contents($source, "a\0bcdef");
    file_put_contents($target, '01234567');
    expect(link($source, $alias))->toBeTrue()
        ->and(symlink($source, $symlink))->toBeTrue();
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 8);
    $files = new AsyncFileSystem($executor);
    $results = [];

    try {
        $files->copy($source, $target, 5, static function (int $bytes, ?Throwable $error) use (&$results): void {
            expect($error)->toBeNull();
            $results[] = $bytes;
        }, fromOffset: 1, toOffset: 2);
        foreach ([$source, $alias, $symlink] as $same) {
            $files->copy($source, $same, 3, static function (int $bytes, ?Throwable $error) use (&$results): void {
                Assert::assertInstanceOf(\RuntimeException::class, $error);
                expect($bytes)->toBe(0)->and($error->getMessage())->toContain('same file');
                $results[] = 'alias rejected';
            });
        }
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        expect($results)->toBe([5, 'alias rejected', 'alias rejected', 'alias rejected'])
            ->and(file_get_contents($source))->toBe("a\0bcdef")
            ->and(file_get_contents($target))->toBe("01\0bcde7")
            ->and($executor->diagnostics()['submitted'])->toBe(4)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        unlink($symlink);
        unlink($alias);
        unlink($source);
        unlink($target);
    }
});

it('reuses one worker across acknowledged closes without reusing session identities', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-handle-reuse-');
    Assert::assertIsString($path);
    file_put_contents($path, 'fixture');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor);
    $generation = new ReflectionProperty(ProcessExecutor::class, 'nextWorkerId');
    $session = new ReflectionProperty(AsyncFileHandle::class, 'workerId');
    $read = false;

    try {
        $files->open($path, FileAccessMode::READ, static function (?AsyncFileHandleInterface $handle, ?Throwable $error) use ($files, $path, $executor, $generation, $session, &$read): void {
            expect($error)->toBeNull();
            Assert::assertInstanceOf(AsyncFileHandle::class, $handle);
            $oldId = $session->getValue($handle);
            Assert::assertIsInt($oldId);
            $handle->close();
            expect(fn() => $executor->submitFileSession($oldId, 'file_stat', [], static function (): void {}))->toThrow(LogicException::class);
            $files->open($path, FileAccessMode::READ, static function (?AsyncFileHandleInterface $next, ?Throwable $failure) use ($executor, $generation, $session, $oldId, &$read): void {
                expect($failure)->toBeNull();
                Assert::assertInstanceOf(AsyncFileHandle::class, $next);
                expect($session->getValue($next))->not->toBe($oldId)
                    ->and($generation->getValue($executor))->toBe(2);
                $executor->releaseFileSession($oldId);
                $next->read(7, static function (string $bytes, ?Throwable $readError) use ($next, &$read): void {
                    expect($readError)->toBeNull()->and($bytes)->toBe('fixture');
                    $read = true;
                    $next->close();
                });
            });
        });
        $executor->onDrained($executor->close(...));
        $loop->run();

        expect($read)->toBeTrue()
            ->and($generation->getValue($executor))->toBe(2)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('retires an idle session when bounded cleanup admission is saturated', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-handle-saturated-');
    Assert::assertIsString($path);
    file_put_contents($path, 'fixture');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 0);
    $files = new AsyncFileSystem($executor);
    $generation = new ReflectionProperty(ProcessExecutor::class, 'nextWorkerId');
    $read = false;

    try {
        $files->open($path, FileAccessMode::READ, static function (?AsyncFileHandleInterface $handle, ?Throwable $error) use ($files, $path, &$read): void {
            expect($error)->toBeNull();
            Assert::assertInstanceOf(AsyncFileHandle::class, $handle);
            $files->read($path, 7, static function (string $bytes, ?Throwable $failure) use (&$read): void {
                expect($failure)->toBeNull()->and($bytes)->toBe('fixture');
                $read = true;
            });
            $handle->close();
        });
        $executor->onDrained($executor->close(...));
        $loop->run();

        expect($read)->toBeTrue()
            ->and($generation->getValue($executor))->toBe(3)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $executor->close();
        unlink($path);
    }
});
