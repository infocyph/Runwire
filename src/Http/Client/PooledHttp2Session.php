<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Coroutine\Internal\CancellationWait;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Client\Internal\Http2PoolMetrics;
use Infocyph\Runwire\Http\Client\Internal\Http2PoolSlot;
use Infocyph\Runwire\Http\Client\Internal\Http2PoolWaiter;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialEndpoint;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\PoolTransportIdentity;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\Network\PoolIsolationKey;
use Infocyph\Runwire\Network\TlsClientOptions;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/** Explicit origin/tenant-scoped automatic H2 connection owner. */
final class PooledHttp2Session
{
    private readonly DialEndpoint $endpoint;

    private readonly PoolIsolationKey $key;

    private readonly DialOptions $options;

    /** @var array{string,string,int} */
    private readonly array $origin;

    private readonly int $ownerPid;

    private readonly ?Http2PoolMetrics $poolMetrics;

    private bool $closed = false;

    private ?int $drainTimer = null;

    private int $nextId = 1;

    /** @var array<int,Http2PoolSlot> */
    private array $slots = [];

    /** @var array<int,array{wait:?CancellationWait,timer:?int}> */
    private array $retiringWaits = [];

    /** @var array<int,Http2PoolWaiter> */
    private array $waiting = [];

    /**
     * Reserve an independent finite trust domain. Rotate the owner when trust changes.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly HappyEyeballsDialer $dialer,
        string $origin,
        string $scope,
        string $tlsPolicyIdentity,
        ?DialOptions $options = null,
        private readonly int $maxConnections = 4,
        private readonly int $maxStreams = 16,
        private readonly int $maxWaiting = 128,
        private readonly float $idleSeconds = 30.0,
        private readonly float $waitSeconds = 10.0,
        bool $enableMetrics = false,
    ) {
        $parts = parse_url($origin);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new InvalidArgumentException('H2 pool requires a credential-free HTTPS origin.');
        }
        if ($maxConnections < 1 || $maxConnections > 64 || $maxStreams < 1 || $maxStreams > 32
            || $maxWaiting < 1 || $maxWaiting > 4096
            || !is_finite($idleSeconds) || $idleSeconds <= 0 || $idleSeconds > 3600
            || !is_finite($waitSeconds) || $waitSeconds <= 0 || $waitSeconds > 3600) {
            throw new InvalidArgumentException('Invalid H2 connection, stream, wait or idle budget.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Unable to establish H2 pool process ownership.');
        }
        $this->ownerPid = $pid;
        $this->poolMetrics = $enableMetrics ? new Http2PoolMetrics() : null;
        $this->origin = ClientRedirectRetryPolicy::origin($origin);
        $this->endpoint = DialEndpoint::parse('tcp://' . $this->origin[1] . ':' . $this->origin[2]);
        $options ??= new DialOptions();
        $peer = trim($this->origin[1], '[]');
        $tls = $options->tls ?? new TlsClientOptions($peer, alpnProtocols: ['h2']);
        if ($options->deadline !== null || $options->cancellation !== null
            || strcasecmp($peer, $tls->peerName) !== 0 || $tls->alpnProtocols !== ['h2']) {
            throw new InvalidArgumentException('H2 pool requires fixed verified origin TLS and request-owned controls.');
        }
        $this->options = new DialOptions(
            $options->connectTimeoutSeconds,
            connectionLimits: $options->connectionLimits,
            tcpNoDelay: $options->tcpNoDelay,
            tls: $tls,
            addressPolicy: $options->addressPolicy,
        );
        $this->key = new PoolIsolationKey($this->endpoint, $scope, $tls, $tlsPolicyIdentity, 'h2');
    }

    /**
     * Close queued requests, pending dials and established streams.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertOwner();
        $this->closed = true;
        $failure = null;
        if ($this->drainTimer !== null) {
            $failure = ConnectionCallbackDispatcher::retire($failure, function (): void {
                if ($this->drainTimer !== null) {
                    $this->loop->cancel($this->drainTimer);
                    $this->drainTimer = null;
                }
            });
        }
        foreach (array_keys($this->waiting) as $id) {
            $failure = ConnectionCallbackDispatcher::retire($failure, function () use ($id): void {
                $this->reject($id, new RuntimeException('H2 pool closed.'));
            });
        }
        foreach (array_keys($this->retiringWaits) as $id) {
            $failure = ConnectionCallbackDispatcher::retire($failure, function () use ($id): void {
                $this->retireWait($id);
            });
        }
        foreach (array_keys($this->slots) as $id) {
            $failure = ConnectionCallbackDispatcher::retire($failure, function () use ($id): void {
                $this->retire($id);
            });
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Observe physical reservations and queued logical requests.
     * @return array{connections:int,waiting:int,streams:int}
     * @throws \LogicException
     */
    public function diagnostics(): array
    {
        $this->assertOwner();
        $streams = 0;
        foreach ($this->slots as $slot) {
            $streams += $slot->mux?->activeCount() ?? 0;
        }

        return ['connections' => count($this->slots), 'waiting' => count($this->waiting), 'streams' => $streams];
    }

