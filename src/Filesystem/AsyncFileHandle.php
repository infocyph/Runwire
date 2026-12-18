<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Filesystem;

use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Filesystem\Enum\FileAccessMode;
use Infocyph\Runwire\RequestDeadline;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/** Unique session-bound file handle; no PHP stream resource escapes IPC. */
final class AsyncFileHandle implements AsyncFileHandleInterface
{
    private bool $closed = false;

    /**
     * @internal Created only by AsyncFileSystem::open().
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly ProcessExecutor $executor,
        private readonly int $workerId,
        private readonly FileAccessMode $accessMode,
    ) {
        if ($workerId < 1) {
            throw new InvalidArgumentException('File session identifier must be positive.');
        }
    }

    /**
     * Best-effort cleanup if a caller discards an unclosed handle.
     * Explicit close revokes the session; executor drain or shutdown completes cleanup.
     */
    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Destructors must not throw during exception or process unwinding.
        }
    }

    /**
     * Validate descriptor access and current executor ownership before external I/O.
     * @internal
     * @throws \LogicException
     */
    public function assertTransferAccess(bool $write): void
    {
        if ($this->closed) {
            throw new LogicException('File session is closed.');
        }
        if ($write ? !$this->accessMode->canWrite() : !$this->accessMode->canRead()) {
            throw new LogicException('File session mode forbids the requested transfer.');
        }
        $this->executor->assertFileSessionAvailable($this->workerId);
    }

    /** @throws \Throwable */
    #[\Override]
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->executor->releaseFileSession($this->workerId);
    }

    /**
     * Flush PHP buffers; durable=true additionally requests native fsync().
     * This does not sync the containing directory or promise crash-atomic replacement.
     * @param callable(bool, ?Throwable):void $completion
     * @throws \Throwable
     */
    public function flush(
        callable $completion,
        bool $durable = false,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        if (!$this->accessMode->canWrite()) {
            throw new LogicException('File session mode forbids flushing.');
        }

        return $this->submit($durable ? 'file_sync' : 'file_flush', [], static function (mixed $value, ?Throwable $error) use ($completion): void {
            $completion($error === null && $value === true, $error ?? ($value === true ? null : new RuntimeException('File session flush failed.')));
        }, $token, $deadline);
    }

    /** Return the mode authorized at descriptor creation. */
    #[\Override]
    public function mode(): FileAccessMode
    {
        return $this->accessMode;
    }

    /**
     * @param callable(string, ?Throwable):void $completion
     * @throws \Throwable
     */
    #[\Override]
    public function read(
        int $length,
        callable $completion,
        int $offset = 0,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        if (!$this->accessMode->canRead()) {
            throw new LogicException('File session mode forbids reading.');
        }
        self::validateRange($length, $offset);

        return $this->submit('file_read', ['length' => $length, 'offset' => $offset], static function (mixed $value, ?Throwable $error) use ($completion, $length): void {
            if ($error !== null || !is_string($value) || strlen($value) > $length) {
                $completion('', $error ?? new RuntimeException('File session returned invalid bytes.'));

                return;
            }
            $completion($value, null);
        }, $token, $deadline);
    }

    /**
     * @param callable(array<string,int>, ?Throwable):void $completion
     * @throws \Throwable
     */
    #[\Override]
    public function stat(
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        return $this->submit('file_stat', [], static function (mixed $value, ?Throwable $error) use ($completion): void {
            if ($error !== null || !is_array($value) || !is_int($value['size'] ?? null)
                || !is_int($value['mtime'] ?? null) || !is_int($value['mode'] ?? null)) {
                $completion([], $error ?? new RuntimeException('File session returned invalid metadata.'));

                return;
            }
            $completion(['size' => $value['size'], 'mtime' => $value['mtime'], 'mode' => $value['mode']], null);
        }, $token, $deadline);
    }

    /**
     * @param callable(int, ?Throwable):void $completion
     * @throws \Throwable
     */
    #[\Override]
    public function write(
        string $bytes,
        callable $completion,
        int $offset = 0,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        if (!$this->accessMode->canWrite()) {
            throw new LogicException('File session mode forbids writing.');
        }
        $length = strlen($bytes);
        self::validateRange($length, $offset);

        return $this->submit('file_write', ['data' => base64_encode($bytes), 'offset' => $offset], static function (mixed $value, ?Throwable $error) use ($completion, $length): void {
            if ($error !== null || $value !== $length) {
                $completion(0, $error ?? new RuntimeException('File session returned an incomplete write.'));

                return;
            }
            $completion($length, null);
        }, $token, $deadline);
    }

    /** @throws \InvalidArgumentException */
    private static function validateRange(int $length, int $offset): void
    {
        if ($length < 0 || $length > AsyncFileSystem::MAX_OPERATION_BYTES || $offset < 0 || $offset > PHP_INT_MAX - $length) {
            throw new InvalidArgumentException('Invalid file session byte range.');
        }
    }

    /**
     * @param array<string,mixed> $arguments
     * @param callable(mixed, ?Throwable):void $completion
     * @throws \Throwable
     */
    private function submit(string $operation, array $arguments, callable $completion, ?CancellationToken $token, ?RequestDeadline $deadline): int
    {
        if ($this->closed) {
            throw new LogicException('File session is closed.');
        }

        return $this->executor->submitFileSession($this->workerId, $operation, $arguments, $completion, $token, $deadline);
    }
}
