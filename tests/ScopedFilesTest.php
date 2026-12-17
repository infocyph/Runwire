<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Filesystem\ScopedFiles;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Filesystem\AsyncFileSystem;
use Infocyph\Runwire\Loop\SelectLoop;


it('awaits the shared async file executor within an owned Fiber and cleans every worker', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-scoped-file-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    $target = $path . '.next';
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor);
    $runtime = new CoroutineRuntime($loop);

    try {
        $result = $runtime->run(static function (CoroutineScope $scope) use ($executor, $files, $path, $target): string {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $scoped = new ScopedFiles($files, $scope);
            expect($scoped->write($path, "abc\0xyz"))->toBe(7);
            $content = $scoped->read($path, 7);
            $metadata = $scoped->stat($path);
            expect($metadata['size'])->toBe(7)
                ->and($scoped->rename($path, $target))->toBeTrue()
                ->and($scoped->unlink($target))->toBeTrue();

            return $content;
        });

        expect($result)->toBe("abc\0xyz")
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $executor->close();
        if (is_file($path)) {
            unlink($path);
        }
        if (is_file($target)) {
            unlink($target);
        }
    }
});

it('consumes scoped binary file chunks in offset order without reading beyond the ceiling', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-chunks-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, "a\0bcdef");
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $runtime = new CoroutineRuntime($loop);

    try {
        $runtime->run(static function (CoroutineScope $scope) use ($executor, $path): void {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $chunks = [];
            $count = $files->readChunks($path, 5, static function (string $bytes, int $offset) use (&$chunks): void {
                $chunks[$offset] = $bytes;
            }, offset: 1, chunkBytes: 2);
            expect($count)->toBe(5)
                ->and($chunks)->toBe([1 => "\0b", 3 => 'cd', 5 => 'e']);
        });
    } finally {
        $executor->close();
        unlink($path);
    }
    expect($runtime->activeTaskCount())->toBe(0);
});

it('writes scoped binary chunks sequentially while preserving bytes outside the range', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-chunk-write-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, '01234567');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);

    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $path): void {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            /** @return \Generator<int, string> */
            $chunks = static function (): \Generator {
                yield "a\0";
                yield 'bc';
            };
            expect($files->writeChunks($path, $chunks(), 4, offset: 2))->toBe(4);
        });
        expect(file_get_contents($path))->toBe("01a\0bc67");
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('rejects invalid scoped chunk ranges before admitting any filesystem job', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);

    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor): void {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $consume = static function (): void {};
            expect($files->readChunks('unused', 0, $consume))->toBe(0)
                ->and($files->writeChunks('unused', [], 0))->toBe(0)
                ->and(fn() => $files->readChunks('unused', 1, $consume, offset: PHP_INT_MAX))->toThrow(\InvalidArgumentException::class)
                ->and(fn() => $files->readChunks('unused', 1, $consume, chunkBytes: 0))->toThrow(\InvalidArgumentException::class)
                ->and(fn() => $files->readChunks('unused', ScopedFiles::MAX_TRANSFER_BYTES + 1, $consume))->toThrow(\InvalidArgumentException::class)
                ->and(fn() => $files->writeChunks('unused', [''], 1))->toThrow(\InvalidArgumentException::class)
                ->and(fn() => $files->writeChunks('unused', [1], 1))->toThrow(\InvalidArgumentException::class)
                ->and(fn() => $files->writeChunks('unused', ['ab'], 1))->toThrow(\InvalidArgumentException::class);
        });
        expect($executor->diagnostics()['submitted'])->toBe(0)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('stops a scoped chunk read at EOF and does not prefetch after a consumer fails', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-chunk-eof-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, 'abc');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);

    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $path): void {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $chunks = [];
            expect($files->readChunks($path, 10, static function (string $bytes) use (&$chunks): void {
                $chunks[] = $bytes;
            }, chunkBytes: 2))->toBe(3)
                ->and($chunks)->toBe(['ab', 'c']);
            $before = $executor->diagnostics()['submitted'];
            expect(fn() => $files->readChunks($path, 3, static function (): never {
                throw new \RuntimeException('consumer stopped');
            }, chunkBytes: 1))->toThrow(\RuntimeException::class, 'consumer stopped');
            expect($executor->diagnostics()['submitted'])->toBe($before + 1)
                ->and($executor->diagnostics()['active'])->toBe(0)
                ->and($executor->diagnostics()['queued'])->toBe(0);
        });
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('leaves previously committed chunks intact and rejects the first over-budget chunk', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-chunk-partial-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, '012345');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);

    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $path): void {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            expect(fn() => $files->writeChunks($path, ['ab', 'cd'], 3, offset: 1))
                ->toThrow(\InvalidArgumentException::class, 'remaining byte budget');
            expect($executor->diagnostics()['submitted'])->toBe(1)
                ->and($executor->diagnostics()['queued'])->toBe(0);
        });
        expect(file_get_contents($path))->toBe('0ab345');
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('rejects expired chunk reads and writes before submitting a worker job', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $deadline = new \Infocyph\Runwire\RequestDeadline(0);

    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $deadline): void {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            expect(fn() => $files->readChunks('unused', 1, static function (): void {}, deadline: $deadline))
                ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
                ->and(fn() => $files->writeChunks('unused', ['a'], 1, deadline: $deadline))
                ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        });
        expect($executor->diagnostics()['submitted'])->toBe(0)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('streams a bounded range between distinct stable file paths without collecting the source', function (): void {
    $source = tempnam(sys_get_temp_dir(), 'runwire-copy-source-');
    \PHPUnit\Framework\Assert::assertIsString($source);
    $target = tempnam(sys_get_temp_dir(), 'runwire-copy-target-');
    \PHPUnit\Framework\Assert::assertIsString($target);
    $payload = str_repeat("x\0y\xff", 4_096);
    file_put_contents($source, $payload);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);

    try {
        $copied = new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $source, $target): int {
            $scope->registerShutdown(static function () use ($executor): void {
                $executor->close();
            });
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);

            return $files->readChunks($source, 16_384, static function (string $bytes, int $offset) use ($files, $target): void {
                $files->write($target, $bytes, $offset);
            }, chunkBytes: 4_096);
        });
        expect($copied)->toBe(strlen($payload))
            ->and(hash_file('sha256', $target))->toBe(hash('sha256', $payload))
            ->and($executor->diagnostics()['submitted'])->toBe(8)
            ->and($executor->diagnostics()['active'])->toBe(0)
            ->and($executor->diagnostics()['queued'])->toBe(0);
    } finally {
        $executor->close();
        unlink($source);
        unlink($target);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
});

