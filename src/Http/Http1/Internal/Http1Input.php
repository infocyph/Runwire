<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http1\Internal;

use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Internal\ByteQueue;

/**
 * Buffers and slices HTTP/1.1 bytes from a network connection.
 */
final readonly class Http1Input
{
    private ByteQueue $buffer;

    /**
     * Create an input reader for the supplied connection.
     */
    public function __construct(private Connection $connection)
    {
        $this->buffer = new ByteQueue($connection->bufferBudget());
    }

    /**
     * Return all currently available buffered and connection bytes.
     */
    public function availableBytes(): int
    {
        return $this->buffer->bytes() + $this->connection->receivedBytes();
    }

    /**
     * Return the number of bytes retained in the local line buffer.
     */
    public function bufferedBytes(): int
    {
        return $this->buffer->bytes();
    }

    /**
     * Release bytes retained by the HTTP input owner.
     */
    public function clear(): void
    {
        $this->buffer->clear();
    }

    /**
     * Read a field-section line and enforce the aggregate byte and field limits.
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function readFieldLine(Http1Limits $limits, int &$bytes, int &$count, string $kind): ?string
    {
        $line = $this->readLine($limits->maxHeaderLineBytes, 431);
        if ($line === null) {
            return null;
        }
        $bytes += strlen($line) + 2;
        if ($bytes > $limits->maxHeaderBytes) {
            throw new ParseFailure(431, sprintf('Request %ss exceed configured byte limit.', $kind));
        }
        if ($line !== '' && ++$count > $limits->maxHeaderCount) {
            throw new ParseFailure(431, sprintf('Request %s count exceeds configured limit.', $kind));
        }

        return $line;
    }

    /**
     * Read one CRLF-terminated line within the configured limit.
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function readLine(int $maxBytes, int $tooLongStatus): ?string
    {
        while (true) {
            $position = $this->buffer->firstCrlfOffset();
            if ($position !== null) {
                return $this->takeLine($position, $maxBytes, $tooLongStatus);
            }

            $length = $this->remainingLineRead($maxBytes, $tooLongStatus);

            if ($this->connection->receivedBytes() === 0) {
                return null;
            }

            $chunk = $this->connection->read($length);
            if ($chunk === '') {
                return null;
            }

            // Connection::read() released this exact reservation from the shared
            // worker budget; the input queue immediately assumes ownership.
            $this->buffer->append($chunk);
        }
    }

    /**
     * Consume up to the requested number of bytes.
     * @throws \InvalidArgumentException
     */
    public function take(int $bytes): string
    {
        if ($bytes <= 0) {
            return '';
        }

        $fromBuffer = min($bytes, $this->buffer->bytes());
        $data = $fromBuffer > 0 ? $this->buffer->read($fromBuffer) : '';
        $remaining = $bytes - $fromBuffer;
        if ($remaining > 0) {
            $data .= $this->connection->read($remaining);
        }

        return $data;
    }

    /**
     * Allow exactly one extra CR byte while waiting for the LF delimiter.
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     */
    private function remainingLineRead(int $maxBytes, int $tooLongStatus): int
    {
        $remaining = $maxBytes - $this->buffer->bytes();
        if ($remaining < 0 && ($remaining !== -1 || !str_ends_with($this->buffer->peek(), "\r"))) {
            throw new ParseFailure($tooLongStatus, 'HTTP line exceeds configured limit.');
        }

        return min(4_094, $remaining) + 2;
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http1\Internal\ParseFailure
     * @throws \InvalidArgumentException
     */
    private function takeLine(int $position, int $maxBytes, int $tooLongStatus): string
    {
        if ($position > $maxBytes) {
            throw new ParseFailure($tooLongStatus, 'HTTP line exceeds configured limit.');
        }
        $line = $this->buffer->read($position);
        $this->buffer->discard(2);

        return $line;
    }
}
