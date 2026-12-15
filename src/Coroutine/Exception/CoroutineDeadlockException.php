<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Exception;

use Infocyph\Runwire\Coroutine\CoroutineDiagnosticsSnapshot;
use RuntimeException;

/**
 * Signals that the coroutine scheduler is idle while live tasks remain.
 */
final class CoroutineDeadlockException extends RuntimeException
{
    private ?CoroutineDiagnosticsSnapshot $snapshot = null;

    /**
     * Creates an exception describing the remaining live task count.
     */
    public function __construct(public readonly int $liveTasks)
    {
        parent::__construct(sprintf(
            'Coroutine scheduler became idle with %d live task(s).',
            $liveTasks,
        ));
    }

    /** Capture only immutable aggregate diagnostics, never task or Fiber references. */
    public static function fromSnapshot(CoroutineDiagnosticsSnapshot $snapshot): self
    {
        $exception = new self($snapshot->activeTasks);
        $exception->snapshot = $snapshot;

        return $exception;
    }

    /** Return the scheduler state sampled before cancellation, when available. */
    public function diagnostics(): ?CoroutineDiagnosticsSnapshot
    {
        return $this->snapshot;
    }
}
