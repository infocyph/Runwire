<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\DnsResolverInterface;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * @internal Single logical DNS + staggered-address dial, with exactly-once settlement.
 */
final class HappyEyeballsAttempt
{
    private const int MAX_CANDIDATES = 16;

    /** @var list<string> */
    private array $candidates = [];

    /** @var array<int, true> */
    private array $children = [];

    private bool $completed = false;

    private bool $dnsAdmission = false;

    private ?int $dnsJob = null;

    private ?Throwable $lastError = null;

    private ?int $launchTimer = null;

    private int $nextCandidate = 0;

    private ?int $overallDeadlineNs = null;

    private int $port = 0;

    private float $remaining = 0;

    private ?CancellationSubscription $subscription = null;

    private ?int $timeoutTimer = null;

    /**
     * @param Closure(?Connection, ?Throwable):void $completion
     * @param Closure():void $onSettled
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Dialer $dialer,
        private readonly DnsResolverInterface $resolver,
        private readonly DialOptions $options,
        private readonly float $staggerSeconds,
        private readonly Closure $completion,
        private readonly Closure $onSettled,
    ) {
        if (!is_finite($staggerSeconds) || $staggerSeconds <= 0) {
            throw new InvalidArgumentException('A positive finite stagger interval is required.');
        }
    }

    /**
     * Cancel this logical attempt and all candidates exactly once.
     * @throws \LogicException
     */
    public function cancel(): void
    {
        $this->finish(null, new CancelledException(CancellationReason::HOST_CANCELLED));
    }

    /** Report only unresolved logical timer and DNS ownership. */
    public function retirementPending(): bool
    {
        return $this->dnsAdmission || $this->launchTimer !== null || $this->timeoutTimer !== null || $this->dnsJob !== null;
    }

    /** Retry retired logical dependencies without re-dispatching completion. */
    public function retryRetirement(): ?Throwable
    {
        $failure = null;
        foreach (['launchTimer', 'timeoutTimer'] as $property) {
            $timer = $this->{$property};
            if ($timer !== null) {
                try {
                    $this->loop->cancel($timer);
                    $this->{$property} = null;
                } catch (Throwable $error) {
                    $failure ??= $error;
                }
            }
        }
        if ($this->dnsJob !== null) {
            try {
                $this->resolver->cancel($this->dnsJob);
                $this->dnsJob = null;
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }

        return $failure;
    }

    /**
     * Resolve A/AAAA using worker processes before starting candidate sockets.
     * @throws \LogicException
     * @throws \OverflowException
     */
    public function runHostname(string $hostname, int $port): void
    {
        $this->port = $port;
        $this->begin();

        if ($this->completed) {
            return;
        }

        $this->dnsAdmission = true;

        try {
            $job = $this->resolver->resolve(
                $hostname,
                function (array $addresses, ?Throwable $error): void {
                    $this->dnsAdmission = false;
                    $this->dnsJob = null;

                    if ($this->completed) {
                        return;
                    }

                    if ($error !== null) {
                        $this->finish(null, $error);

                        return;
                    }
                    $this->setCandidates($addresses);
                },
                $this->options->cancellation,
                $this->options->deadline,
            );
            $this->captureDnsJob($job);
        } catch (Throwable $error) {
            $this->finish(null, $error);
        } finally {
            $this->finishDnsAdmission();
        }
    }

    /**
     * Start an already resolved address race using the shared numeric connector.
     *
     * @param list<string> $addresses
     * @throws \LogicException
     * @throws \OverflowException
     */
    public function runResolved(array $addresses, int $port): void
    {
        $this->port = $port;
        $this->begin();

        if (!$this->completed) {
            $this->setCandidates($addresses);
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function addressUri(string $address, int $port): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return sprintf('tcp://[%s]:%d', $address, $port);
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return sprintf('tcp://%s:%d', $address, $port);
        }

        throw new InvalidArgumentException('Resolved candidate must be a numeric IP address.');
    }

    /**
     * @param list<string> $addresses
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private static function orderAddresses(array $addresses, int $port): array
    {
        /** @var array<int, list<string>> $families */
        $families = [4 => [], 6 => []];
        $first = null;

        foreach (array_slice(array_unique($addresses), 0, self::MAX_CANDIDATES) as $address) {
            $family = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 6 : 4;
            $first ??= $family;
            $families[$family][] = self::addressUri($address, $port);
        }

        $ordered = [];
        $other = $first === 6 ? 4 : 6;

        while (($families[$first ?? 4] ?? []) !== [] || ($families[$other] ?? []) !== []) {
            foreach ([$first ?? 4, $other] as $family) {
                if (($families[$family] ?? []) !== []) {
                    $next = array_shift($families[$family]);
                    /** @psalm-var string $next */
                    $ordered[] = $next;
                }
            }
        }

        return $ordered;
    }

    /**
     * @throws \LogicException
     * @throws \OverflowException
     */
    private function begin(): void
    {
        $now = MonotonicTime::nowNanoseconds();
        $this->remaining = $this->options->connectTimeoutSeconds;

        foreach ([$this->options->deadline, $this->options->cancellation?->deadline()] as $deadline) {
            $limit = $deadline?->remainingSeconds($now);

            if ($limit !== null) {
                $this->remaining = min($this->remaining, $limit);
            }
        }

        if ($this->remaining <= 0) {
            $this->finish(null, new CancelledException(CancellationReason::DEADLINE_EXCEEDED));

            return;
        }

        try {
            $this->overallDeadlineNs = MonotonicTime::deadlineAfterSeconds($now, $this->remaining);
            $this->timeoutTimer = $this->loop->delay(
                max(0, ($this->overallDeadlineNs - MonotonicTime::nowNanoseconds()) / MonotonicTime::NANOSECONDS_PER_SECOND),
                function (): void {
                    $this->finish(null, new RuntimeException('Overall hostname connection deadline exceeded.'));
                },
            );
        } catch (Throwable $error) {
            $this->finish(null, $error);

            return;
        }
        $token = $this->options->cancellation;

        if ($token === null) {
            return;
        }

        try {
            $subscription = $token->onCancel(function () use ($token): void {
                $this->finish(null, new CancelledException($token->reason() ?? CancellationReason::HOST_CANCELLED));
            });
        } catch (Throwable $error) {
            $this->finish(null, $error);

            return;
        }

        if ($this->completed) {
            $subscription->unsubscribe();
        } else {
            $this->subscription = $subscription;
        }
    }

