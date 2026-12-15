<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Exception\DnsNoRecordsException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\DnsRetirement;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/** Opt-in bounded DNS TTL cache and in-flight coalescing owned by one worker and tenant. */
final class CachedDnsResolver implements DnsResolverInterface
{
    private readonly int $pid;

    private readonly DnsRetirement $retirement;

    /** @var array<string,array{addresses:list<string>,expires:float,negative:bool}> */
    private array $cache = [];

    private bool $closed = false;

    private int $nextId = 1;

    /** @var array<string,array{lookup:int,job:int,waiters:array<int,true>}> */
    private array $pending = [];

    private int $registering = 0;

    /** @var array<int,array{host:string,callback:Closure,subscription:?CancellationSubscription,timer:?int,deferred:?int,deadline:?int}> */
    private array $waiters = [];

    /**
     * Configure a bounded owner-local TTL cache without changing shared resolver ownership.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly DnsResolverInterface $upstream,
        private readonly float $ttl = 10.0,
        private readonly float $negativeTtl = 1.0,
        private readonly int $maxEntries = 128,
        private readonly int $maxPending = 64,
        private readonly int $maxWaiters = 256,
    ) {
        if (!is_finite($ttl) || $ttl < 0 || $ttl > 300
            || !is_finite($negativeTtl) || $negativeTtl < 0 || $negativeTtl > 30
            || $maxEntries < 1 || $maxEntries > 4096 || $maxPending < 1 || $maxPending > 1024
            || $maxWaiters < 1 || $maxWaiters > 4096) {
            throw new InvalidArgumentException('DNS caching TTL and admission limits must be bounded.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Missing DNS resolver process owner.');
        }
        $this->pid = $pid;
        $this->retirement = new DnsRetirement($loop, $upstream);
    }

    /**
     * Cancel exactly one caller; preserve unrelated coalesced waiters.
     * @throws \LogicException
     */
    #[\Override]
    public function cancel(int $id): bool
    {
        $this->assertOwner();
        if (!isset($this->waiters[$id])) {
            return false;
        }
        $this->settle($id, [], new CancelledException(CancellationReason::HOST_CANCELLED));

        return true;
    }

    /**
     * Cancel pending callers and drop cache entries without closing the shared upstream.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertOwner();
        $this->closed = true;
        $this->cache = [];
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            $this->retirement->retry(...),
            fn() => $this->settleGroup(
                array_keys($this->waiters),
                [],
                new CancelledException(CancellationReason::HOST_CANCELLED),
            ),
            $this->retirement->retry(...),
        );
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @return array{cached:int, pendingHosts:int, waiters:int}
     * @throws \LogicException
     */
    public function diagnostics(): array
    {
        $this->assertOwner();

        return ['cached' => count($this->cache), 'pendingHosts' => count($this->pending), 'waiters' => count($this->waiters)];
    }

    /**
     * @param callable(list<string>,?Throwable):void $completion
     * @throws \OverflowException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function resolve(
        string $hostname,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        $host = $this->assertLookup($hostname);
        $entry = $this->cachedEntry($host);
        if ($entry === null && !isset($this->pending[$host])
            && (count($this->pending) >= $this->maxPending || $this->registering >= $this->maxPending)) {
            throw new OverflowException('DNS cache hostname capacity exhausted.');
        }
        $id = $this->nextId++;
        $deadlineAt = $deadline->monotonicNanoseconds ?? null;
        $tokenDeadline = $token?->deadline()->monotonicNanoseconds;
        $deadlineAt = $deadlineAt === null ? $tokenDeadline : min($deadlineAt, $tokenDeadline ?? $deadlineAt);
        $this->waiters[$id] = ['host' => $host, 'callback' => Closure::fromCallable($completion),
            'subscription' => null, 'timer' => null, 'deferred' => null,
            'deadline' => $deadlineAt];
        if ($this->rejectCancelledCaller($id, $token, $deadline)) {
            return $id;
        }

        try {
            $this->watchCaller($id, $token, $deadlineAt);
            if (isset($this->waiters[$id])) {
                $this->dispatch($host, $id, $entry);
            }
        } catch (Throwable $error) {
            $this->detachWaiter($id);

            throw $error;
        }

        return $id;
    }

    /**
     * Reports unresolved native handles without changing the existing diagnostics shape.
     * @throws \LogicException
     */
    public function retirementPending(): bool
    {
        $this->assertOwner();

        return $this->registering > 0 || $this->retirement->pending();
    }

