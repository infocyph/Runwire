<?php

declare(strict_types=1);

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Filesystem\AsyncFileSystem;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\RequestDeadline;

it('refuses FIFO data operations in the actual off-loop executor before opening them', function (): void {
    $directory = sys_get_temp_dir() . '/runwire-fifo-safety-' . bin2hex(random_bytes(6));
    expect(mkdir($directory, 0700))->toBeTrue();
    $fifo = $directory . '/blocked';
    expect(posix_mkfifo($fifo, 0600))->toBeTrue();

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $filesystem = new AsyncFileSystem($executor, $directory);
    $errors = [];

    try {
        $deadline = RequestDeadline::afterSeconds(1.5, hrtime(true));
        $filesystem->read(
            $fifo,
            16,
            static function (string $bytes, ?Throwable $error) use (&$errors): void {
                expect($bytes)->toBe('');
                $errors['read'] = $error;
            },
            deadline: $deadline,
        );
        $filesystem->write(
            $fifo,
            'data',
            static function (int $written, ?Throwable $error) use (&$errors): void {
                expect($written)->toBe(0);
                $errors['write'] = $error;
            },
            deadline: $deadline,
        );
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        expect($errors)->toHaveCount(2);
        foreach (['read', 'write'] as $operation) {
            $error = $errors[$operation] ?? null;
            if (!$error instanceof RuntimeException) {
                throw new RuntimeException('Executor did not reject the non-regular file.');
            }
            expect($error->getMessage())->toContain('regular file');
        }
        expect($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        unlink($fifo);
        rmdir($directory);
    }
});

it('rejects FIFO persistent file opens before a descriptor can block', function (): void {
    $directory = sys_get_temp_dir() . '/runwire-handle-fifo-' . bin2hex(random_bytes(6));
    expect(mkdir($directory, 0700))->toBeTrue();
    $fifo = $directory . '/blocked';
    expect(posix_mkfifo($fifo, 0600))->toBeTrue();
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $filesystem = new AsyncFileSystem($executor, $directory);
    $calls = 0;

    try {
        $filesystem->open(
            $fifo,
            \Infocyph\Runwire\Filesystem\Enum\FileAccessMode::READ,
            static function (?\Infocyph\Runwire\Filesystem\AsyncFileHandleInterface $handle, ?Throwable $error) use (&$calls): void {
                ++$calls;
                expect($handle)->toBeNull();
                \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
                expect($error->getMessage())->toContain('regular file');
            },
            deadline: RequestDeadline::afterSeconds(1.5, hrtime(true)),
        );
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();
        expect($calls)->toBe(1)->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        unlink($fifo);
        rmdir($directory);
    }
});

it('rejects special-file copy endpoints and replacement while preserving metadata access', function (): void {
    $directory = sys_get_temp_dir() . '/runwire-special-copy-' . bin2hex(random_bytes(6));
    expect(mkdir($directory, 0700))->toBeTrue();
    $fifo = $directory . '/fifo';
    $path = $directory . '/regular';
    expect(posix_mkfifo($fifo, 0600))->toBeTrue();
    file_put_contents($path, 'unchanged');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $files = new AsyncFileSystem($executor, $directory);
    $errors = [];
    $metadata = [];
    $deadline = RequestDeadline::afterSeconds(2.0, hrtime(true));
    try {
        $copy = static function (int $bytes, ?Throwable $error) use (&$errors): void {
            expect($bytes)->toBe(0);
            $errors[] = $error;
        };
        $files->copy($fifo, $path, 1, $copy, deadline: $deadline);
        $files->copy($path, $fifo, 1, $copy, deadline: $deadline);
        $files->replace($fifo, 'changed', static function (bool $value, ?Throwable $error) use (&$errors): void {
            expect($value)->toBeFalse();
            $errors[] = $error;
        }, deadline: $deadline);
        $files->stat($fifo, static function (array $value, ?Throwable $error) use (&$metadata): void {
            expect($error)->toBeNull();
            $metadata = $value;
        }, deadline: $deadline);
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($errors)->toHaveCount(3);
        foreach ($errors as $error) {
            \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
            expect($error->getMessage())->toContain('regular file');
        }
        expect($metadata['mode'] & 0170000)->toBe(0010000)
            ->and(file_get_contents($path))->toBe('unchanged')
            ->and(filetype($fifo))->toBe('fifo')
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
        unlink($fifo);
        unlink($path);
        rmdir($directory);
    }
});
