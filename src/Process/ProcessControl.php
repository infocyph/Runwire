<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process;

use Closure;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Internal\MonotonicTime;
use InvalidArgumentException;

/**
 * Optional per-invocation subprocess supervision controls.
 */
final readonly class ProcessControl
{
    /** @var (Closure(): bool)|null */
    private ?Closure $cancelled;

    /** @var (Closure(): bool)|null */
    public ?Closure $heartbeat;

    public ?int $heartbeatIntervalNanoseconds;

    public ?int $idleTimeoutNanoseconds;

    /**
     * Accept a native token and/or a non-blocking cancellation probe.
     *
     * @param (callable(): bool)|null $cancelled
     * @param (callable(): bool)|null $heartbeat Return false on lease loss.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function __construct(
        public ?CancellationToken $token = null,
        ?callable $cancelled = null,
        ?callable $heartbeat = null,
        float $heartbeatIntervalSeconds = 1.0,
        ?float $idleTimeoutSeconds = null,
        public bool $handleSignals = false,
        public bool $unlimitedTimeout = false,
        public ?int $streamLimitBytes = null,
        public bool $unlimitedStreaming = false,
    ) {
        if (($streamLimitBytes !== null && $streamLimitBytes < 0) || ($unlimitedStreaming && $streamLimitBytes !== null)) {
            throw new InvalidArgumentException('Select a non-negative stream ceiling or unlimited streaming, not both.');
        }
        $this->cancelled = $cancelled === null ? null : Closure::fromCallable($cancelled);
        if (!is_finite($heartbeatIntervalSeconds) || $heartbeatIntervalSeconds <= 0.0) {
            throw new InvalidArgumentException('Heartbeat interval must be finite and positive.');
        }
        if ($idleTimeoutSeconds !== null && (!is_finite($idleTimeoutSeconds) || $idleTimeoutSeconds <= 0.0)) {
            throw new InvalidArgumentException('Idle timeout must be finite and positive.');
        }
        $this->idleTimeoutNanoseconds = $idleTimeoutSeconds === null
            ? null
            : MonotonicTime::secondsToNanoseconds($idleTimeoutSeconds, true);
        $this->heartbeat = $heartbeat === null ? null : Closure::fromCallable($heartbeat);
        $this->heartbeatIntervalNanoseconds = $heartbeat === null
            ? null
            : MonotonicTime::secondsToNanoseconds($heartbeatIntervalSeconds, true);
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