it('copies a range and publishes a scoped replacement using one job per operation', function (): void {
    $source = tempnam(sys_get_temp_dir(), 'runwire-scoped-source-');
    \PHPUnit\Framework\Assert::assertIsString($source);
    $target = tempnam(sys_get_temp_dir(), 'runwire-scoped-target-');
    \PHPUnit\Framework\Assert::assertIsString($target);
    file_put_contents($source, "abc\0def");
    file_put_contents($target, '0123456789');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);

    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $source, $target): void {
            $scope->registerShutdown($executor->close(...));
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            expect($files->copy($source, $target, 4, 2, 3))->toBe(4)
                ->and($files->read($target, 10))->toBe("012c\0de789")
                ->and($files->replace($target, "new\0bytes"))->toBeTrue();
        });
        expect(file_get_contents($target))->toBe("new\0bytes")
            ->and($executor->diagnostics()['submitted'])->toBe(3)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $executor->close();
        unlink($source);
        unlink($target);
    }
});

it('rejects expired scoped copy and replacement before worker admission', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $deadline = new \Infocyph\Runwire\RequestDeadline(0);
    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $deadline): void {
            $scope->registerShutdown($executor->close(...));
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            expect(fn() => $files->copy('unused', 'unused2', 1, deadline: $deadline))
                ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
                ->and(fn() => $files->replace('unused', 'x', deadline: $deadline))
                ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        });
        expect($executor->diagnostics()['submitted'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('exposes recoverable publication through the scope without a separate worker or retry', function (): void {
    $root = sys_get_temp_dir() . '/runwire-scoped-recovery-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $key = bin2hex(random_bytes(32));
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $root, $path, $key): void {
            $scope->registerShutdown($executor->close(...));
            $files = new ScopedFiles(new AsyncFileSystem($executor, $root), $scope);
            $deadline = new \Infocyph\Runwire\RequestDeadline(0);
            expect(fn() => $files->replaceRecoverable($path, 'x', $key, deadline: $deadline))
                ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
                ->and(fn() => $files->recoverReplacement($path, $key, deadline: $deadline))
                ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
            expect($executor->diagnostics()['submitted'])->toBe(0);
            expect($files->replaceRecoverable($path, 'published', $key))->toBeTrue()
                ->and($files->recoverReplacement($path, $key))->toBeFalse();
        });
        expect(file_get_contents($path))->toBe('published')
            ->and($executor->diagnostics()['submitted'])->toBe(2)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $executor->close();
        if (is_file($path)) {
            unlink($path);
        }
        $remaining = glob($root . '/.runwire-replace-*');
        foreach ($remaining === false ? [] : $remaining as $file) {
            unlink($file);
        }
        rmdir($root);
    }
});

