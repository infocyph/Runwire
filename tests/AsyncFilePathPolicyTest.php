<?php

declare(strict_types=1);

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Filesystem\AsyncFileSystem;
use Infocyph\Runwire\Loop\SelectLoop;

it('rejects worker-side symlink traversal and off-root paths without blocking the event loop', function (): void {
    $root = sys_get_temp_dir() . '/runwire-file-root-' . bin2hex(random_bytes(5));
    expect(mkdir($root, 0700))->toBeTrue();
    $inside = $root . '/payload';
    $outside = tempnam(sys_get_temp_dir(), 'runwire-outside-');
    \PHPUnit\Framework\Assert::assertIsString($outside);
    file_put_contents($inside, 'protected');
    file_put_contents($outside, 'unchanged');
    $denied = $root . '/permission-denied';
    file_put_contents($denied, 'locked');
    expect(chmod($denied, 0000))->toBeTrue();
    $link = $root . '/linked-file';
    $nested = $root . '/linked-dir';
    expect(symlink($outside, $link))->toBeTrue()
        ->and(symlink(sys_get_temp_dir(), $nested))->toBeTrue();

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 16);
    $filesystem = new AsyncFileSystem($executor, rootDirectory: $root);
    $results = [];
    $pulseCount = 0;
    $pulse = $loop->repeat(0.003, static function () use (&$pulseCount): void {
        ++$pulseCount;
    });

    try {
        $filesystem->read($inside, 9, static function (string $value, ?Throwable $error) use (&$results): void {
            $results['allowed'] = [$value, $error];
        });
        $filesystem->read($denied, 8, static function (string $value, ?Throwable $error) use (&$results): void {
            $results['permission-read'] = [$value, $error];
        });
        $filesystem->write($denied, 'unsafe', static function (int $written, ?Throwable $error) use (&$results): void {
            $results['permission-write'] = [$written, $error];
        });
        $filesystem->read($link, 12, static function (string $value, ?Throwable $error) use (&$results): void {
            $results['symlink'] = [$value, $error];
        });
        $filesystem->write($outside, 'corrupted', static function (int $written, ?Throwable $error) use (&$results): void {
            $results['outside'] = [$written, $error];
        });
        $filesystem->stat($root . '/../private', static function (array $meta, ?Throwable $error) use (&$results): void {
            $results['traversal'] = [$meta, $error];
        });
        $filesystem->rename($inside, $outside, static function (bool $moved, ?Throwable $error) use (&$results): void {
            $results['rename'] = [$moved, $error];
        });
        $filesystem->unlink($link, static function (bool $removed, ?Throwable $error) use (&$results): void {
            $results['unlink'] = [$removed, $error];
        });
        $filesystem->read($nested . '/' . basename($outside), 12, static function (string $value, ?Throwable $error) use (&$results): void {
            $results['nested'] = [$value, $error];
        });
        $executor->onDrained(static function () use ($executor, $loop, $pulse): void {
            $loop->cancel($pulse);
            $executor->close();
        });
        $loop->run();

        expect($results)->toHaveCount(9);
        $result0 = $results['allowed'] ?? throw new RuntimeException('Missing asynchronous allowed result.');
        $result1 = $results['permission-read'] ?? throw new RuntimeException('Missing asynchronous permission-read result.');
        $result2 = $results['permission-write'] ?? throw new RuntimeException('Missing asynchronous permission-write result.');
        $result3 = $results['symlink'] ?? throw new RuntimeException('Missing asynchronous symlink result.');
        $result4 = $results['outside'] ?? throw new RuntimeException('Missing asynchronous outside result.');
        $result5 = $results['traversal'] ?? throw new RuntimeException('Missing asynchronous traversal result.');
        $result6 = $results['rename'] ?? throw new RuntimeException('Missing asynchronous rename result.');
        $result7 = $results['unlink'] ?? throw new RuntimeException('Missing asynchronous unlink result.');
        $result8 = $results['nested'] ?? throw new RuntimeException('Missing asynchronous nested result.');

        expect($result0)->toBe(['protected', null])
            ->and($result1[1])->toBeInstanceOf(Throwable::class)
            ->and($result2[1])->toBeInstanceOf(Throwable::class)
            ->and($result3[1])->toBeInstanceOf(Throwable::class)
            ->and($result4[1])->toBeInstanceOf(Throwable::class)
            ->and($result5[1])->toBeInstanceOf(Throwable::class)
            ->and($result6[1])->toBeInstanceOf(Throwable::class)
            ->and($result7[1])->toBeInstanceOf(Throwable::class)
            ->and($result8[1])->toBeInstanceOf(Throwable::class)
            ->and(file_get_contents($inside))->toBe('protected')
            ->and(file_get_contents($outside))->toBe('unchanged')
            ->and(is_link($link))->toBeTrue()
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $loop->cancel($pulse);
        $executor->close();
        unlink($link);
        unlink($nested);
        chmod($denied, 0600);
        unlink($denied);
        unlink($inside);
        unlink($outside);
        rmdir($root);
    }
});