    /**
     * Optional fixed-cardinality queue and connection reuse accounting.
     * @return array<string,int|bool>
     * @throws \LogicException
     */
    public function metrics(): array
    {
        $this->assertOwner();

        return [
            ...($this->poolMetrics?->snapshot() ?? Http2PoolMetrics::disabled()),
            ...$this->diagnostics(),
        ];
    }

    /**
     * Admit an independently cancellable bodyless GET/HEAD in FIFO order.
     * @param callable(int,\Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Throwable):void $completion
     * @throws \Throwable
     */
    public function send(ClientRequest $request, callable $onHeaders, callable $onBody, callable $completion): OutboundHttpHandle
    {
        $this->assertOwner();
        if ($this->closed) {
            throw new LogicException('H2 pool is closed.');
        }
        if (ClientRedirectRetryPolicy::origin($request->uriForSend()) !== $this->origin
            || $request->protocol->negotiate('h2', true) !== ProtocolVersion::HTTP_2
            || $request->body !== null || !in_array($request->method, ['GET', 'HEAD'], true)) {
            throw new InvalidArgumentException('H2 pool requires an authorized same-origin bodyless GET or HEAD.');
        }
        if (count($this->waiting) + count($this->retiringWaits) >= $this->maxWaiting || $this->nextId === PHP_INT_MAX) {
            $this->poolMetrics?->waiterOverflow();

            throw new OverflowException('H2 pool waiter capacity exhausted.');
        }
        $source = $request->cancellation === null
            ? new CancellationSource($request->deadline)
            : CancellationSource::linked($request->cancellation, $request->deadline);
        $handle = new OutboundHttpHandle($source);
        $id = $this->nextId++;
        $waiter = new Http2PoolWaiter($request->withCancellation($source->token()), $handle, $onHeaders(...), $onBody(...), $completion(...), $this->poolMetrics?->start());
        $this->waiting[$id] = $waiter;

        try {
            $waiter->timer = $this->loop->delay($this->waitSeconds, function (int $handle) use ($id): void {
                $pending = $this->waiting[$id] ?? null;
                if ($pending !== null && $pending->timer === $handle) {
                    $pending->timer = null;
                    $this->reject($id, new RuntimeException('H2 pool admission timed out.'));
                }
            });
            $waiter->wait = new CancellationWait($this->loop, $source->token(), function (CancelledException $error) use ($id): void {
                $this->reject($id, $error);
            });
            $waiter->wait->start();
            $this->scheduleDrain();
        } catch (Throwable $error) {
            if ($handle->settled()) {
                throw $error;
            }
            $this->reject($id, $error);
        }

        return $handle;
    }