    /** Do not resurrect a DNS handle already delivered synchronously. */
    private function captureDnsJob(int $job): void
    {
        if ($this->dnsAdmission) {
            $this->dnsJob = $job;
        }
    }

    /**
     * @throws \LogicException
     */
    private function finish(?Connection $winner, ?Throwable $error): void
    {
        if ($this->completed) {
            return;
        }
        $this->completed = true;
        $failure = $this->retire();
        ($this->onSettled)();
        if ($failure !== null) {
            ConnectionCallbackDispatcher::retire($failure, static function () use ($winner): void {
                $winner?->abort();
            });
            ($this->completion)(null, $error ?? $failure);

            return;
        }
        ($this->completion)($winner, $error);
    }

    /** Retire a handle returned after reentrant cancellation and reconcile ownership. */
    private function finishDnsAdmission(): void
    {
        $this->dnsAdmission = false;
        if ($this->completed) {
            $this->retryRetirement();
            ($this->onSettled)();
        }
    }

    /**
     * @throws \LogicException
     */
    private function launchCandidate(): void
    {
        if ($this->completed) {
            return;
        }

        if ($this->overallDeadlineNs === null || hrtime(true) >= $this->overallDeadlineNs) {
            $this->finish(null, new RuntimeException('Overall hostname connection deadline exceeded.'));

            return;
        }

        while ($this->nextCandidate < count($this->candidates) && count($this->children) < 2) {
            $uri = $this->candidates[$this->nextCandidate++];

            try {
                $childId = 0;
                $childId = $this->dialer->connect(
                    $uri,
                    function (?Connection $connection, ?Throwable $error) use (&$childId): void {
                        $this->onCandidate($childId, $connection, $error);
                    },
                    new DialOptions(
                        connectTimeoutSeconds: max(
                            0.001,
                            ($this->overallDeadlineNs - hrtime(true)) / 1_000_000_000,
                        ),
                        deadline: new RequestDeadline($this->overallDeadlineNs),
                        connectionLimits: $this->options->connectionLimits,
                        tcpNoDelay: $this->options->tcpNoDelay,
                        tls: $this->options->tls,
                        addressPolicy: $this->options->addressPolicy,
                    ),
                );
                $this->children[$childId] = true;

                break;
            } catch (Throwable $error) {
                $this->lastError = $error;
            }
        }
        $this->scheduleNext();
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function onCandidate(int $childId, ?Connection $connection, ?Throwable $error): void
    {
        unset($this->children[$childId]);

        if ($this->completed) {
            $connection?->abort();

            return;
        }

        if ($connection !== null) {
            if ($this->overallDeadlineNs !== null && MonotonicTime::nowNanoseconds() >= $this->overallDeadlineNs) {
                $connection->abort();
                $this->finish(null, new RuntimeException('Overall hostname connection deadline exceeded.'));

                return;
            }
            $this->finish($connection, null);

            return;
        }
        $this->lastError = $error;

        try {
            if ($this->launchTimer !== null) {
                $this->loop->cancel($this->launchTimer);
                $this->launchTimer = null;
            }
        } catch (Throwable $failure) {
            $this->finish(null, $failure);

            return;
        }
        $this->launchCandidate();
    }

    /** Retire every dependency independently after revoking the attempt. */
    private function retire(): ?Throwable
    {
        $children = array_keys($this->children);
        $this->children = [];
        $this->candidates = [];
        $this->subscription?->unsubscribe();
        $this->subscription = null;
        $failure = $this->retryRetirement();
        if ($failure !== null) {
            $this->retryRetirement();
        }
        foreach ($children as $child) {
            $failure = ConnectionCallbackDispatcher::retire($failure, function () use ($child): void {
                $this->dialer->cancel($child);
            });
        }

        return $failure;
    }

    /**
     * @throws \LogicException
     */
    private function scheduleNext(): void
    {
        if ($this->completed) {
            return;
        }

        if ($this->nextCandidate >= count($this->candidates)) {
            if ($this->children === []) {
                $this->finish(null, $this->lastError ?? new RuntimeException('Every dial candidate failed.'));
            }

            return;
        }

        if ($this->launchTimer === null && count($this->children) < 2) {
            try {
                $this->launchTimer = $this->loop->delay($this->staggerSeconds, function (): void {
                    $this->launchTimer = null;
                    $this->launchCandidate();
                });
            } catch (Throwable $error) {
                $this->finish(null, $error);
            }
        }
    }

    /**
     * @param list<string> $addresses
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function setCandidates(array $addresses): void
    {
        try {
            if (count($addresses) > self::MAX_CANDIDATES) {
                throw new InvalidArgumentException('DNS answer exceeds the address race limit.');
            }
            $this->candidates = self::orderAddresses($addresses, $this->port);
        } catch (InvalidArgumentException $error) {
            $this->finish(null, $error);

            return;
        }

        if ($this->candidates === []) {
            $this->finish(null, new RuntimeException('No resolved addresses to dial.'));

            return;
        }

        $this->launchCandidate();
    }
}
