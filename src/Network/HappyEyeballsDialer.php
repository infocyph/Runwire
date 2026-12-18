<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Internal\HappyEyeballsAttempt;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/**
 * Staggers verified IPv6/IPv4 candidates through the same underlying Dialer.
 *
 * DNS and socket construction remain owned by DnsResolverInterface and Dialer;
 * this class only owns the per-host address race and its cleanup.
 */
final class HappyEyeballsDialer
{
    private readonly int $ownerPid;

    private bool $closed = false;

    private int $nextId = 1;

    /** @var array<int, HappyEyeballsAttempt> */
    private array $pending = [];

    /** @var array<int, HappyEyeballsAttempt> */
    private array $retiring = [];

    /**
     * Create a bounded race coordinator over the shared outgoing connector.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Dialer $dialer,
        private readonly DnsResolverInterface $resolver,
        private readonly int $maxPending = 32,
        private readonly float $staggerSeconds = 0.25,
    ) {
        if ($maxPending < 1 || $maxPending > 4096
            || !is_finite($staggerSeconds) || $staggerSeconds <= 0 || $staggerSeconds > 2) {
            throw new InvalidArgumentException('Invalid Happy Eyeballs concurrency or stagger policy.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Unable to establish outbound dial process ownership.');
        }
        $this->ownerPid = $pid;
    }

    /**
     * Cancel a pending address race and close all unhanded-off candidates.
     * @throws \LogicException
     */
    public function cancel(int $id): bool
    {
        $this->assertProcessOwner();
        $attempt = $this->pending[$id] ?? null;
        if ($attempt === null) {
            return false;
        }
        $attempt->cancel();

        return true;
    }

    /**
     * Abort pending races without closing the shared socket connector or resolver.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertProcessOwner();
        $this->closed = true;
        $error = null;
        foreach (array_keys($this->pending) as $id) {
            try {
                $this->cancel($id);
            } catch (Throwable $failure) {
                $error ??= $failure;
            }
        }
        foreach ($this->retiring as $id => $attempt) {
            $failure = $attempt->retryRetirement();
            $error ??= $failure;
            if (!$attempt->retirementPending()) {
                unset($this->retiring[$id]);
            } elseif ($failure === null) {
                $error ??= new RuntimeException('Logical DNS admission has not completed retirement.');
            }
        }
        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * Resolve a hostname asynchronously and race its A/AAAA addresses.
     *
     * @param callable(?Connection, ?Throwable):void $completion
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     */
    public function connect(
        DialEndpoint|string $endpoint,
        callable $completion,
        ?DialOptions $options = null,
    ): int {
        $endpoint = is_string($endpoint) ? DialEndpoint::parse($endpoint) : $endpoint;
        if ($endpoint->scheme !== 'tcp' || $endpoint->host === null || $endpoint->port === null) {
            throw new InvalidArgumentException('Happy Eyeballs requires a TCP hostname or address.');
        }
        $id = $this->register($completion, $options ?? new DialOptions());
        if ($endpoint->isIpLiteral) {
            $this->pending[$id]->runResolved([$endpoint->host], $endpoint->port);
        } else {
            $this->pending[$id]->runHostname($endpoint->host, $endpoint->port);
        }

        return $id;
    }

    /**
     * Race pre-resolved numeric addresses without performing DNS.
     *
     * @param list<string> $addresses
     * @param callable(?Connection, ?Throwable):void $completion
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     */
    public function connectResolved(
        array $addresses,
        int $port,
        callable $completion,
        ?DialOptions $options = null,
    ): int {
        if ($port < 1 || $port > 65_535 || $addresses === [] || count($addresses) > 16) {
            throw new InvalidArgumentException('An address list of 1–16 entries and a valid TCP port are required.');
        }
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new InvalidArgumentException('Only validated numeric IP candidates may be raced.');
            }
        }

        $id = $this->register($completion, $options ?? new DialOptions());
        $this->pending[$id]->runResolved($addresses, $port);

        return $id;
    }

    /**
     * Return pending host races, excluding underlying candidate socket counts.
     * @throws \LogicException
     */
    public function pendingCount(): int
    {
        $this->assertProcessOwner();

        return count($this->pending);
    }

    /**
     * Report unresolved logical race cleanup independently of pending results.
     * @throws \LogicException
     */
    public function retirementPending(): bool
    {
        $this->assertProcessOwner();

        return $this->retiring !== [];
    }

    /**
     * @throws \LogicException
     */
    private function assertProcessOwner(): void
    {
        if (getmypid() !== $this->ownerPid) {
            throw new LogicException('Outbound dial ownership cannot cross a fork; create a new dialer in the worker.');
        }
    }

    /**
     * @param callable(?Connection, ?Throwable):void $completion
     * @throws \LogicException
     * @throws \OverflowException
     */
    private function register(callable $completion, DialOptions $options): int
    {
        $this->assertProcessOwner();
        if ($this->closed) {
            throw new LogicException('Happy Eyeballs dialer is closed.');
        }
        if (count($this->pending) + count($this->retiring) >= $this->maxPending || $this->nextId === PHP_INT_MAX) {
            throw new OverflowException('Happy Eyeballs pending capacity exhausted.');
        }

        $id = $this->nextId++;
        $this->pending[$id] = new HappyEyeballsAttempt(
            $this->loop,
            $this->dialer,
            $this->resolver,
            $options,
            $this->staggerSeconds,
            Closure::fromCallable($completion),
            function () use ($id): void {
                $attempt = $this->pending[$id] ?? $this->retiring[$id] ?? null;
                unset($this->pending[$id], $this->retiring[$id]);
                if ($attempt !== null && $attempt->retirementPending()) {
                    $this->retiring[$id] = $attempt;
                }
            },
        );

        return $id;
    }
}
