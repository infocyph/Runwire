<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Filesystem;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Filesystem\Internal\ScopedFileAwait;
use Infocyph\Runwire\Filesystem\AsyncFileHandle;
use Infocyph\Runwire\Filesystem\AsyncFileSystem;
use Infocyph\Runwire\Filesystem\Enum\FileAccessMode;
use Infocyph\Runwire\RequestDeadline;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Fiber-facing filesystem operations via the same bounded off-loop executor.
 *
 * The facade borrows AsyncFileSystem and automatically passes its scope's
 * cancellation owner through every blocking-worker operation.
 */
final readonly class ScopedFiles
{
    public const int DEFAULT_CHUNK_BYTES = ScopedFileTransfer::DEFAULT_CHUNK_BYTES;

    public const int MAX_TRANSFER_BYTES = ScopedFileTransfer::MAX_TRANSFER_BYTES;

    private ScopedFileAwait $awaiter;

    /**
     * Borrow the shared filesystem executor and its active coroutine scope.
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function __construct(private AsyncFileSystem $files, private CoroutineScope $scope)
    {
        $this->scope->cancellation()->throwIfCancelled();
        $this->awaiter = new ScopedFileAwait($files, $scope);
    }

    /**
     * Copy a bounded range using one worker and stable source/destination descriptors.
     * @throws \Throwable
     */
    public function copy(
        string $from,
        string $to,
        int $maxBytes,
        int $fromOffset = 0,
        int $toOffset = 0,
        ?RequestDeadline $deadline = null,
    ): int {
        $this->awaiter->checkDeadline($deadline);
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->copy(
                $from,
                $to,
                $maxBytes,
                $complete,
                $fromOffset,
                $toOffset,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_int($result)) {
            throw new LogicException('Scoped file copy returned an invalid byte count.');
        }

        return $result;
    }

    /**
     * Open a persistent worker-owned descriptor and register scope-owned cleanup.
     * @throws \Throwable
     */
    public function open(string $path, FileAccessMode $mode, ?RequestDeadline $deadline = null): ScopedFileHandle
    {
        $this->awaiter->checkDeadline($deadline);
        $handle = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->open(
                $path,
                $mode,
                $complete,
                $this->scope->cancellation(),
                $deadline,
            ),
            static function (mixed $abandoned): void {
                if ($abandoned instanceof AsyncFileHandle) {
                    $abandoned->close();
                }
            },
        );
        if (!$handle instanceof AsyncFileHandle) {
            throw new LogicException('Scoped file open returned an invalid handle.');
        }

        try {
            return new ScopedFileHandle($handle, $this->scope, $this->awaiter);
        } catch (Throwable $error) {
            try {
                $handle->close();
            } catch (Throwable) {
                // Preserve the scope ownership registration failure.
            }

            throw $error;
        }
    }

    /**
     * Await a bounded binary file read without blocking the owning reactor.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function read(
        string $path,
        int $length,
        int $offset = 0,
        ?RequestDeadline $deadline = null,
    ): string {
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->read(
                $path,
                $length,
                $complete,
                $offset,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_string($result)) {
            throw new LogicException('Scoped file read returned an invalid response.');
        }

        return $result;
    }

    /**
     * Read one bounded chunk at a time, stopping at EOF or the byte ceiling.
     * The consumer receives the bytes and their absolute file offset; it may suspend.
     * Each chunk reopens the path, so this is not a stable file snapshot.
     *
     * @param callable(string, int): void $consume
     * @throws \Throwable
     */
    public function readChunks(
        string $path,
        int $maxBytes,
        callable $consume,
        int $offset = 0,
        int $chunkBytes = self::DEFAULT_CHUNK_BYTES,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validateRange($maxBytes, $offset);
        if ($chunkBytes < 1 || $chunkBytes > AsyncFileSystem::MAX_OPERATION_BYTES) {
            throw new InvalidArgumentException('Scoped file chunk size is outside the operation budget.');
        }

        $total = 0;
        while ($total < $maxBytes) {
            $this->awaiter->checkDeadline($deadline);
            $bytes = $this->read($path, min($chunkBytes, $maxBytes - $total), $offset + $total, $deadline);
            if ($bytes === '') {
                break;
            }
            $consume($bytes, $offset + $total);
            $total += strlen($bytes);
        }

        return $total;
    }

    /**
     * Recover a verified abandoned stage after the originating worker has drained.
     * False means no verified stage was removed, not a publication outcome.
     * @throws \Throwable
     */
    public function recoverReplacement(string $path, string $recoveryKey, ?RequestDeadline $deadline = null): bool
    {
        $this->awaiter->checkDeadline($deadline);
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->recoverReplacement(
                $path,
                $recoveryKey,
                $complete,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_bool($result)) {
            throw new LogicException('Scoped replacement recovery returned an invalid result.');
        }

        return $result;
    }

    /**
     * Await a rename with explicit filesystem semantics and no atomicity claim.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function rename(string $from, string $to, ?RequestDeadline $deadline = null): bool
    {
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->rename(
                $from,
                $to,
                $complete,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_bool($result)) {
            throw new LogicException('Scoped file rename returned an invalid result.');
        }

        return $result;
    }

    /**
     * Publish an owner-only replacement on a supporting filesystem.
     * Cancellation after dispatch may leave an unknown publication outcome.
     * @throws \Throwable
     */
    public function replace(
        string $path,
        string $bytes,
        bool $syncFile = false,
        ?RequestDeadline $deadline = null,
    ): bool {
        $this->awaiter->checkDeadline($deadline);
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->replace(
                $path,
                $bytes,
                $complete,
                $syncFile,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_bool($result)) {
            throw new LogicException('Scoped file replacement returned an invalid result.');
        }

        return $result;
    }

    /**
     * Publish with an application-retained, single-use recovery key.
     * @throws \Throwable
     */
    public function replaceRecoverable(
        string $path,
        string $bytes,
        string $recoveryKey,
        bool $syncFile = false,
        ?RequestDeadline $deadline = null,
    ): bool {
        $this->awaiter->checkDeadline($deadline);
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->replaceRecoverable(
                $path,
                $bytes,
                $recoveryKey,
                $complete,
                $syncFile,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_bool($result)) {
            throw new LogicException('Scoped recoverable replacement returned an invalid result.');
        }

        return $result;
    }

    /**
     * Await bounded metadata stat in the existing scope.
     *
     * @return array{size:int,mtime:int,mode:int}
     * @throws \LogicException
     * @throws \Throwable
     */
    public function stat(string $path, ?RequestDeadline $deadline = null): array
    {
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->stat(
                $path,
                $complete,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_array($result)
            || !is_int($result['size'] ?? null)
            || !is_int($result['mtime'] ?? null)
            || !is_int($result['mode'] ?? null)) {
            throw new LogicException('Scoped file stat returned invalid metadata.');
        }

        return ['size' => $result['size'], 'mtime' => $result['mtime'], 'mode' => $result['mode']];
    }

    /**
     * Await a bounded worker-local unlink.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function unlink(string $path, ?RequestDeadline $deadline = null): bool
    {
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->unlink(
                $path,
                $complete,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_bool($result)) {
            throw new LogicException('Scoped file unlink returned an invalid result.');
        }

        return $result;
    }

    /**
     * Await a bounded binary file write at the supplied absolute offset.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function write(
        string $path,
        string $bytes,
        int $offset = 0,
        ?RequestDeadline $deadline = null,
    ): int {
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->files->write(
                $path,
                $bytes,
                $complete,
                $offset,
                $this->scope->cancellation(),
                $deadline,
            ),
        );
        if (!is_int($result)) {
            throw new LogicException('Scoped file write returned an invalid response.');
        }

        return $result;
    }

    /**
     * Write nonempty binary chunks sequentially, without truncation.
     * Invalid or oversized later chunks fail before their write; prior chunks remain written.
     *
     * @param iterable<mixed> $chunks
     * @throws \Throwable
     */
    public function writeChunks(
        string $path,
        iterable $chunks,
        int $maxBytes,
        int $offset = 0,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validateRange($maxBytes, $offset);
        $total = 0;
        foreach ($chunks as $bytes) {
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > min(AsyncFileSystem::MAX_OPERATION_BYTES, $maxBytes - $total)) {
                throw new InvalidArgumentException('Scoped file chunk is empty, invalid or exceeds the remaining byte budget.');
            }
            $this->awaiter->checkDeadline($deadline);
            $total += $this->write($path, $bytes, $offset + $total, $deadline);
        }

        return $total;
    }

    /** @throws \InvalidArgumentException */
    private static function validateRange(int $maxBytes, int $offset): void
    {
        if ($maxBytes < 0 || $maxBytes > self::MAX_TRANSFER_BYTES || $offset < 0 || $offset > PHP_INT_MAX - $maxBytes) {
            throw new InvalidArgumentException('Scoped file transfer range is outside the byte budget.');
        }
    }
}
