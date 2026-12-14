<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor;

use Closure;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Runtime\AdmissionPolicy;
use Infocyph\Runwire\Supervisor\Enum\RestartBudgetMode;
use Infocyph\Runwire\Supervisor\Enum\WorkerRole;
use InvalidArgumentException;
use OverflowException;

/**
 * Defines one supervised worker group and its restart, recycle, admission, and identity policies.
 */
final readonly class WorkerGroup
{
    private const int MAX_WORKERS = 1_024;

    /** @var Closure(WorkerContext): void */
    public Closure $bootstrap;

    public bool $reloadable;

    /**
     * Create a worker group definition; positive maxRssBytes enables native Linux idle-worker recycling.
     *
     * @param callable(WorkerContext): void $bootstrap
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    public function __construct(
        public string $name,
        public int $count,
        callable $bootstrap,
        public RestartPolicy $restartPolicy = new RestartPolicy(),
        public WorkerRecyclePolicy $recyclePolicy = new WorkerRecyclePolicy(),
        public AdmissionPolicy $admissionPolicy = new AdmissionPolicy(),
        public PrivilegeDropPolicy $privilegeDropPolicy = new PrivilegeDropPolicy(),
        public bool $automaticReady = true,
        public float $readyTimeoutSeconds = 10.0,
        public float $shutdownTimeoutSeconds = 10.0,
        ?bool $reloadable = null,
        public WorkerRole $role = WorkerRole::CUSTOM,
        public int $maxRssBytes = 0,
    ) {
        if ($name === '' || strlen($name) > 128 || preg_match('/^[A-Za-z0-9._:-]+$/D', $name) !== 1) {
            throw new InvalidArgumentException('Worker group name must be 1-128 safe identifier characters.');
        }

        if ($count < 1 || $count > self::MAX_WORKERS) {
            throw new InvalidArgumentException(sprintf(
                'Worker count must be between 1 and %d.',
                self::MAX_WORKERS,
            ));
        }

        if (!is_finite($readyTimeoutSeconds) || $readyTimeoutSeconds <= 0) {
            throw new InvalidArgumentException('Worker ready timeout must be finite and positive.');
        }

        if (!is_finite($shutdownTimeoutSeconds) || $shutdownTimeoutSeconds <= 0) {
            throw new InvalidArgumentException('Worker shutdown timeout must be finite and positive.');
        }

        try {
            $now = MonotonicTime::nowNanoseconds();
            MonotonicTime::deadlineAfterSeconds($now, $readyTimeoutSeconds);
            MonotonicTime::deadlineAfterSeconds($now, $shutdownTimeoutSeconds + 2.0);
            MonotonicTime::deadlineAfterSeconds($now, $restartPolicy->backoffForAttempt($restartPolicy->maxRestarts));
            if ($restartPolicy->budgetMode === RestartBudgetMode::GROUP_ROLLING) {
                MonotonicTime::secondsToNanoseconds($restartPolicy->windowSeconds);
            }
        } catch (OverflowException $error) {
            throw new InvalidArgumentException('Worker timing exceeds the representable monotonic deadline.', previous: $error);
        }

        if ($maxRssBytes < 0 || ($maxRssBytes > 0 && PHP_OS_FAMILY !== 'Linux')) {
            throw new InvalidArgumentException('Native RSS recycling requires a nonnegative limit and Linux when enabled.');
        }
        $privilegeDropPolicy->assertSupported();

        $closure = Closure::fromCallable($bootstrap);
        $this->bootstrap = $closure;
        $this->reloadable = $reloadable ?? $role->defaultReloadable();
    }

    /**
     * Create a worker group from a callback factory.
     *
     * @param callable(WorkerContext): void $factory
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    public static function callbacks(
        string $name,
        int $count,
        callable $factory,
        ?RestartPolicy $restartPolicy = null,
        ?WorkerRecyclePolicy $recyclePolicy = null,
        ?AdmissionPolicy $admissionPolicy = null,
        ?PrivilegeDropPolicy $privilegeDropPolicy = null,
        bool $automaticReady = true,
        float $readyTimeoutSeconds = 10.0,
        float $shutdownTimeoutSeconds = 10.0,
        ?bool $reloadable = null,
        WorkerRole $role = WorkerRole::CUSTOM,
        int $maxRssBytes = 0,
    ): self {
        return new self(
            name: $name,
            count: $count,
            bootstrap: $factory,
            restartPolicy: $restartPolicy ?? new RestartPolicy(),
            recyclePolicy: $recyclePolicy ?? new WorkerRecyclePolicy(),
            admissionPolicy: $admissionPolicy ?? new AdmissionPolicy(),
            privilegeDropPolicy: $privilegeDropPolicy ?? new PrivilegeDropPolicy(),
            automaticReady: $automaticReady,
            readyTimeoutSeconds: $readyTimeoutSeconds,
            shutdownTimeoutSeconds: $shutdownTimeoutSeconds,
            reloadable: $reloadable,
            role: $role,
            maxRssBytes: $maxRssBytes,
        );
    }

    /**
     * Return the same immutable worker group contract with a new live slot count.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    public function withCount(int $count): self
    {
        return new self(
            name: $this->name,
            count: $count,
            bootstrap: $this->bootstrap,
            restartPolicy: $this->restartPolicy,
            recyclePolicy: $this->recyclePolicy,
            admissionPolicy: $this->admissionPolicy,
            privilegeDropPolicy: $this->privilegeDropPolicy,
            automaticReady: $this->automaticReady,
            readyTimeoutSeconds: $this->readyTimeoutSeconds,
            shutdownTimeoutSeconds: $this->shutdownTimeoutSeconds,
            reloadable: $this->reloadable,
            role: $this->role,
            maxRssBytes: $this->maxRssBytes,
        );
    }
}