    /** @throws \Throwable */
    private function admit(int $id, Http2PoolSlot $slot, Http2MultiplexConnection $mux): void
    {
        $waiter = $this->detach($id);
        if ($waiter === null || $waiter->handle->settled()) {
            return;
        }

        try {
            $mux->request($waiter->request, $waiter->headers, $waiter->body, function (?Throwable $error) use ($waiter): void {
                $this->complete($waiter, $error);
            });
            $this->poolMetrics?->admit($slot);
        } catch (Throwable $error) {
            $this->poolMetrics?->reject();
            $this->complete($waiter, $error);
        }
    }

    /** @throws \LogicException */
    private function assertOwner(): void
    {
        if (getmypid() !== $this->ownerPid) {
            throw new LogicException('H2 pool ownership cannot cross a fork.');
        }
    }

    private function complete(Http2PoolWaiter $waiter, ?Throwable $error): void
    {
        if ($waiter->handle->settled()) {
            return;
        }
        $waiter->handle->complete();
        ($waiter->completion)($error);
    }

    /** @throws \Throwable */
    private function detach(int $id): ?Http2PoolWaiter
    {
        $waiter = $this->waiting[$id] ?? null;
        if ($waiter === null) {
            return null;
        }

        unset($this->waiting[$id]);
        $this->retiringWaits[$id] = ['wait' => $waiter->wait, 'timer' => $waiter->timer];
        $this->poolMetrics?->observe($waiter->started);

        try {
            $this->retireWait($id);
        } catch (Throwable $error) {
            $this->complete($waiter, $error);

            throw $error;
        }

        return $waiter;
    }

    /** @throws \Throwable */
    private function drain(): void
    {
        $connecting = false;
        foreach ($this->slots as $id => $slot) {
            if ($this->isClosed()) {
                return;
            }
            $connecting = $this->drainSlot($id, $slot) || $connecting;
        }
        if (!$this->isClosed() && $this->waiting !== [] && !$connecting && count($this->slots) < $this->maxConnections) {
            $this->open();
        }
    }

    /** @throws \Throwable */
    private function drainSlot(int $id, Http2PoolSlot $slot): bool
    {
        if ($slot->retired()) {
            $failed = !$slot->ready && !$slot->retiring;
            $this->retire($id);
            if ($failed) {
                $this->rejectOldest(new RuntimeException('H2 connection closed before peer SETTINGS.'));
            }

            return false;
        }
        $mux = $slot->mux;
        if (!$slot->ready || $mux === null) {
            if ($this->waiting === []) {
                $this->retire($id);

                return false;
            }

            return true;
        }
        $this->fill($slot, $mux);
        if (!$this->isClosed() && $slot->idle()) {
            $slot->timer = $this->loop->delay($this->idleSeconds, function () use ($id, $slot): void {
                $slot->timer = null;
                $this->retire($id);
                $this->scheduleDrain();
            });
        }

        return false;
    }

    /** @throws \Throwable */
    private function fill(Http2PoolSlot $slot, Http2MultiplexConnection $mux): void
    {
        while (!$this->isClosed() && $mux->availableStreamSlots() > 0 && ($next = array_key_first($this->waiting)) !== null) {
            $slot->clearTimer($this->loop);
            $this->admit($next, $slot, $mux);
        }
    }

    private function isClosed(): bool
    {
        return $this->closed;
    }