it('owns a stable file session in the scope and revokes it even when the caller retains the wrapper', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-scoped-handle-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    $moved = $path . '.moved';
    file_put_contents($path, 'original');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 2, 4);
    try {
        $retained = new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $path, $moved): \Infocyph\Runwire\Coroutine\Filesystem\ScopedFileHandle {
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $handle = $files->open($path, \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ_WRITE);
            $scope->registerShutdown($executor->close(...));
            expect($handle->mode())->toBe(\Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ_WRITE)
                ->and($files->rename($path, $moved))->toBeTrue()
                ->and($files->write($path, 'new'))->toBe(3)
                ->and($handle->read(8))->toBe('original')
                ->and($handle->write('XX', 1))->toBe(2)
                ->and($handle->stat()['size'])->toBe(8)
                ->and($handle->flush())->toBeTrue();

            return $handle;
        });
        expect(file_get_contents($moved))->toBe('oXXginal')
            ->and(file_get_contents($path))->toBe('new')
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
        $retained->close();
    } finally {
        $executor->close();
        foreach ([$path, $moved] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});

it('rejects an expired scoped open before reserving a worker', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor): void {
            $scope->registerShutdown($executor->close(...));
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            expect(fn() => $files->open('unused', \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ, new \Infocyph\Runwire\RequestDeadline(0)))
                ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        });
        expect($executor->diagnostics()['submitted'])->toBe(0)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('revokes a successful file open when task cancellation wins before the result is delivered', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-scoped-open-race-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, 'data');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $path): void {
            $scope->registerShutdown($executor->close(...));
            $files = new AsyncFileSystem($executor);
            $awaiter = new \Infocyph\Runwire\Coroutine\Filesystem\Internal\ScopedFileAwait($files, $scope);
            $released = false;
            $task = $scope->spawn(static function () use ($awaiter, $files, $path, $scope, &$released): void {
                $awaiter->wait(
                    static function (callable $complete) use ($files, $path, $scope): int {
                        return $files->open(
                            $path,
                            \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ,
                            static function (?\Infocyph\Runwire\Filesystem\AsyncFileHandleInterface $handle, ?\Throwable $error) use ($complete, $scope): void {
                                $complete($handle, $error);
                                $scope->cancelChildren(\Infocyph\Runwire\Runtime\Enum\CancellationReason::HOST_CANCELLED);
                            },
                        );
                    },
                    static function (mixed $abandoned) use (&$released): void {
                        if ($abandoned instanceof \Infocyph\Runwire\Filesystem\AsyncFileHandleInterface) {
                            $abandoned->close();
                            $released = true;
                        }
                    },
                );
            });
            expect(fn() => $task->await())->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
                ->and($released)->toBeTrue();
            $drained = $scope->deferred();
            $executor->onDrained(static fn() => $drained->resolve(null));
            $drained->future()->await();
            $next = (new ScopedFiles($files, $scope))->open($path, \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ);
            expect($next->read(4))->toBe('data')
                ->and($executor->diagnostics()['workers'])->toBe(1);
            $next->close();
        });
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('releases a reserved descriptor if scope cleanup registration cannot be acquired', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-scoped-open-rollback-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, 'data');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($executor, $path): void {
            $scope->registerShutdown($executor->close(...));
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $nextShutdownId = new \ReflectionProperty($scope, 'nextShutdownId');
            /** @var int $previous */
            $previous = $nextShutdownId->getValue($scope);
            $nextShutdownId->setValue($scope, PHP_INT_MAX);
            try {
                expect(fn() => $files->open($path, \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ))
                    ->toThrow(\OverflowException::class);
            } finally {
                $nextShutdownId->setValue($scope, $previous);
            }
            $drained = $scope->deferred();
            $executor->onDrained(static fn() => $drained->resolve(null));
            $drained->future()->await();
            $handle = $files->open($path, \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ);
            expect($handle->read(4))->toBe('data')
                ->and($executor->diagnostics()['workers'])->toBe(1);
            $handle->close();
        });
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('rejects scoped filesystem operations from reactor callbacks before admitting work', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-scope-preflight-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, 'unchanged');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    try {
        new CoroutineRuntime($loop)->run(static function (CoroutineScope $scope) use ($loop, $executor, $path): void {
            $scope->registerShutdown($executor->close(...));
            $files = new ScopedFiles(new AsyncFileSystem($executor), $scope);
            $checked = $scope->deferred();
            $loop->defer(static function () use ($files, $path, $executor, $checked): void {
                expect(fn() => $files->write($path, 'changed'))->toThrow(\LogicException::class, 'active Runwire task')
                    ->and($executor->diagnostics()['submitted'])->toBe(0);
                $checked->resolve(null);
            });
            $checked->future()->await();
            expect($files->read($path, 9))->toBe('unchanged');
        });
        expect($executor->diagnostics()['submitted'])->toBe(1)
            ->and(file_get_contents($path))->toBe('unchanged');
    } finally {
        $executor->close();
        unlink($path);
    }
});
