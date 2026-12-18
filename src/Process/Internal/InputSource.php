<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Closure;
use Infocyph\Runwire\Exception\ProcessException;

/**
 * Normalizes process stdin from strings, streams, or callable producers.
 */
final class InputSource
{
    private int $bytesProduced = 0;

    private bool $eof = false;

    private int $offset = 0;

    private ?Closure $producer = null;

    /** @var resource|null */
    private mixed $stream = null;

    private ?bool $streamWasBlocked = null;

    private ?string $string = null;

    /**
     * Creates an input source with a maximum produced-byte limit.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function __construct(mixed $input, private readonly int $maxBytes)
    {
        if (is_string($input)) {
            $this->string = $input;

            return;
        }

        if (is_resource($input)) {
            if (get_resource_type($input) !== 'stream') {
                throw new ProcessException('stdin resource must be a stream.');
            }
            $meta = stream_get_meta_data($input);
            if ($meta['stream_type'] === '') {
                throw new ProcessException('stdin resource must be a stream.');
            }

            $this->stream = $input;
            $this->streamWasBlocked = self::blockedState($meta);
            if (!stream_set_blocking($this->stream, false)) {
                throw new ProcessException('Unable to make process stdin stream non-blocking.');
            }

            return;
        }

        if (is_callable($input)) {
            $this->producer = Closure::fromCallable($input);

            return;
        }

        $this->eof = true;
    }

    /** Return bytes acquired from the source, not a guarantee of child consumption. */
    public function bytesProduced(): int
    {
        return $this->bytesProduced;
    }

    /**
     * Restores the original blocking mode of a stream-backed source.
     */
    public function close(): void
    {
        if (is_resource($this->stream) && $this->streamWasBlocked !== null) {
            stream_set_blocking($this->stream, $this->streamWasBlocked);
        }
    }

    /**
     * Reports whether the input source has reached end-of-input.
     */
    public function eof(): bool
    {
        return $this->eof;
    }

    /**
     * Reports whether the input is backed by a stream resource.
     */
    public function isResource(): bool
    {
        return is_resource($this->stream);
    }

    /**
     * Pulls up to the requested number of stdin bytes.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function pull(int $maxBytes): ?string
    {
        if ($maxBytes <= 0) {
            throw new ProcessException('stdin pull size must be positive.');
        }
        if ($this->eof) {
            return null;
        }

        $chunk = $this->read($maxBytes);
        if ($chunk === null) {
            $this->eof = true;

            return null;
        }

        if ($chunk === '') {
            return '';
        }

        $length = strlen($chunk);
        if ($length > $this->maxBytes - $this->bytesProduced) {
            throw new ProcessException('stdin exceeds the process policy byte limit.');
        }
        $this->bytesProduced += $length;

        return $chunk;
    }

    /**
     * @return resource
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function resource(): mixed
    {
        if (!is_resource($this->stream)) {
            throw new ProcessException('stdin source is not backed by a stream resource.');
        }

        return $this->stream;
    }

    /**
     * Write a pending input chunk; null means the child closed its input pipe.
     * @param resource $pipe
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function write(mixed $pipe, string $buffer): ?int
    {
        $closed = false;
        $retry = false;
        set_error_handler(static function (int $severity, string $message) use (&$closed, &$retry): bool {
            if ($severity !== E_WARNING && $severity !== E_NOTICE) {
                return false;
            }
            if (str_contains($message, 'Broken pipe')) {
                $closed = true;
            } elseif (str_contains($message, 'Interrupted system call') || str_contains($message, 'Resource temporarily unavailable')) {
                $retry = true;
            } else {
                throw new ProcessException('Unable to write child-process input.');
            }

            return true;
        }, E_WARNING | E_NOTICE);

        try {
            $written = fwrite($pipe, $buffer);
        } finally {
            restore_error_handler();
        }
        if ($closed) {
            return null;
        }
        if ($written === false) {
            if ($retry) {
                return 0;
            }

            throw new ProcessException('Unable to write child-process input.');
        }

        return $written;
    }

    /** @param array<string, mixed> $metadata */
    private static function blockedState(array $metadata): ?bool
    {
        $blocked = $metadata['blocked'] ?? null;

        return is_bool($blocked) ? $blocked : null;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function read(int $maxBytes): ?string
    {
        if ($this->string !== null) {
            return $this->readString($maxBytes);
        }
        if (is_resource($this->stream)) {
            return $this->readStream($maxBytes);
        }
        if ($this->producer !== null) {
            return $this->readProducer($maxBytes);
        }

        return null;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function readProducer(int $maxBytes): ?string
    {
        if ($this->producer === null) {
            return null;
        }
        $chunk = ($this->producer)($maxBytes);
        if ($chunk === null || $chunk === '') {
            return null;
        }
        if (!is_string($chunk)) {
            throw new ProcessException('stdin producer must return a string, empty string or null.');
        }
        if (strlen($chunk) > $maxBytes) {
            throw new ProcessException('stdin producer returned a chunk larger than requested.');
        }

        return $chunk;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function readStream(int $maxBytes): ?string
    {
        if (!is_resource($this->stream)) {
            return null;
        }
        $length = max(1, $maxBytes);
        $chunk = fread($this->stream, $length);
        if ($chunk === false) {
            throw new ProcessException('Unable to read process stdin stream.');
        }
        if ($chunk === '' && feof($this->stream)) {
            return null;
        }

        return $chunk;
    }

    private function readString(int $maxBytes): ?string
    {
        if ($this->string === null || $this->offset >= strlen($this->string)) {
            return null;
        }
        $chunk = substr($this->string, $this->offset, $maxBytes);
        $this->offset += strlen($chunk);

        return $chunk;
    }
}
