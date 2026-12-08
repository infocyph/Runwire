<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor;

use Infocyph\Runwire\Supervisor\Enum\RestartBackoffMode;
use Infocyph\Runwire\Supervisor\Enum\RestartBudgetMode;
use InvalidArgumentException;

/**
 * Defines worker restart budgets and bounded backoff behavior.
 */
final readonly class RestartPolicy
{
    /**
     * Create a worker restart policy.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public int $maxRestarts = 10,
        public float $windowSeconds = 60.0,
        public float $initialBackoffSeconds = 0.05,
        public float $maxBackoffSeconds = 5.0,
        public RestartBudgetMode $budgetMode = RestartBudgetMode::GROUP_ROLLING,
        public RestartBackoffMode $backoffMode = RestartBackoffMode::EXPONENTIAL,
    ) {
        if ($maxRestarts < 0) {
            throw new InvalidArgumentException('Restart budget cannot be negative.');
        }

        if (!is_finite($windowSeconds) || $windowSeconds <= 0) {
            throw new InvalidArgumentException('Restart window must be finite and positive.');
        }

        if (!is_finite($initialBackoffSeconds) || $initialBackoffSeconds < 0) {
            throw new InvalidArgumentException('Initial restart backoff must be finite and non-negative.');
        }

        if (!is_finite($maxBackoffSeconds) || $maxBackoffSeconds < $initialBackoffSeconds) {
            throw new InvalidArgumentException('Maximum restart backoff must be finite and at least the initial backoff.');
        }
    }

    /**
     * Return the bounded backoff delay for a restart attempt.
     */
    public function backoffForAttempt(int $attempt): float
    {
        if ($attempt <= 0 || $this->initialBackoffSeconds === 0.0) {
            return 0.0;
        }

        if ($this->backoffMode === RestartBackoffMode::LINEAR) {
            if ((float) $attempt >= $this->maxBackoffSeconds / $this->initialBackoffSeconds) {
                return $this->maxBackoffSeconds;
            }

            return min($this->maxBackoffSeconds, $this->initialBackoffSeconds * (float) $attempt);
        }

        $exponent = min($attempt - 1, 30);

        return min(
            $this->maxBackoffSeconds,
            $this->initialBackoffSeconds * (2.0 ** (float) $exponent),
        );
    }
}
