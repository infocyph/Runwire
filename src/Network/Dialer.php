<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Enum\DialAttemptPhase;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\Internal\ClientTlsHandshake;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\DialAttemptLifecycle;
use Infocyph\Runwire\Network\Internal\TransientTransportException;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/**
 * Nonblocking numeric-TCP and Unix outgoing connector with exactly-once completion.
 *
 * Hostname resolution must be supplied by a future off-loop DNS stage; this
 * connector deliberately never falls back to synchronous system DNS.
 */
final class Dialer
{
    private readonly int $ownerPid;

    private ?ByteBudget $bufferBudget = null;

    private bool $closed = false;

    private ?OutboundDescriptorBudget $descriptorBudget = null;

    private int $nextId = 1;

    /**
     * @var array<int, array{
     *   stream:resource, state:DialAttemptLifecycle,
     *   callback:Closure, options:DialOptions, tcp:bool, candidateIp:?string, candidatePort:?int,
     *   watcher:?int, timer:?int, subscription:?CancellationSubscription,
     *   tls:?ClientTlsHandshake, descriptor:?int
     * }>
     */
    private array $pending = [];

    /** @var array<int, array{watcher:?int,timer:?int,tls:?ClientTlsHandshake}> */
    private array $retiring = [];

    /**
     * Create a loop-bound outgoing connector with a strict pending socket limit.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(private readonly LoopInterface $loop, private readonly int $maxPending = 64)
    {
        if ($maxPending < 1 || $maxPending > 65_536) {
            throw new InvalidArgumentException('Maximum pending dial count must be 1–65536.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Unable to establish outbound dial process ownership.');
        }
        $this->ownerPid = $pid;
    }

    /**
     * Cancel one pending dial without invoking its completion twice.
     * @throws \Throwable
     */
    public function cancel(int $id): bool
    {
        $this->assertProcessOwner();
        if (!array_key_exists($id, $this->pending)) {
            return false;
        }
        $this->finish($id, null, new CancelledException(CancellationReason::HOST_CANCELLED));

        return true;
    }

    /**
     * Close all pending sockets and reject future attempts.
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
        foreach (array_keys($this->retiring) as $id) {
            $failure = $this->retireHandles($id);
            $error ??= $failure;
        }
        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * Launch a numeric TCP or Unix-domain stream dial without blocking the loop.
     *
     * @param callable(?Connection, ?Throwable):void $completion
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    public function connect(
        DialEndpoint|string $endpoint,
        callable $completion,
        ?DialOptions $options = null,
    ): int {
        $this->assertProcessOwner();
        if ($this->closed) {
            throw new LogicException('Dialer is closed.');
        }
        if (count($this->pending) + count($this->retiring) >= $this->maxPending) {
            throw new OverflowException('Concurrent dial capacity exhausted.');
        }
        $endpoint = is_string($endpoint) ? DialEndpoint::parse($endpoint) : $endpoint;
        if ($endpoint->scheme === 'tcp' && !$endpoint->isIpLiteral) {
            throw new InvalidArgumentException('Hostname dialing requires a nonblocking DNS resolver; synchronous DNS is forbidden.');
        }
        if (!function_exists('socket_import_stream') || !function_exists('socket_get_option')) {
            throw new RuntimeException('Nonblocking connection verification requires the optional sockets extension.');
        }
        $options ??= new DialOptions();
        if ($options->tls !== null && $endpoint->scheme !== 'tcp') {
            throw new InvalidArgumentException('Client TLS is supported only over TCP, not Unix-domain sockets.');
        }
        self::assertAddressPolicy($endpoint, $options);
        if ($this->nextId === PHP_INT_MAX) {
            throw new OverflowException('Dial identifiers exhausted.');
        }
        $descriptor = $this->descriptorBudget?->acquire();
        $stream = $this->open($endpoint, $descriptor);
        $state = new DialAttemptLifecycle();
        $state->transition(DialAttemptPhase::CONNECTING);

        $id = $this->nextId++;
        $this->pending[$id] = [
            'stream' => $stream,
            'state' => $state,
            'callback' => Closure::fromCallable($completion),
            'options' => $options,
            'tcp' => $endpoint->scheme === 'tcp',
            'candidateIp' => $endpoint->host,
            'candidatePort' => $endpoint->port,
            'watcher' => null,
            'timer' => null,
            'subscription' => null,
            'tls' => null,
            'descriptor' => $descriptor,
        ];

        try {
            $this->pending[$id]['watcher'] = $this->loop->onWritable($stream, function () use ($id): void {
                $this->ready($id);
            });
            $this->attachDeadline($id, $options);
            $this->attachCancellation($id, $options);
        } catch (Throwable $error) {
            $this->release($id);

            throw $error;
        }

        return $id;
    }

    /**
     * Number of pending, not-yet-handed-off outgoing sockets.
     * @throws \LogicException
     */
    public function pendingCount(): int
    {
        $this->assertProcessOwner();

        return count($this->pending);
    }

