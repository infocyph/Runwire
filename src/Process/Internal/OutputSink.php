<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Closure;
use Infocyph\Runwire\Process\Enum\IoMode;

/**
 * Collects or streams child-process output while tracking truncation.
 */
final class OutputSink
{
    private int $bytes = 0;

    private string $capture = '';

    private bool $truncated = false;

    /**
     * Creates an output sink for the selected I/O mode.
     */
    public function __construct(
        public readonly IoMode $mode,
        private readonly ?Closure $consumer,
    ) {}

    /**
     * Returns the total number of output bytes observed.
     */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * Returns the retained output for a capturing mode.
     */
    public function capture(): string
    {
        return $this->capture;
    }

    /**
     * Consumes an output chunk and records the accepted prefix.
     */
    public function consume(string $chunk, int $acceptedBytes, ?int $streamAcceptedBytes = null): void
    {
        $length = strlen($chunk);
        $this->bytes += min($length, PHP_INT_MAX - $this->bytes);

        $streamBytes = $streamAcceptedBytes ?? $acceptedBytes;
        if ($acceptedBytes < $length || $streamBytes < $length) {
            $this->truncated = true;
        }
        if ($acceptedBytes > 0 && ($this->mode === IoMode::CAPTURE || $this->mode === IoMode::CAPTURE_AND_STREAM)) {
            $this->capture .= $acceptedBytes === $length ? $chunk : substr($chunk, 0, $acceptedBytes);
        }
        if ($streamBytes > 0 && ($this->mode === IoMode::STREAM || $this->mode === IoMode::CAPTURE_AND_STREAM) && $this->consumer !== null) {
            ($this->consumer)($streamBytes === $length ? $chunk : substr($chunk, 0, $streamBytes));
        }
    }

    /**
     * Reports whether any observed output was truncated.
     */
    public function truncated(): bool
    {
        return $this->truncated;
    }
}
