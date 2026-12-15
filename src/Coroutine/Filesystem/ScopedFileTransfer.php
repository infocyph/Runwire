<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Filesystem;

use Infocyph\Runwire\Coroutine\Network\AsyncConnection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Send and receive bounded file chunks through the existing scoped executor
 * and async TCP connection. This class does not own either resource.
 */
final readonly class ScopedFileTransfer
{
    public const int DEFAULT_CHUNK_BYTES = 16_384;

    public const int MAX_TRANSFER_BYTES = 67_108_864;

    /** Borrow scope-owned file and network endpoints without changing ownership. */
    public function __construct(private ScopedFiles $files, private AsyncConnection $network) {}

    /**
     * Receive a bounded byte range into the existing file at an explicit offset.
     * This operation never truncates or atomically replaces the target.
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function receive(
        string $path,
        int $maxBytes,
        int $offset = 0,
        int $chunkBytes = self::DEFAULT_CHUNK_BYTES,
    ): int {
        return $this->receiveRange(
            fn(string $bytes, int $position): int => $this->files->write($path, $bytes, $position),
            $maxBytes,
            $offset,
            $chunkBytes,
        );
    }

    /**
     * Receive into an existing worker-owned descriptor without reopening its path.
     * The caller retains ownership of the handle and network.
     * @throws \Throwable
     */
    public function receiveToHandle(
        ScopedFileHandle $handle,
        int $maxBytes,
        int $offset = 0,
        int $chunkBytes = self::DEFAULT_CHUNK_BYTES,
    ): int {
        $handle->assertTransferAccess(true);

        return $this->receiveRange($handle->write(...), $maxBytes, $offset, $chunkBytes);
    }

    /**
     * Read file chunks off-loop, respect connection pressure and preserve
     * caller ownership of graceful network closure or reuse.
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function send(
        string $path,
        int $maxBytes,
        int $offset = 0,
        int $chunkBytes = self::DEFAULT_CHUNK_BYTES,
    ): int {
        return $this->sendRange(
            fn(int $length, int $position): string => $this->files->read($path, $length, $position),
            $maxBytes,
            $offset,
            $chunkBytes,
        );
    }

    /**
     * Send from an existing worker-owned descriptor with the same backpressure.
     * The caller retains ownership of the handle and network.
     * @throws \Throwable
     */
    public function sendFromHandle(
        ScopedFileHandle $handle,
        int $maxBytes,
        int $offset = 0,
        int $chunkBytes = self::DEFAULT_CHUNK_BYTES,
    ): int {
        $handle->assertTransferAccess(false);

        return $this->sendRange($handle->read(...), $maxBytes, $offset, $chunkBytes);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validate(int $maxBytes, int $offset, int $chunkBytes): void
    {
        if ($maxBytes < 0 || $maxBytes > self::MAX_TRANSFER_BYTES || $offset < 0
            || $offset > PHP_INT_MAX - $maxBytes
            || $chunkBytes < 1 || $chunkBytes > self::DEFAULT_CHUNK_BYTES) {
            throw new InvalidArgumentException('File transfer size, offset or chunk budget is invalid.');
        }
    }

    /**
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function readLength(int $requested): int
    {
        $available = $this->network->availableWriteBytes();
        if ($available === 0) {
            if ($this->network->drain() !== null) {
                throw new RuntimeException('Network peer closed before file transfer could resume.');
            }
            $available = $this->network->availableWriteBytes();
        }
        if ($available === 0) {
            throw new RuntimeException('Network file transfer has no available send-byte budget.');
        }

        return min($requested, $available);
    }

    /**
     * @param callable(string, int): int $write
     * @throws \Throwable
     */
    private function receiveRange(callable $write, int $maxBytes, int $offset, int $chunkBytes): int
    {
        self::validate($maxBytes, $offset, $chunkBytes);
        $total = 0;

        while ($total < $maxBytes) {
            $bytes = $this->network->receive(min($chunkBytes, $maxBytes - $total));
            if ($bytes === '') {
                break;
            }

            $written = $write($bytes, $offset + $total);
            if ($written !== strlen($bytes)) {
                throw new RuntimeException('Off-loop file write returned incomplete byte count.');
            }
            $total += $written;
        }

        return $total;
    }

    /**
     * @param callable(int, int): string $read
     * @throws \Throwable
     */
    private function sendRange(callable $read, int $maxBytes, int $offset, int $chunkBytes): int
    {
        self::validate($maxBytes, $offset, $chunkBytes);
        $total = 0;

        while ($total < $maxBytes) {
            $length = $this->readLength(min($chunkBytes, $maxBytes - $total));
            $bytes = $read($length, $offset + $total);
            if ($bytes === '') {
                break;
            }

            $write = $this->network->write($bytes);
            if (!$write->accepted()) {
                throw new RuntimeException('Network file transfer exceeded the connection send-byte budget.');
            }

            $total += strlen($bytes);
            if ($write->pressured() && $this->network->drain() !== null) {
                throw new RuntimeException('Network peer closed during file transfer drain.');
            }
        }

        return $total;
    }
}