it('rejects a persistent handle opening a restricted symlink or outside path', function (bool $symlink): void {
    $root = sys_get_temp_dir() . '/runwire-handle-root-' . bin2hex(random_bytes(5));
    expect(mkdir($root, 0700))->toBeTrue();
    $outside = tempnam(sys_get_temp_dir(), 'runwire-handle-outside-');
    \PHPUnit\Framework\Assert::assertIsString($outside);
    file_put_contents($outside, 'protected');
    $link = $root . '/link';
    expect(symlink($outside, $link))->toBeTrue();
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $filesystem = new AsyncFileSystem($executor, $root);
    $calls = 0;

    try {
        $filesystem->open($symlink ? $link : $outside, \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ_WRITE, static function (?\Infocyph\Runwire\Filesystem\AsyncFileHandleInterface $handle, ?Throwable $error) use (&$calls): void {
            ++$calls;
            expect($handle)->toBeNull()->and($error)->toBeInstanceOf(RuntimeException::class);
        });
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();
        expect($calls)->toBe(1)
            ->and(file_get_contents($outside))->toBe('protected')
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        unlink($link);
        unlink($outside);
        rmdir($root);
    }
})->with([false, true]);

it('preserves non-UTF-8 filename and restricted root bytes through filesystem IPC', function (): void {
    $root = sys_get_temp_dir() . '/runwire-byte-root-' . bin2hex(random_bytes(5)) . "\xff";
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . "/source-\xfe";
    $target = $root . "/target-\xfd";
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor, $root);
    $observed = null;

    try {
        $files->write($path, "a\0b", static function (int $written, ?Throwable $error) use ($files, $path, $target, &$observed): void {
            expect($error)->toBeNull()->and($written)->toBe(3);
            $files->rename($path, $target, static function (bool $renamed, ?Throwable $failure) use ($files, $target, &$observed): void {
                expect($failure)->toBeNull()->and($renamed)->toBeTrue();
                $files->open($target, \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ, static function (?\Infocyph\Runwire\Filesystem\AsyncFileHandleInterface $handle, ?Throwable $openError) use (&$observed): void {
                    expect($openError)->toBeNull();
                    \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Filesystem\AsyncFileHandleInterface::class, $handle);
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

        expect($observed)->toBe("a\0b")
            ->and(file_exists($path))->toBeFalse()
            ->and(file_get_contents($target))->toBe("a\0b");
    } finally {
        $executor->close();
        foreach ([$path, $target] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root);
    }
});

it('rejects ambiguous or malformed encoded paths and decoded wrapper or NUL inputs', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'runwire-path-encoding-');
    \PHPUnit\Framework\Assert::assertIsString($path);
    file_put_contents($path, 'unchanged');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 8);
    $errors = [];

    try {
        foreach ([
            ['path' => $path, 'path_b64' => base64_encode($path)],
            ['path_b64' => '!!!!'],
            ['path_b64' => str_repeat('A', 5_468)],
            ['path_b64' => base64_encode('php://memory')],
            ['path_b64' => base64_encode($path . "\0suffix")],
            ['path' => $path, 'root' => dirname($path), 'root_b64' => base64_encode(dirname($path))],
            ['path' => $path, 'root_b64' => '!!!!'],
            ['path' => $path, 'root_b64' => base64_encode('php://memory')],
            ['path' => $path, 'root_b64' => base64_encode(dirname($path) . "\0suffix")],
        ] as $arguments) {
            $executor->submit('write', $arguments + ['offset' => 0, 'data' => base64_encode('changed')], static function (mixed $value, ?Throwable $error) use (&$errors): void {
                expect($value)->toBeNull();
                $errors[] = $error;
            });
        }
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();
        expect($errors)->toHaveCount(9);
        foreach ($errors as $error) {
            expect($error)->toBeInstanceOf(RuntimeException::class);
        }
        expect(file_get_contents($path))->toBe('unchanged');
    } finally {
        $executor->close();
        unlink($path);
    }
});

it('publishes an owner-only replacement while preserving the previous inode through its hard link', function (): void {
    $root = sys_get_temp_dir() . '/runwire-replace-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $alias = $root . '/previous';
    file_put_contents($path, 'previous');
    expect(link($path, $alias))->toBeTrue();
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor, $root);
    $calls = 0;

    try {
        $files->replace($path, "new\0bytes", static function (bool $replaced, ?Throwable $error) use (&$calls): void {
            ++$calls;
            expect($error)->toBeNull()->and($replaced)->toBeTrue();
        }, syncFile: true);
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        clearstatcache(true, $path);
        $permissions = fileperms($path);
        \PHPUnit\Framework\Assert::assertIsInt($permissions);
        expect($calls)->toBe(1)
            ->and(file_get_contents($path))->toBe("new\0bytes")
            ->and(file_get_contents($alias))->toBe('previous')
            ->and($permissions & 0777)->toBe(0600)
            ->and(glob($root . '/.runwire-replace-*'))->toBe([])
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        unlink($alias);
        unlink($path);
        rmdir($root);
    }
});

