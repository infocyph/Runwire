<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Filesystem;

use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Filesystem\Enum\FileAccessMode;
use Infocyph\Runwire\RequestDeadline;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Explicit bounded filesystem operations on the shared off-loop PHP executor.
 *
 * Independent operations use short-lived worker-local descriptors; open()
 * reserves one worker for a persistent handle. No filesystem syscall runs on
 * the loop thread. The caller owns the borrowed executor and opened handles.
 */
final readonly class AsyncFileSystem implements AsyncFileOperationsInterface
{
    public const int MAX_COPY_BYTES = 67_108_864;

    public const int MAX_OPERATION_BYTES = 1_048_576;

    /**
     * Borrow an off-loop executor; optional root is checked inside each worker operation.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private ProcessExecutor $executor,
        private ?string $rootDirectory = null,
    ) {
        if ($rootDirectory !== null && (!str_starts_with($rootDirectory, '/')
            || strlen($rootDirectory) > 4096 || str_contains($rootDirectory, "\0"))) {
            throw new InvalidArgumentException('Restricted filesystem root must be an absolute Unix path.');
        }
    }

    /**
     * Cancel one queued/active filesystem operation without duplicate callbacks.
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function cancel(int $id): bool
    {
        return $this->executor->cancel($id);
    }

    /**
     * Copy a bounded range on one worker using stable descriptor identity.
     * Existing destination bytes outside the range are retained.
     * @param callable(int, ?Throwable):void $completion
     * @throws \Throwable
     */
    public function copy(
        string $from,
        string $to,
        int $maxBytes,
        callable $completion,
        int $fromOffset = 0,
        int $toOffset = 0,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validatePath($from);
        self::validatePath($to);
        if ($maxBytes < 0 || $maxBytes > self::MAX_COPY_BYTES || $fromOffset < 0 || $toOffset < 0
            || $fromOffset > PHP_INT_MAX - $maxBytes || $toOffset > PHP_INT_MAX - $maxBytes) {
            throw new InvalidArgumentException('Invalid async file copy range.');
        }

        return $this->executor->submit(
            'copy',
            [
                'from_b64' => base64_encode($from),
                'to_b64' => base64_encode($to),
                'root_b64' => $this->rootDirectory === null ? null : base64_encode($this->rootDirectory),
                'length' => $maxBytes,
                'fromOffset' => $fromOffset,
                'toOffset' => $toOffset,
            ],
            static function (mixed $value, ?Throwable $error) use ($completion, $maxBytes): void {
                if ($error !== null || !is_int($value) || $value < 0 || $value > $maxBytes) {
                    $completion(0, $error ?? new RuntimeException('File copy worker returned an invalid byte count.'));

                    return;
                }
                $completion($value, null);
            },
            $token,
            $deadline,
        );
    }

    /**
     * Open one bounded, worker-owned regular-file session.
     * @param callable(?AsyncFileHandleInterface, ?Throwable):void $completion
     * @throws \Throwable
     */
    #[\Override]
    public function open(
        string $path,
        FileAccessMode $mode,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validatePath($path);

        return $this->executor->openFileSession(
            ['path_b64' => base64_encode($path), 'mode' => $mode->value, 'root_b64' => $this->rootDirectory === null ? null : base64_encode($this->rootDirectory)],
            function (mixed $value, ?Throwable $error) use ($completion, $mode): void {
                if ($error !== null || !is_int($value)) {
                    $completion(null, $error ?? new RuntimeException('File worker returned invalid session identity.'));

                    return;
                }
                $completion(new AsyncFileHandle($this->executor, $value, $mode), null);
            },
            $token,
            $deadline,
        );
    }

    /**
     * Read at most 1 MiB from a file offset without blocking the owner loop.
     *
     * @param callable(string, ?Throwable):void $completion
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    #[\Override]
    public function read(
        string $path,
        int $length,
        callable $completion,
        int $offset = 0,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validatePath($path);
        if ($length < 0 || $length > self::MAX_OPERATION_BYTES || $offset < 0 || $offset > PHP_INT_MAX - $length) {
            throw new InvalidArgumentException('Invalid async file read range.');
        }

        return $this->executor->submit(
            'read',
            ['path_b64' => base64_encode($path), 'length' => $length, 'offset' => $offset, 'root_b64' => $this->rootDirectory === null ? null : base64_encode($this->rootDirectory)],
            static function (mixed $value, ?Throwable $error) use ($completion, $length): void {
                if ($error !== null || !is_string($value) || strlen($value) > $length) {
                    $completion('', $error ?? new RuntimeException('File read worker returned invalid bytes.'));

                    return;
                }

                $completion($value, null);
            },
            $token,
            $deadline,
        );
    }

    /**
     * Remove only an authenticated, identity-matching abandoned stage.
     * Call after the originating operation has settled and its worker ownership is drained.
     * An authenticated journal may be removed even if its stage is absent.
     * A false result means the publication outcome remains unknown; the target is never touched.
     * @param callable(bool, ?Throwable):void $completion
     * @throws \Throwable
     */
    public function recoverReplacement(
        string $path,
        string $recoveryKey,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        $this->validateRecovery($path, $recoveryKey);

        return $this->executor->submit(
            'recover_replace',
            [
                'path_b64' => base64_encode($path),
                'root_b64' => base64_encode($this->rootDirectory ?? ''),
                'recoveryKey' => $recoveryKey,
            ],
            static function (mixed $value, ?Throwable $error) use ($completion): void {
                $completion(
                    $error === null && $value === true,
                    $error ?? (is_bool($value) ? null : new RuntimeException('Replacement recovery returned an invalid result.')),
                );
            },
            $token,
            $deadline,
        );
    }

    /**
     * Rename a file using host filesystem semantics; no cross-device promise.
     *
     * @param callable(bool, ?Throwable):void $completion
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    #[\Override]
    public function rename(
        string $from,
        string $to,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validatePath($from);
        self::validatePath($to);

        return $this->executor->submit(
            'rename',
            ['from_b64' => base64_encode($from), 'to_b64' => base64_encode($to), 'root_b64' => $this->rootDirectory === null ? null : base64_encode($this->rootDirectory)],
            static function (mixed $value, ?Throwable $error) use ($completion): void {
                $completion(
                    $error === null && $value === true,
                    $error ?? ($value === true ? null : new RuntimeException('File rename worker returned an invalid result.')),
                );
            },
            $token,
            $deadline,
        );
    }

    /**
     * Opt-in same-directory replacement on a supporting filesystem.
     * The new file is owner-only; existing metadata is not preserved.
     * syncFile requests file fsync before publication, not directory fsync.
     * Cancellation or process death may leave a private stage or an unknown commit outcome.
     *
     * @param callable(bool, ?Throwable):void $completion
     * @throws \Throwable
     */
    public function replace(
        string $path,
        string $bytes,
        callable $completion,
        bool $syncFile = false,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        return $this->submitReplacement($path, $bytes, $completion, $syncFile, $token, $deadline, null);
    }

    /**
     * Opt in to an authenticated stage receipt using a unique caller-retained 32-byte hex key.
     * Requires a stable restricted root. The key must never be reused for another attempt.
     * @param callable(bool, ?Throwable):void $completion
     * @throws \Throwable
     */
    public function replaceRecoverable(
        string $path,
        string $bytes,
        string $recoveryKey,
        callable $completion,
        bool $syncFile = false,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        $this->validateRecovery($path, $recoveryKey);

        return $this->submitReplacement($path, $bytes, $completion, $syncFile, $token, $deadline, $recoveryKey);
    }

    /**
     * Retrieve file metadata with the same cancellation/deadline contract.
     *
     * @param callable(array<string,int>, ?Throwable):void $completion
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    #[\Override]
    public function stat(
        string $path,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validatePath($path);

        return $this->executor->submit(
            'stat',
            ['path_b64' => base64_encode($path), 'root_b64' => $this->rootDirectory === null ? null : base64_encode($this->rootDirectory)],
            static function (mixed $value, ?Throwable $error) use ($completion): void {
                if ($error !== null || !is_array($value)
                    || !is_int($value['size'] ?? null)
                    || !is_int($value['mtime'] ?? null)
                    || !is_int($value['mode'] ?? null)) {
                    $completion([], $error ?? new RuntimeException('File stat worker returned invalid metadata.'));

                    return;
                }

                $completion(['size' => $value['size'], 'mtime' => $value['mtime'], 'mode' => $value['mode']], null);
            },
            $token,
            $deadline,
        );
    }

    /**
     * Remove a file through the worker without following its contents.
     *
     * @param callable(bool, ?Throwable):void $completion
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    #[\Override]
    public function unlink(
        string $path,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validatePath($path);

        return $this->executor->submit(
            'unlink',
            ['path_b64' => base64_encode($path), 'root_b64' => $this->rootDirectory === null ? null : base64_encode($this->rootDirectory)],
            static function (mixed $value, ?Throwable $error) use ($completion): void {
                $completion(
                    $error === null && $value === true,
                    $error ?? ($value === true ? null : new RuntimeException('File unlink worker returned an invalid result.')),
                );
            },
            $token,
            $deadline,
        );
    }

    /**
     * Write a bounded binary chunk at an absolute offset; no implicit truncate.
     *
     * @param callable(int, ?Throwable):void $completion
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    #[\Override]
    public function write(
        string $path,
        string $bytes,
        callable $completion,
        int $offset = 0,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        self::validatePath($path);
        $length = strlen($bytes);
        if ($length > self::MAX_OPERATION_BYTES || $offset < 0 || $offset > PHP_INT_MAX - $length) {
            throw new InvalidArgumentException('Invalid async file write range.');
        }

        return $this->executor->submit(
            'write',
            ['path_b64' => base64_encode($path), 'data' => base64_encode($bytes), 'offset' => $offset, 'root_b64' => $this->rootDirectory === null ? null : base64_encode($this->rootDirectory)],
            static function (mixed $value, ?Throwable $error) use ($completion, $length): void {
                if ($error !== null || !is_int($value) || $value !== $length) {
                    $completion(0, $error ?? new RuntimeException('File write worker returned invalid byte count.'));

                    return;
                }

                $completion($value, null);
            },
            $token,
            $deadline,
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validatePath(string $path): void
    {
        if ($path === '' || str_contains($path, "\0") || strlen($path) > 4096 || str_contains($path, '://')) {
            throw new InvalidArgumentException('Filesystem path is empty, excessive, a stream wrapper or contains NUL.');
        }
    }

    /**
     * @param callable(bool, ?Throwable):void $completion
     * @throws \Throwable
     */
    private function submitReplacement(
        string $path,
        string $bytes,
        callable $completion,
        bool $syncFile,
        ?CancellationToken $token,
        ?RequestDeadline $deadline,
        ?string $recoveryKey,
    ): int {
        self::validatePath($path);
        if (strlen($bytes) > self::MAX_OPERATION_BYTES) {
            throw new InvalidArgumentException('Replacement exceeds the one-operation byte budget.');
        }

        return $this->executor->submit(
            'replace',
            [
                'path_b64' => base64_encode($path),
                'root_b64' => $this->rootDirectory === null ? null : base64_encode($this->rootDirectory),
                'data' => base64_encode($bytes),
                'syncFile' => $syncFile,
                'recoveryKey' => $recoveryKey,
            ],
            static function (mixed $value, ?Throwable $error) use ($completion): void {
                $completion($error === null && $value === true, $error ?? ($value === true ? null : new RuntimeException('Replacement worker returned an invalid result.')));
            },
            $token,
            $deadline,
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function validateRecovery(string $path, string $recoveryKey): void
    {
        self::validatePath($path);
        if ($this->rootDirectory === null || !str_starts_with($path, '/') || preg_match('/\A[a-f0-9]{64}\z/', $recoveryKey) !== 1) {
            throw new InvalidArgumentException('Recoverable replacement requires a restricted root, absolute path and a unique 32-byte hex key.');
        }
    }
}
