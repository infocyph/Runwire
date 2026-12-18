<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Internal\NativeSwooleDnsBackend;
use Infocyph\Runwire\Network\Internal\SwooleDnsBackendInterface;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/**
 * Opt-in host-native asynchronous DNS. Logical cancellation releases the
 * caller immediately; a running native lookup retains its admission slot
 * until it returns, including when the operating system cannot interrupt it.
 */
final class SwooleDnsResolver implements DnsResolverInterface
{
    private readonly SwooleDnsBackendInterface $backend;

    private readonly int $pid;

    private bool $closed = false;

    /** @var array<int,array{callback:(Closure(list<string>,?Throwable):void)|null,deadline:RequestDeadline,timer:?int,deferred:?int,subscription:?CancellationSubscription,running:int,results:array<int,list<string>>,failure:?Throwable}> */
    private array $jobs = [];

    private int $nextId = 1;

    /** @var list<int> */
    private array $retiring = [];

    /**
     * Bind to the caller-owned host reactor, with bounded concurrent lookups.
     * The optional backend exists for deterministic host-adapter tests.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     */
    public function __construct(
        private readonly SwooleLoop $loop,
        private readonly int $maxPending = 64,
        private readonly float $timeoutSeconds = 5.0,
        ?SwooleDnsBackendInterface $backend = null,
    ) {
        if ($maxPending < 1 || $maxPending > 1024 || !is_finite($timeoutSeconds)
            || $timeoutSeconds <= 0 || $timeoutSeconds > 30) {
            throw new InvalidArgumentException('Native DNS admission and timeout must be bounded.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Native DNS process owner is unavailable.');
        }
        $this->pid = $pid;
        $this->backend = $backend ?? new NativeSwooleDnsBackend();
    }

    /**
     * Cancel a logical caller once; keep a running native slot until return.
     * @throws \Throwable
     */
    #[\Override]
    public function cancel(int $id): bool
    {
        $this->assertOwner();
        if (!isset($this->jobs[$id]['callback'])) {
            return false;
        }
        $this->settle($id, [], new CancelledException(CancellationReason::HOST_CANCELLED));

        return true;
    }

    /**
     * Stop admission and cancel all callers, without stopping the host reactor.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertOwner();
        $this->closed = true;
        $failure = null;
        foreach (array_keys($this->jobs) as $id) {
            try {
                $this->cancel($id);
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        $retirement = ReadinessRegistration::cancel($this->loop, $this->retiring);
        $failure ??= $retirement;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Count admitted operations, including cancelled native work still returning.
     * @throws \LogicException
     */
    public function pending(): int
    {
        $this->assertOwner();

        return count($this->jobs);
    }

    /**
     * Resolve through native coroutine APIs, with exactly-once logical completion.
     * @param callable(list<string>,?Throwable):void $completion
     * @throws \Throwable
     */
    #[\Override]
    public function resolve(
        string $hostname,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        $this->assertAdmission($hostname);
        $id = ReadinessRegistration::nextHandle($this->nextId);
        $effective = $this->effectiveDeadline($token, $deadline);
        $this->jobs[$id] = [
            'callback' => $completion(...), 'deadline' => $effective,
            'timer' => null, 'deferred' => null, 'subscription' => null, 'running' => 0,
            'results' => [], 'failure' => null,
        ];

        try {
            $this->admit($id, $hostname, $token, $effective);
        } catch (Throwable $error) {
            $this->detach($id);

            throw $error;
        }

        return $id;
    }