it('rejects a replacement through a symbolic link without changing either name or leaving a stage', function (): void {
    $root = sys_get_temp_dir() . '/runwire-replace-link-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $link = $root . '/link';
    file_put_contents($path, 'previous');
    expect(symlink($path, $link))->toBeTrue();
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $files = new AsyncFileSystem($executor);
    $calls = 0;

    try {
        expect(fn() => $files->replace($path, str_repeat('x', AsyncFileSystem::MAX_OPERATION_BYTES + 1), static function (): void {}))
            ->toThrow(InvalidArgumentException::class, 'byte budget');
        $files->replace($link, 'changed', static function (bool $replaced, ?Throwable $error) use (&$calls): void {
            ++$calls;
            \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
            expect($replaced)->toBeFalse()->and($error->getMessage())->toContain('symbolic link');
        });
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        expect($calls)->toBe(1)
            ->and(is_link($link))->toBeTrue()
            ->and(file_get_contents($path))->toBe('previous')
            ->and(glob($root . '/.runwire-replace-*'))->toBe([])
            ->and($executor->diagnostics()['submitted'])->toBe(1);
    } finally {
        $executor->close();
        unlink($link);
        unlink($path);
        rmdir($root);
    }
});

it('recovers only a receipt-authenticated abandoned replacement stage and never touches the destination', function (): void {
    $root = sys_get_temp_dir() . '/runwire-recover-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $key = bin2hex(random_bytes(32));
    $prefix = $root . '/.runwire-replace-' . hash('sha3-256', $key);
    $stage = $prefix . '.stage';
    $journal = $prefix . '.journal';
    file_put_contents($path, 'original');
    file_put_contents($stage, 'partial');
    chmod($stage, 0600);
    $identity = stat($stage);
    \PHPUnit\Framework\Assert::assertIsArray($identity);
    $record = 'v1:' . $identity['dev'] . ':' . $identity['ino'];
    file_put_contents($journal, $record . ':' . hash_hmac('sha3-256', $path . "\0" . $record, $key) . "\n");
    chmod($journal, 0600);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor, $root);
    $results = [];

    try {
        $files->recoverReplacement($path, bin2hex(random_bytes(32)), function (bool $removed, ?Throwable $error) use ($files, $path, $key, &$results, $stage): void {
            $results[] = [$removed, $error];
            expect(is_file($stage))->toBeTrue();
            $files->recoverReplacement($path, $key, static function (bool $removed, ?Throwable $error) use (&$results): void {
                $results[] = [$removed, $error];
            });
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($results)->toBe([[false, null], [true, null]])
            ->and(file_exists($stage))->toBeFalse()
            ->and(file_exists($journal))->toBeFalse()
            ->and(file_get_contents($path))->toBe('original');
    } finally {
        $executor->close();
        foreach ([$stage, $journal, $path] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root);
    }
});

it('publishes a recoverable replacement and refuses invalid recovery authority', function (): void {
    $root = sys_get_temp_dir() . '/runwire-recover-publish-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $key = bin2hex(random_bytes(32));
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor, $root);
    $results = [];
    try {
        expect(fn() => $files->recoverReplacement($path, 'invalid', static function (): void {}))->toThrow(InvalidArgumentException::class)
            ->and(fn() => (new AsyncFileSystem($executor))->replaceRecoverable($path, 'x', $key, static function (): void {}))
            ->toThrow(InvalidArgumentException::class);
        $files->replaceRecoverable($path, "new\0bytes", $key, function (bool $replaced, ?Throwable $error) use ($files, $path, $key, &$results): void {
            $results[] = [$replaced, $error];
            $files->recoverReplacement($path, $key, static function (bool $removed, ?Throwable $error) use (&$results): void {
                $results[] = [$removed, $error];
            });
        }, syncFile: true);
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($results)->toBe([[true, null], [false, null]])
            ->and(file_get_contents($path))->toBe("new\0bytes")
            ->and(glob($root . '/.runwire-replace-*'))->toBe([]);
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

it('leaves stages untouched when recovery proof is busy, forged or bound to another inode', function (): void {
    $root = sys_get_temp_dir() . '/runwire-recover-negative-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $key = bin2hex(random_bytes(32));
    $prefix = $root . '/.runwire-replace-' . hash('sha3-256', $key);
    $stage = $prefix . '.stage';
    $journal = $prefix . '.journal';
    file_put_contents($path, 'original');
    file_put_contents($stage, 'partial');
    chmod($stage, 0600);
    $identity = stat($stage);
    \PHPUnit\Framework\Assert::assertIsArray($identity);
    $record = 'v1:' . $identity['dev'] . ':' . $identity['ino'];
    $authentic = $record . ':' . hash_hmac('sha3-256', $path . "\0" . $record, $key) . "\n";
    file_put_contents($journal, $authentic);
    chmod($journal, 0600);
    $lock = fopen($journal, 'r+b');
    \PHPUnit\Framework\Assert::assertIsResource($lock);
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor, $root);
    $results = [];

    try {
        $files->recoverReplacement($path, $key, function (bool $removed, ?Throwable $error) use ($files, $lock, $path, $key, $journal, $record, $identity, $stage, &$results): void {
            $results[] = [$removed, $error?->getMessage()];
            expect(is_file($stage))->toBeTrue();
            flock($lock, LOCK_UN);
            file_put_contents($journal, $record . ':' . str_repeat('0', 64) . "\n");
            $files->recoverReplacement($path, $key, function (bool $removed, ?Throwable $error) use ($files, $path, $key, $journal, $identity, $stage, &$results): void {
                $results[] = [$removed, $error?->getMessage()];
                expect(is_file($stage))->toBeTrue();
                $wrong = 'v1:' . $identity['dev'] . ':0';
                file_put_contents($journal, $wrong . ':' . hash_hmac('sha3-256', $path . "\0" . $wrong, $key) . "\n");
                $files->recoverReplacement($path, $key, static function (bool $removed, ?Throwable $error) use (&$results): void {
                    $results[] = [$removed, $error?->getMessage()];
                });
            });
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($results)->toBe([
            [false, 'Replacement recovery journal is busy or its identity changed.'],
            [false, 'Replacement recovery receipt is missing or invalid.'],
            [false, 'Replacement recovery stage identity does not match its receipt.'],
        ])->and(file_get_contents($stage))->toBe('partial')
            ->and(file_get_contents($path))->toBe('original')
            ->and(is_file($journal))->toBeTrue();
    } finally {
        $executor->close();
        fclose($lock);
        foreach ([$stage, $journal, $path] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root);
    }
});

it('recovers an actual worker-stage receipt after its owning native process is forcibly reaped', function (): void {
    $root = sys_get_temp_dir() . '/runwire-recover-killed-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $key = bin2hex(random_bytes(32));
    $prefix = $root . '/.runwire-replace-' . hash('sha3-256', $key);
    $stage = $prefix . '.stage';
    $journal = $prefix . '.journal';
    file_put_contents($path, 'original');
    $script = <<<'PHP'
require $argv[1];
$args = ['path' => $argv[2], 'root' => dirname($argv[2])];
$path = Infocyph\Runwire\Network\Internal\guardFilePath($args, 'path');
[$stagePath, $journalPath] = Infocyph\Runwire\Network\Internal\replacementRecoveryPaths($args, $path, $argv[3]);
$journal = Infocyph\Runwire\Network\Internal\openReplacementFile($journalPath);
if (!flock($journal, LOCK_EX | LOCK_NB)) { exit(2); }
$stage = Infocyph\Runwire\Network\Internal\openReplacementFile($stagePath);
Infocyph\Runwire\Network\Internal\recordReplacementStage($journal, $stage, $path, $argv[3]);
Infocyph\Runwire\Network\Internal\writeFileBytes($stage, 'partial', 0);
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
usleep(4000000);
PHP;
    $process = proc_open([PHP_BINARY, '-r', $script, __DIR__ . '/../runtime/executor-worker.php', $path, $key], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ], $pipes, null, ['RUNWIRE_EXECUTOR_IPC_KEY' => bin2hex(random_bytes(32))]);
    \PHPUnit\Framework\Assert::assertIsResource($process);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    try {
        try {
            stream_set_blocking($pipes[1], false);
            $ready = '';
            $deadline = hrtime(true) + 1_000_000_000;
            do {
                $bytes = fread($pipes[1], 64);
                if (is_string($bytes)) {
                    $ready .= $bytes;
                }
                if ($ready === "ready\n") {
                    break;
                }
                usleep(5_000);
            } while (hrtime(true) < $deadline);
            expect($ready)->toBe("ready\n")
                ->and(file_get_contents($stage))->toBe('partial');
        } finally {
            $terminated = proc_terminate($process, 9);
            fclose($pipes[1]);
            proc_close($process);
        }
        expect($terminated)->toBeTrue();

        $result = null;
        $files = new AsyncFileSystem($executor, $root);
        $files->recoverReplacement($path, $key, static function (bool $removed, ?Throwable $error) use (&$result): void {
            $result = [$removed, $error];
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($result)->toBe([true, null])
            ->and(file_get_contents($path))->toBe('original')
            ->and(file_exists($stage))->toBeFalse()
            ->and(file_exists($journal))->toBeFalse();
    } finally {
        $executor->close();
        foreach ([$stage, $journal, $path] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root);
    }
});

it('clears an authenticated journal after the stage name disappears without inferring publication', function (bool $published): void {
    $root = sys_get_temp_dir() . '/runwire-recovery-absent-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $key = bin2hex(random_bytes(32));
    $prefix = $root . '/.runwire-replace-' . hash('sha3-256', $key);
    $stage = $prefix . '.stage';
    $journal = $prefix . '.journal';
    file_put_contents($path, 'original');
    file_put_contents($stage, 'replacement');
    chmod($stage, 0600);
    $identity = stat($stage);
    \PHPUnit\Framework\Assert::assertIsArray($identity);
    $record = 'v1:' . $identity['dev'] . ':' . $identity['ino'];
    file_put_contents($journal, $record . ':' . hash_hmac('sha3-256', $path . "\0" . $record, $key) . "\n");
    chmod($journal, 0600);
    expect($published ? rename($stage, $path) : unlink($stage))->toBeTrue();
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $files = new AsyncFileSystem($executor, $root);
    $results = [];

    try {
        $files->recoverReplacement($path, $key, function (bool $removed, ?Throwable $error) use ($files, $path, $key, &$results): void {
            $results[] = [$removed, $error];
            $files->recoverReplacement($path, $key, static function (bool $removed, ?Throwable $error) use (&$results): void {
                $results[] = [$removed, $error];
            });
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($results)->toBe([[false, null], [false, null]])
            ->and(file_exists($journal))->toBeFalse()
            ->and(file_exists($stage))->toBeFalse()
            ->and(file_get_contents($path))->toBe($published ? 'replacement' : 'original');
    } finally {
        $executor->close();
        foreach ([$stage, $journal, $path] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root);
    }
})->with([false, true]);

it('reports unverified pre-receipt orphans without deleting the stage or destination', function (bool $journalExists): void {
    $root = sys_get_temp_dir() . '/runwire-recovery-unverified-' . bin2hex(random_bytes(6));
    expect(mkdir($root, 0700))->toBeTrue();
    $path = $root . '/target';
    $key = bin2hex(random_bytes(32));
    $prefix = $root . '/.runwire-replace-' . hash('sha3-256', $key);
    $stage = $prefix . '.stage';
    $journal = $prefix . '.journal';
    file_put_contents($path, 'original');
    file_put_contents($stage, 'unverified');
    chmod($stage, 0600);
    if ($journalExists) {
        file_put_contents($journal, '');
        chmod($journal, 0600);
    }
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $files = new AsyncFileSystem($executor, $root);
    $results = [];

    try {
        $files->recoverReplacement($path, $key, static function (bool $removed, ?Throwable $error) use (&$results): void {
            $results[] = [$removed, $error?->getMessage()];
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($results)->toBe([[false, $journalExists
            ? 'Replacement recovery receipt is missing or invalid.'
            : 'Replacement recovery stage exists without a journal.']])
            ->and(file_get_contents($stage))->toBe('unverified')
            ->and(file_get_contents($path))->toBe('original')
            ->and(file_exists($journal))->toBe($journalExists);
    } finally {
        $executor->close();
        foreach ([$stage, $journal, $path] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root);
    }
})->with([false, true]);