    /** @param list<string> $addresses */
    private static function validAnswer(array $addresses): bool
    {
        if ($addresses === [] || count($addresses) > 16) {
            return false;
        }
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function assertLookup(string $hostname): string
    {
        $this->assertOwner();
        if ($this->closed) {
            throw new LogicException('DNS cache is closed.');
        }
        $this->retirement->retry();
        if (DialEndpoint::parse('tcp://' . $hostname . ':1')->isIpLiteral) {
            throw new InvalidArgumentException('DNS caching requires an actual hostname.');
        }
        if (count($this->waiters) >= $this->maxWaiters || $this->nextId === PHP_INT_MAX) {
            throw new OverflowException('DNS cache waiter capacity exhausted.');
        }

        return strtolower($hostname);
    }

    /**
     * @throws \LogicException
     */
    private function assertOwner(): void
    {
        if (getmypid() !== $this->pid) {
            throw new LogicException('DNS cache may not cross process/fork ownership boundaries.');
        }
    }

    /** @return array{addresses:list<string>,expires:float,negative:bool}|null */
    private function cachedEntry(string $host): ?array
    {
        $entry = $this->cache[$host] ?? null;
        if ($entry !== null && $entry['expires'] <= $this->loop->now()) {
            unset($this->cache[$host]);

            return null;
        }

        return $entry;
    }

    /** @param array{addresses:list<string>,expires:float,negative:bool} $entry */
    private function completeCached(int $id, array $entry): void
    {
        if ($entry['expires'] <= $this->loop->now()) {
            $this->settle($id, [], new RuntimeException('DNS cached result expired before delivery.'));

            return;
        }
        $this->deliver($id, $entry['addresses'], $entry['negative']);
    }

    /**
     * @param list<string> $addresses
     * @throws \Throwable
     */
    private function completeHost(string $host, int $lookup, array $addresses, ?Throwable $error): void
    {
        $group = $this->pending[$host] ?? null;
        if ($group === null || $group['lookup'] !== $lookup) {
            return;
        }
        unset($this->pending[$host]);
        if ($error === null && !self::validAnswer($addresses)) {
            $error = new RuntimeException('DNS upstream returned an invalid or oversized answer.');
        }
        if ($error !== null) {
            $addresses = [];
        }
        $this->rememberHost($host, $addresses, $error);
        $this->settleGroup(array_keys($group['waiters']), $addresses, $error);
    }

    /** @param list<string> $addresses */
    private function deliver(int $id, array $addresses, bool $negative): void
    {
        $this->settle(
            $id,
            $negative ? [] : $addresses,
            $negative ? new DnsNoRecordsException('DNS returned no A or AAAA addresses.') : null,
        );
    }

    /** @return array{callback:(Closure(list<string>,?Throwable):void)|null,failure:?Throwable} */
    private function detachWaiter(int $id): array
    {
        $waiter = $this->waiters[$id] ?? null;
        if ($waiter === null) {
            return ['callback' => null, 'failure' => null];
        }
        unset($this->waiters[$id]);
        $waiter['subscription']?->unsubscribe();
        $failure = $this->retirement->handles($waiter['timer'], $waiter['deferred']);
        $host = $waiter['host'];
        if (isset($this->pending[$host]['waiters'][$id])) {
            unset($this->pending[$host]['waiters'][$id]);
            if ($this->pending[$host]['waiters'] === []) {
                $job = $this->pending[$host]['job'];
                unset($this->pending[$host]);
                $error = $this->retirement->job($job);
                $failure ??= $error;
            }
        }

        return ['callback' => $waiter['callback'], 'failure' => $failure];
    }

    /**
     * @param array{addresses:list<string>,expires:float,negative:bool}|null $entry
     * @throws \Throwable
     */
    private function dispatch(string $host, int $id, ?array $entry): void
    {
        if ($entry !== null) {
            $this->waiters[$id]['deferred'] = $this->loop->defer(function () use ($id, $entry): void {
                if (isset($this->waiters[$id])) {
                    $this->completeCached($id, $entry);
                }
            });

            return;
        }
        if (isset($this->pending[$host])) {
            $this->pending[$host]['waiters'][$id] = true;

            return;
        }
        $this->pending[$host] = ['lookup' => $id, 'job' => 0, 'waiters' => [$id => true]];

        ++$this->registering;
        $completed = false;

        try {
            $job = $this->upstream->resolve($host, function (array $addresses, ?Throwable $error) use ($host, $id, &$completed): void {
                $completed = true;
                $this->completeHost($host, $id, $addresses, $error);
            });
            if (($this->pending[$host]['lookup'] ?? null) === $id) {
                $this->pending[$host]['job'] = $job;
            } elseif (!$completed) {
                $failure = $this->retirement->job($job);
                if ($failure !== null) {
                    throw $failure;
                }
            }
        } catch (Throwable $error) {
            if (($this->pending[$host]['lookup'] ?? null) !== $id) {
                throw $error;
            }
            $this->completeHost($host, $id, [], $error);
        } finally {
            --$this->registering;
        }
    }

    private function rejectCancelledCaller(int $id, ?CancellationToken $token, ?RequestDeadline $deadline): bool
    {
        $deadlineExceeded = $deadline?->expired() === true;
        if (!$deadlineExceeded && !$token?->isCancelled()) {
            return false;
        }
        $reason = $deadlineExceeded ? CancellationReason::DEADLINE_EXCEEDED
            : ($token->reason() ?? CancellationReason::HOST_CANCELLED);
        $this->settle($id, [], new CancelledException($reason));

        return true;
    }

    /** @param list<string> $addresses */
    private function rememberHost(string $host, array $addresses, ?Throwable $error): void
    {
        $negative = $error instanceof DnsNoRecordsException;
        $ttl = $error === null ? $this->ttl : ($negative ? $this->negativeTtl : 0.0);
        if ($ttl <= 0 || $this->closed) {
            return;
        }
        if (count($this->cache) >= $this->maxEntries) {
            $first = array_key_first($this->cache);
            if (is_string($first)) {
                unset($this->cache[$first]);
            }
        }
        $this->cache[$host] = ['addresses' => $addresses, 'expires' => $this->loop->now() + $ttl,
            'negative' => $negative];
    }

    /** @param list<string> $addresses */
    private function settle(int $id, array $addresses, ?Throwable $error): void
    {
        $deadlineAt = $this->waiters[$id]['deadline'] ?? null;
        $retired = $this->detachWaiter($id);
        $callback = $retired['callback'];
        if ($callback !== null) {
            if (!$error instanceof CancelledException && $deadlineAt !== null && hrtime(true) >= $deadlineAt) {
                $addresses = [];
                $error = new CancelledException(CancellationReason::DEADLINE_EXCEEDED);
            }
            if ($error === null && $retired['failure'] !== null) {
                $addresses = [];
                $error = $retired['failure'];
            }
            $callback($addresses, $error);
        }
    }

    /**
     * @param list<int> $ids
     * @param list<string> $addresses
     * @throws \Throwable
     */
    private function settleGroup(array $ids, array $addresses, ?Throwable $error): void
    {
        $failure = null;
        foreach ($ids as $id) {
            try {
                $this->settle($id, $addresses, $error);
            } catch (Throwable $callbackError) {
                $failure ??= $callbackError;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @throws \LogicException
     * @throws \OverflowException
     */
    private function watchCaller(int $id, ?CancellationToken $token, ?int $deadlineAt): void
    {
        $remaining = $deadlineAt === null ? null : new RequestDeadline($deadlineAt)->remainingSeconds();
        if ($remaining !== null) {
            $this->waiters[$id]['timer'] = $this->loop->delay(max(0, $remaining), function () use ($id): void {
                $this->settle($id, [], new CancelledException(CancellationReason::DEADLINE_EXCEEDED));
            });
        }
        if ($token !== null) {
            $subscription = $token->onCancel(function (CancellationToken $cancelled) use ($id): void {
                $this->settle($id, [], new CancelledException($cancelled->reason() ?? CancellationReason::HOST_CANCELLED));
            });
            if (isset($this->waiters[$id])) {
                $this->waiters[$id]['subscription'] = $subscription;
            } else {
                $subscription->unsubscribe();
            }
        }
    }
}