    /** @throws \Throwable */
    private function open(): void
    {
        if ($this->nextId === PHP_INT_MAX) {
            $this->rejectOldest(new OverflowException('H2 pool slot identities exhausted.'));

            return;
        }
        $id = $this->nextId++;
        $slot = $this->slots[$id] = new Http2PoolSlot();
        $this->poolMetrics?->dial();

        try {
            $slot->timer = $this->loop->delay($this->options->connectTimeoutSeconds, function () use ($id, $slot): void {
                $slot->timer = null;
                $this->retire($id);
                $this->rejectOldest(new RuntimeException('H2 pool connection or SETTINGS timeout.'));
                $this->scheduleDrain();
            });
            $dial = $this->dialer->connect($this->endpoint, function (?Connection $connection, ?Throwable $error) use ($id, $slot): void {
                $slot->dial = null;
                if ($slot->retiring || ($this->slots[$id] ?? null) !== $slot || $this->closed) {
                    $connection?->abort();

                    return;
                }
                if ($connection === null || $error !== null) {
                    $connection?->abort();
                    $this->retire($id);
                    $this->rejectOldest($error ?? new RuntimeException('H2 pool dial returned no connection.'));
                    $this->scheduleDrain();

                    return;
                }
                $slot->connection = $connection;

                try {
                    $this->startMux($id, $slot, $connection);
                } catch (Throwable $failure) {
                    $this->retire($id);
                    $this->rejectOldest($failure);
                    $this->scheduleDrain();
                }
            }, $this->options);
            if (($this->slots[$id] ?? null) === $slot && !$slot->retiring && $slot->connection === null) {
                $slot->dial = $dial;
            }
        } catch (Throwable $error) {
            $this->retire($id);
            $this->rejectOldest($error);
            $this->scheduleDrain();
        }
    }

    /** @throws \Throwable */
    private function reject(int $id, Throwable $error): void
    {
        $waiter = $this->detach($id);
        if ($waiter !== null) {
            $this->poolMetrics?->reject();

            try {
                $this->complete($waiter, $error);
            } finally {
                $this->scheduleDrain();
            }
        }
    }

    /** @throws \Throwable */
    private function rejectOldest(Throwable $error): void
    {
        $id = array_key_first($this->waiting);
        if ($id !== null) {
            $this->reject($id, $error);
        }
    }

    /** @throws \Throwable */
    private function retireWait(int $id): void
    {
        $retirement = $this->retiringWaits[$id] ?? null;
        if ($retirement === null) {
            return;
        }
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            function () use ($id, $retirement): void {
                $retirement['wait']?->close();
                $this->retiringWaits[$id]['wait'] = null;
            },
            function () use ($id, $retirement): void {
                if ($retirement['timer'] !== null) {
                    $this->loop->cancel($retirement['timer']);
                }
                $this->retiringWaits[$id]['timer'] = null;
            },
        );
        if ($failure !== null) {
            throw $failure;
        }
        unset($this->retiringWaits[$id]);
    }

    /** @throws \Throwable */
    private function retire(int $id): void
    {
        $slot = $this->slots[$id] ?? null;
        if ($slot === null) {
            return;
        }
        $slot->retire($this->loop, $this->dialer);
        unset($this->slots[$id]);
    }

    /** @throws \Throwable */
    private function scheduleDrain(): void
    {
        if ($this->closed || $this->drainTimer !== null) {
            return;
        }
        $this->drainTimer = $this->loop->defer(function (): void {
            $this->drainTimer = null;
            if (!$this->closed) {
                $this->drain();
            }
        });
    }

    /** @throws \Throwable */
    private function startMux(int $id, Http2PoolSlot $slot, Connection $connection): void
    {
        if (!$this->key->acceptsTransport($connection)
            || VerifiedOutboundTlsPeers::peerName($connection) === null
            || VerifiedOutboundTlsPeers::policyFingerprint($connection) === null
            || VerifiedOutboundTlsPeers::port($connection) !== $this->endpoint->port) {
            throw new RuntimeException('H2 pool requires complete native TLS origin provenance.');
        }
        PoolTransportIdentity::bind($connection, $this->key->id());
        $slot->mux = new Http2MultiplexConnection($this->loop, $connection, function () use ($id, $slot): void {
            if (($this->slots[$id] ?? null) === $slot && !$slot->retiring) {
                $slot->clearTimer($this->loop);
                $slot->ready = true;
                $this->scheduleDrain();
            }
        }, $this->maxStreams);
        $slot->mux->observeCapacity($this->scheduleDrain(...));
        $slot->mux->start();
    }
}