    /**
     * @return list<string>
     * @throws \RuntimeException
     */
    private function addresses(string $host, int $family): array
    {
        $result = $this->backend->addresses($host, $family);
        if ($result === false) {
            return [];
        }
        $flag = $family === STREAM_PF_INET ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        $addresses = [];
        foreach (array_slice($result, 0, 16) as $address) {
            if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP, $flag) === false) {
                throw new RuntimeException('Native DNS returned an invalid address.');
            }
            $addresses[$address] = $address;
            if (count($addresses) === 8) {
                break;
            }
        }

        return array_values($addresses);
    }

    /** @throws \Throwable */
    private function admit(int $id, string $host, ?CancellationToken $token, RequestDeadline $deadline): void
    {
        $reason = $token?->reason();
        if ($reason !== null || $deadline->expired()) {
            $this->settle($id, [], new CancelledException($reason ?? CancellationReason::DEADLINE_EXCEEDED));

            return;
        }
        $this->jobs[$id]['timer'] = $this->loop->delay(
            $deadline->remainingSeconds() ?? 0.0,
            function () use ($id): void {
                if (!isset($this->jobs[$id]['callback'])) {
                    return;
                }
                $this->jobs[$id]['timer'] = null;
                $this->settle($id, [], new CancelledException(CancellationReason::DEADLINE_EXCEEDED));
            },
        );
        if ($token !== null) {
            $subscription = $token->onCancel(function (CancellationToken $cancelled) use ($id): void {
                $this->settle($id, [], new CancelledException($cancelled->reason() ?? CancellationReason::HOST_CANCELLED));
            });
            if (!isset($this->jobs[$id])) {
                $subscription->unsubscribe();

                return;
            }
            $this->jobs[$id]['subscription'] = $subscription;
        }
        $this->ownDeferred($id, $this->loop->defer(function () use ($id, $host): void {
            $this->start($id, $host);
        }));
    }

    /** @throws \Throwable */
    private function assertAdmission(string $host): void
    {
        $this->assertOwner();
        if ($this->closed) {
            throw new LogicException('Native DNS resolver is closed.');
        }
        $failure = ReadinessRegistration::cancel($this->loop, $this->retiring);
        if ($failure !== null) {
            throw $failure;
        }
        $endpoint = DialEndpoint::parse('tcp://' . $host . ':1');
        if ($endpoint->isIpLiteral || $endpoint->host !== $host) {
            throw new InvalidArgumentException('Native DNS requires a valid hostname.');
        }
        if (count($this->jobs) >= $this->maxPending) {
            throw new OverflowException('Native DNS admission capacity exhausted.');
        }
    }

    /** @throws \LogicException */
    private function assertOwner(): void
    {
        if (getmypid() !== $this->pid) {
            throw new LogicException('Native DNS ownership cannot cross a fork.');
        }
    }

    /** Release logical ownership before invoking a caller; retain only running operations. */
    private function detach(int $id): ?Throwable
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null) {
            return null;
        }
        if ($job['running'] > 0) {
            $this->jobs[$id] = [
                'callback' => null, 'deadline' => $job['deadline'], 'timer' => null,
                'deferred' => null, 'subscription' => null, 'running' => $job['running'],
                'results' => [], 'failure' => null,
            ];
        } else {
            unset($this->jobs[$id]);
        }
        $job['subscription']?->unsubscribe();
        foreach ([$job['timer'], $job['deferred']] as $handle) {
            if ($handle !== null) {
                $this->retiring[] = $handle;
            }
        }

        return ReadinessRegistration::cancel($this->loop, $this->retiring);
    }

    /** @throws \Throwable */
    private function effectiveDeadline(?CancellationToken $token, ?RequestDeadline $deadline): RequestDeadline
    {
        $maximum = MonotonicTime::deadlineAfterSeconds(MonotonicTime::nowNanoseconds(), $this->timeoutSeconds);

        return new RequestDeadline(min(
            $maximum,
            $deadline->monotonicNanoseconds ?? $maximum,
            $token?->deadline()->monotonicNanoseconds ?? $maximum,
        ));
    }

    /** @throws \Throwable */
    private function execute(int $id, string $host, int $family): void
    {
        $addresses = [];
        $failure = null;

        try {
            if (isset($this->jobs[$id]['callback']) && !$this->jobs[$id]['deadline']->expired()) {
                $addresses = $this->addresses($host, $family);
            }
        } catch (Throwable $error) {
            $failure = $error;
        }
        $this->finishFamily($id, $family, $addresses, $failure);
    }

    /**
     * Move the completed native operation back to the loop that owns the caller.
     * @param list<string> $addresses
     * @throws \Throwable
     */
    private function finishFamily(int $id, int $family, array $addresses, ?Throwable $failure): void
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null || $job['running'] <= 0) {
            return;
        }
        --$job['running'];
        if ($job['callback'] !== null) {
            $job['results'][$family] = $addresses;
            $job['failure'] ??= $failure;
        }
        $this->jobs[$id] = $job;
        if ($job['running'] > 0) {
            return;
        }
        if ($job['callback'] === null) {
            unset($this->jobs[$id]);

            return;
        }
        $result = [
            ...($job['results'][STREAM_PF_INET] ?? []),
            ...($job['results'][STREAM_PF_INET6] ?? []),
        ];
        $error = $job['failure'];
        if ($error === null && $result === []) {
            $error = new RuntimeException('Native DNS returned no usable addresses or the lookup failed.');
        }

        $this->queueResult($id, $result, $error);
    }

    /** @throws \Throwable */
    private function ownDeferred(int $id, int $handle): void
    {
        $job = $this->jobs[$id] ?? null;
        if ($job !== null && $job['callback'] !== null) {
            $job['deferred'] = $handle;
            $this->jobs[$id] = $job;

            return;
        }
        $this->retiring[] = $handle;
        $failure = ReadinessRegistration::cancel($this->loop, $this->retiring);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param list<string> $addresses
     * @throws \Throwable
     */
    private function queueResult(int $id, array $addresses, ?Throwable $failure): void
    {
        try {
            $this->ownDeferred($id, $this->loop->defer(function () use ($id, $addresses, $failure): void {
                if (!isset($this->jobs[$id]['callback'])) {
                    return;
                }
                $this->jobs[$id]['deferred'] = null;
                $this->settle($id, $addresses, $failure);
            }));
        } catch (Throwable $error) {
            $this->settle($id, [], $error);
        }
    }

    /**
     * @param list<string> $addresses
     * @throws \Throwable
     */
    private function settle(int $id, array $addresses, ?Throwable $failure): void
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null || $job['callback'] === null) {
            return;
        }
        $callback = $job['callback'];
        if (!$failure instanceof CancelledException && $job['deadline']->expired()) {
            $failure = new CancelledException(CancellationReason::DEADLINE_EXCEEDED);
        }
        $retirement = $this->detach($id);
        $failure ??= $retirement;

        try {
            $callback($failure === null ? $addresses : [], $failure);
        } catch (Throwable $error) {
            $retirement ??= $error;
        }
        if ($retirement !== null) {
            throw $retirement;
        }
    }

    /** @throws \Throwable */
    private function start(int $id, string $host): void
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null || $job['callback'] === null) {
            return;
        }
        $this->jobs[$id]['deferred'] = null;
        if ($job['deadline']->expired()) {
            $this->settle($id, [], new CancelledException(CancellationReason::DEADLINE_EXCEEDED));

            return;
        }

        // Reserve both family operations before either native coroutine can run.
        $this->jobs[$id]['running'] = 2;
        $this->startFamily($id, $host, STREAM_PF_INET);
        $this->startFamily($id, $host, STREAM_PF_INET6);
    }

    /** @throws \Throwable */
    private function startFamily(int $id, string $host, int $family): void
    {
        if (!isset($this->jobs[$id]['callback']) || $this->jobs[$id]['deadline']->expired()) {
            $this->finishFamily($id, $family, [], null);

            return;
        }
        $entered = false;

        try {
            $started = $this->backend->start(function () use ($id, $host, $family, &$entered): void {
                $entered = true;
                $this->execute($id, $host, $family);
            });
        } catch (Throwable $error) {
            if ($entered) {
                throw $error;
            }
            $this->finishFamily($id, $family, [], $error);

            return;
        }
        if (!$started) {
            $this->finishFamily($id, $family, [], new RuntimeException('Native DNS coroutine admission failed.'));
        }
    }
}