    /**
     * Report unresolved reactor retirement independently of settled socket counts.
     * @throws \LogicException
     */
    public function retirementPending(): bool
    {
        $this->assertProcessOwner();

        return $this->retiring !== [];
    }

    /**
     * Share the queued-byte ceiling across subsequently established connections.
     * @throws \LogicException
     */
    public function withBufferBudget(ByteBudget $budget): self
    {
        $this->assertProcessOwner();
        if ($this->closed || $this->nextId !== 1 || $this->bufferBudget !== null) {
            throw new LogicException('Buffer budget must be configured once before the first dial.');
        }
        $this->bufferBudget = $budget;

        return $this;
    }

    /**
     * Share a process-local descriptor budget across dialers and their established connections.
     * @throws \LogicException
     */
    public function withDescriptorBudget(OutboundDescriptorBudget $budget): self
    {
        $this->assertProcessOwner();
        if ($this->closed || $this->nextId !== 1 || $this->descriptorBudget !== null) {
            throw new LogicException('Descriptor budget must be configured once before the first dial.');
        }
        $this->descriptorBudget = $budget;

        return $this;
    }

    /**
     * Validate a restricted destination before opening its socket.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private static function assertAddressPolicy(DialEndpoint $endpoint, DialOptions $options): void
    {
        if ($options->addressPolicy === null) {
            return;
        }
        if ($endpoint->scheme !== 'tcp') {
            throw new InvalidArgumentException('IP-based outbound address policy requires TCP.');
        }

        $options->addressPolicy->assertCandidate($endpoint->host ?? '');
    }

    /**
     * @return resource
     * @throws \RuntimeException
     */
    private static function openSocket(DialEndpoint $endpoint): mixed
    {
        $errorCode = 0;
        $error = '';
        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            // This intentionally dials a caller-authorized endpoint. When URL
            // input is untrusted, the caller must provide OutboundAddressPolicy;
            // it verifies both resolved candidates and the actual connected peer.
            $stream = stream_socket_client(
                $endpoint->uri,
                $errorCode,
                $error,
                0.0,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
                // Never inherit process-global TLS options from another request,
                // test, or connection (including a stale client certificate).
                stream_context_create(),
            );
        } finally {
            restore_error_handler();
        }
        if (!is_resource($stream)) {
            throw new RuntimeException(sprintf('Could not create outgoing socket: %s (%d).', $error, $errorCode));
        }
        if (!stream_set_blocking($stream, false)) {
            fclose($stream);

            throw new RuntimeException('Cannot make outgoing socket nonblocking.');
        }

        return $stream;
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
     * @throws \LogicException
     * @throws \OverflowException
     */
    private function attachCancellation(int $id, DialOptions $options): void
    {
        $token = $options->cancellation;
        if ($token === null || !array_key_exists($id, $this->pending)) {
            return;
        }
        $subscription = $token->onCancel(function () use ($id, $token): void {
            $this->finish($id, null, new CancelledException($token->reason() ?? CancellationReason::HOST_CANCELLED));
        });
        if (array_key_exists($id, $this->pending)) {
            $this->pending[$id]['subscription'] = $subscription;
        } else {
            $subscription->unsubscribe();
        }
    }

