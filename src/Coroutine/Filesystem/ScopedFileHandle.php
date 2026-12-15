<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Filesystem;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Filesystem\Internal\ScopedFileAwait;
use Infocyph\Runwire\Filesystem\AsyncFileHandle;
use Infocyph\Runwire\Filesystem\Enum\FileAccessMode;
use Infocyph\Runwire\RequestDeadline;
use LogicException;

/** Persistent worker-local descriptor owned by the creating coroutine scope. */
final class ScopedFileHandle
{
    private readonly int $shutdownId;

    private bool $closed = false;

    /**
     * @internal
     * @throws \Throwable
     */
    public function __construct(
        private readonly AsyncFileHandle $handle,
        private readonly CoroutineScope $scope,
        private readonly ScopedFileAwait $awaiter,
    ) {
        $this->shutdownId = $scope->registerShutdown($this->close(...));
    }

    /**
     * Check local descriptor and task ownership before consuming network bytes.
     * A worker may still fail after this preflight; dispatched transfer is not transactional.
     * @internal
     * @throws \Throwable
     */
    public function assertTransferAccess(bool $write): void
    {
        $this->scope->assertActiveTask();
        if ($this->closed) {
            throw new LogicException('File session is closed.');
        }
        $mode = $this->handle->mode();
        if ($write ? !$mode->canWrite() : !$mode->canRead()) {
            throw new LogicException('File session mode forbids the requested transfer.');
        }
    }

    /**
     * Revoke the descriptor immediately; worker cleanup completes off-loop.
     * @throws \Throwable
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->scope->unregisterShutdown($this->shutdownId);
        $this->handle->close();
    }

    /**
     * Flush the existing descriptor; optionally request native file fsync.
     * @throws \Throwable
     */
    public function flush(bool $durable = false, ?RequestDeadline $deadline = null): bool
    {
        $this->awaiter->checkDeadline($deadline);
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->handle->flush($complete, $durable, $this->scope->cancellation(), $deadline),
        );
        if (!is_bool($result)) {
            throw new LogicException('Scoped file flush returned an invalid result.');
        }

        return $result;
    }

    /** Return the access mode of the owned descriptor. */
    public function mode(): FileAccessMode
    {
        return $this->handle->mode();
    }

    /** @throws \Throwable */
    public function read(int $length, int $offset = 0, ?RequestDeadline $deadline = null): string
    {
        $this->awaiter->checkDeadline($deadline);
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->handle->read($length, $complete, $offset, $this->scope->cancellation(), $deadline),
        );
        if (!is_string($result)) {
            throw new LogicException('Scoped file handle read returned invalid bytes.');
        }

        return $result;
    }

    /**
     * @return array{size:int,mtime:int,mode:int}
     * @throws \Throwable
     */
    public function stat(?RequestDeadline $deadline = null): array
    {
        $this->awaiter->checkDeadline($deadline);
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->handle->stat($complete, $this->scope->cancellation(), $deadline),
        );
        if (!is_array($result)
            || !is_int($result['size'] ?? null)
            || !is_int($result['mtime'] ?? null)
            || !is_int($result['mode'] ?? null)) {
            throw new LogicException('Scoped file handle stat returned invalid metadata.');
        }

        return ['size' => $result['size'], 'mtime' => $result['mtime'], 'mode' => $result['mode']];
    }

    /** @throws \Throwable */
    public function write(string $bytes, int $offset = 0, ?RequestDeadline $deadline = null): int
    {
        $this->awaiter->checkDeadline($deadline);
        $result = $this->awaiter->wait(
            fn(callable $complete): int => $this->handle->write($bytes, $complete, $offset, $this->scope->cancellation(), $deadline),
        );
        if (!is_int($result)) {
            throw new LogicException('Scoped file handle write returned an invalid count.');
        }

        return $result;
    }
}
