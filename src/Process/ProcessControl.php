<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process;

use Closure;
use Infocyph\Runwire\CancellationToken;

/**
 * Optional per-invocation subprocess supervision controls.
 */
final readonly class ProcessControl
{
    /** @var (Closure(): bool)|null */
    private ?Closure $cancelled;

    /**
     * Accept a native token and/or a non-blocking cancellation probe.
     *
     * @param (callable(): bool)|null $cancelled
     */
    public function __construct(
        public ?CancellationToken $token = null,
        ?callable $cancelled = null,
    ) {
        $this->cancelled = $cancelled === null ? null : Closure::fromCallable($cancelled);
    }

    /**
     * Report cancellation, evaluating the caller probe only when needed.
     * @throws \Throwable
     */
    public function isCancelled(?int $now = null): bool
    {
        return ($this->token?->isCancelled($now) ?? false)
            || ($this->cancelled !== null && ($this->cancelled)());
    }
}