    private function attachDeadline(int $id, DialOptions $options): void
    {
        $delay = $options->connectTimeoutSeconds;
        foreach ([$options->deadline, $options->cancellation?->deadline()] as $deadline) {
            $remaining = $deadline?->remainingSeconds();
            if ($remaining !== null) {
                $delay = min($delay, $remaining);
            }
        }
        $this->pending[$id]['timer'] = $this->loop->delay(max(0, $delay), function () use ($id): void {
            $this->finish($id, null, new RuntimeException('Connection attempt deadline expired.'));
        });
    }

    /**
     * @param resource $stream
     * @throws \RuntimeException
     */
    private function checkConnected(mixed $stream): void
    {
        $socket = socket_import_stream($stream);
        if ($socket === false) {
            throw new RuntimeException('Could not inspect outgoing socket state.');
        }
        $error = socket_get_option($socket, SOL_SOCKET, SO_ERROR);
        if (!is_int($error)) {
            throw new RuntimeException('Could not verify outgoing connection status.');
        }
        if ($error !== 0) {
            $message = 'Outgoing connection failed: ' . socket_strerror($error);

            throw in_array($error, [SOCKET_ECONNREFUSED, SOCKET_ECONNRESET, SOCKET_ETIMEDOUT, SOCKET_ENETUNREACH, SOCKET_EHOSTUNREACH], true)
                ? new TransientTransportException($message, $error)
                : new RuntimeException($message, $error);
        }
    }

    /**
     * @throws \Throwable
     */
    private function finish(int $id, ?Connection $connection, ?Throwable $error): void
    {
        $job = $this->pending[$id] ?? null;
        if ($job === null) {
            return;
        }

        try {
            $this->release($id, $connection !== null, $error instanceof CancelledException);
        } catch (Throwable $cleanupFailure) {
            try {
                $connection?->abort();
            } finally {
                ($job['callback'])(null, $error ?? $cleanupFailure);
            }

            throw $cleanupFailure;
        }
        if ($error !== null) {
            ($job['callback'])(null, $error);

            return;
        }
        ($job['callback'])($connection, null);
    }

    /**
     * @throws \Throwable
     */
    private function handoff(int $id, ?string $protocol): void
    {
        $job = $this->pending[$id] ?? null;
        if ($job === null) {
            return;
        }

        try {
            $job['state']->transition(DialAttemptPhase::READY);
            $connection = ConnectionFactory::dialed(
                $job['state'],
                $this->loop,
                $job['stream'],
                limits: $job['options']->connectionLimits ?? new ConnectionLimits(),
                negotiatedProtocol: $protocol,
                encrypted: $job['options']->tls !== null,
                bufferBudget: $this->bufferBudget,
                tcpTransport: $job['tcp'],
                tcpNoDelayOverride: $job['options']->tcpNoDelay,
                strictTlsPeerEof: $job['options']->tls !== null,
            );
            if ($job['options']->tls !== null) {
                VerifiedOutboundTlsPeers::registerPolicy($connection, $job['options']->tls, $job['candidatePort']);
            }
            $this->transferDescriptor($connection, $job['descriptor']);
        } catch (Throwable $error) {
            $this->finish($id, null, $error);

            return;
        }
        $this->finish($id, $connection, null);
    }

    /**
     * @return resource
     * @throws \Throwable
     */
    private function open(DialEndpoint $endpoint, ?int $descriptor): mixed
    {
        try {
            return self::openSocket($endpoint);
        } catch (Throwable $error) {
            $this->releaseDescriptor($descriptor);

            throw $error;
        }
    }

    /**
     * @throws \Throwable
     */
    private function ready(int $id): void
    {
        $job = $this->pending[$id] ?? null;
        if ($job === null) {
            return;
        }

        try {
            $this->checkConnected($job['stream']);
            if ($job['options']->addressPolicy !== null) {
                $peer = stream_socket_get_name($job['stream'], true);
                if (!is_string($peer)) {
                    throw new RuntimeException('Cannot verify connected peer for outbound address policy.');
                }
                $job['options']->addressPolicy->assertConnected($job['candidateIp'] ?? '', $peer);
            }
            if ($job['options']->tls !== null) {
                if ($job['watcher'] !== null) {
                    $this->loop->cancel($job['watcher']);
                }
                $job['state']->transition(DialAttemptPhase::HANDSHAKING);
                $tls = ClientTlsHandshake::start(
                    $this->loop,
                    $job['stream'],
                    $job['options']->tls,
                    function (?string $protocol) use ($id): void {
                        $this->handoff($id, $protocol);
                    },
                    function (Throwable $error) use ($id): void {
                        $this->finish($id, null, $error);
                    },
                );
                $job['watcher'] = null;
                $job['tls'] = $tls;
                $this->pending[$id] = $job;

                return;
            }

            $this->handoff($id, null);
        } catch (Throwable $error) {
            $this->finish($id, null, $error);

            return;
        }
    }

    /**
     * @throws \Throwable
     */
    private function release(int $id, bool $handedOff = false, bool $cancelled = false): void
    {
        $job = $this->pending[$id] ?? null;
        if ($job === null) {
            return;
        }
        unset($this->pending[$id]);

        $this->retiring[$id] = [
            'watcher' => $job['watcher'],
            'timer' => $job['timer'],
            'tls' => $job['tls'],
        ];
        $failure = $this->retireHandles($id);
        $job['subscription']?->unsubscribe();

        if (!$handedOff) {
            $failure = ConnectionCallbackDispatcher::retire($failure, function () use ($job, $cancelled): void {
                $this->retireSocket($job['stream'], $job['descriptor'], $job['state'], $cancelled);
            });
        }
        if ($failure !== null) {
            $this->retireHandles($id);

            throw $failure;
        }
    }

    /**
     * Return a reservation only after raw socket closure or failed creation.
     * @throws \LogicException
     */
    private function releaseDescriptor(?int $descriptor): void
    {
        if ($descriptor !== null) {
            $this->descriptorBudget?->release($descriptor);
        }
    }

    /** Retain only failed reactor handles for bounded explicit close retry. */
    private function retireHandles(int $id): ?Throwable
    {
        $handles = $this->retiring[$id] ?? null;
        if ($handles === null) {
            return null;
        }

        $failure = null;
        foreach (['watcher', 'timer'] as $key) {
            $handle = $handles[$key];
            if ($handle !== null) {
                try {
                    $this->loop->cancel($handle);
                    $handles[$key] = null;
                } catch (Throwable $error) {
                    $failure ??= $error;
                }
            }
        }

        try {
            $handles['tls']?->cancel();
            $handles['tls'] = null;
        } catch (Throwable $error) {
            $failure ??= $error;
        }

        if ($failure === null) {
            unset($this->retiring[$id]);
        } else {
            $this->retiring[$id] = $handles;
        }

        return $failure;
    }

    /**
     * Close the raw socket before returning capacity and retiring the attempt.
     * @throws \LogicException
     */
    private function retireSocket(mixed $stream, ?int $descriptor, DialAttemptLifecycle $state, bool $cancelled): void
    {
        if (is_resource($stream)) {
            fclose($stream);
        }
        $this->releaseDescriptor($descriptor);
        if (in_array($state->phase(), [
            DialAttemptPhase::CONNECTING,
            DialAttemptPhase::HANDSHAKING,
            DialAttemptPhase::READY,
        ], true)) {
            $state->transition($cancelled ? DialAttemptPhase::CANCELLED : DialAttemptPhase::FAILED);
        }
    }

    /**
     * Transfer the descriptor reservation to the established connection's close lifetime.
     * @throws \LogicException
     */
    private function transferDescriptor(Connection $connection, ?int $descriptor): void
    {
        $budget = $this->descriptorBudget;
        if ($descriptor !== null && $budget !== null) {
            $connection->retainDescriptorReservation(static function () use ($budget, $descriptor): void {
                $budget->release($descriptor);
            });
        }
    }
}
