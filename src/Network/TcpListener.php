<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Closure;
use Infocyph\Runwire\Exception\ListenerException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\Internal\ListenerSocketRetirement;
use Infocyph\Runwire\Network\Internal\TlsHandshake;
use LogicException;
use Throwable;

/**
 * Accepts non-blocking TCP connections and optionally upgrades them through TLS.
 */
final class TcpListener
{
    private int $acceptedConnections = 0;

    private bool $acceptPaused = false;

    private ?int $acceptWatcher = null;

    /** A bound socket can be inherited before start; active loop ownership cannot. */
    private ?int $activeOwnerPid = null;

    private ?ByteBudget $bufferBudget = null;

    private bool $closed = false;

    private int $closedBytesRead = 0;

    private int $closedBytesWritten = 0;

    private ?Closure $connectionCallback = null;

    /** @var array<int, Connection> */
    private array $connections = [];

    /** @var array<int, TlsHandshake> */
    private array $handshakes = [];

    private ?LoopInterface $loop = null;

    private int $rejectedConnections = 0;

    /** @param resource|null $stream */
    private function __construct(
        private mixed $stream,
        private readonly string $address,
        private readonly ListenerOptions $options,
        private readonly ConnectionLimits $connectionLimits,
        private readonly ?TlsOptions $tls,
    ) {}

    /**
     * Binds a TCP listener to the supplied address.
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    public static function bind(
        string $address,
        ?ListenerOptions $options = null,
        ?ConnectionLimits $connectionLimits = null,
        ?TlsOptions $tls = null,
    ): self {
        $options ??= new ListenerOptions();
        $connectionLimits ??= new ConnectionLimits();
        if ($tls !== null && (!extension_loaded('openssl') || !function_exists('stream_socket_enable_crypto'))) {
            throw new ListenerException('TLS listeners require the OpenSSL extension.');
        }
        $uri = self::normalizeAddress($address);
        $contextOptions = [
            'socket' => [
                ...$options->socketContext,
                'backlog' => $options->backlog,
            ],
        ];
        if ($tls !== null) {
            $contextOptions['ssl'] = $tls->context();
        }

        $context = stream_context_create($contextOptions);
        $errno = 0;
        $error = '';
        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $stream = stream_socket_server(
                $uri,
                $errno,
                $error,
                STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
                $context,
            );
        } finally {
            restore_error_handler();
        }
        if (!is_resource($stream)) {
            throw new ListenerException(sprintf(
                'Unable to bind TCP listener "%s": %s (%d).',
                $address,
                $error !== '' ? $error : 'unknown error',
                $errno,
            ));
        }

        if (!stream_set_blocking($stream, false)) {
            fclose($stream);

            throw new ListenerException(sprintf('Unable to make TCP listener "%s" non-blocking.', $address));
        }
        $boundAddress = stream_socket_get_name($stream, false);

        return new self(
            $stream,
            is_string($boundAddress) ? $boundAddress : $address,
            $options,
            $connectionLimits,
            $tls,
        );
    }

    /**
     * Take a validated inherited listener with explicit plaintext or TLS ownership, without rebinding.
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    public static function fromActivation(
        SocketActivation $activation,
        int $index,
        ?ListenerOptions $options = null,
        ?ConnectionLimits $connectionLimits = null,
        ?TlsOptions $tls = null,
    ): self {
        $options ??= new ListenerOptions();
        $connectionLimits ??= new ConnectionLimits();
        if ($options->socketContext !== []) {
            throw new ListenerException('Inherited TCP requires service-manager-owned socket options.');
        }
        [$stream, $address] = $activation->take($index, $tls === null ? 'tcp' : 'tls');
        if ($tls !== null) {
            try {
                if (!extension_loaded('openssl') || stream_get_meta_data($stream)['stream_type'] !== 'tcp_socket/ssl'
                    || !stream_context_set_options($stream, ['ssl' => $tls->context()])) {
                    throw new ListenerException('Inherited TLS requires a verified native OpenSSL transport.');
                }
            } catch (Throwable $error) {
                try {
                    fclose($stream);
                } catch (Throwable) {
                    // Preserve the TLS setup failure.
                }

                throw new ListenerException('Unable to configure inherited TLS listener.', previous: $error);
            }
        }

        return new self($stream, $address, $options, $connectionLimits, $tls);
    }

    /**
     * Immediately aborts every active connection.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function abortConnections(): void
    {
        $this->assertActiveProcessOwner();
        $failure = null;
        foreach ($this->connections as $connection) {
            try {
                $connection->abort();
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Returns the total number of accepted client connections.
     */
    public function acceptedConnections(): int
    {
        return $this->acceptedConnections;
    }

    /**
     * Returns the number of currently active connections.
     */
    public function activeConnections(): int
    {
        return count($this->connections);
    }

    /**
     * Returns the listener's bound address.
     */
    public function address(): string
    {
        return $this->address;
    }

    /**
     * Returns cumulative bytes read across active and closed connections.
     */
    public function bytesRead(): int
    {
        $total = $this->closedBytesRead;
        foreach ($this->connections as $connection) {
            $total += $connection->bytesRead();
        }

        return $total;
    }

    /**
     * Returns cumulative bytes written across active and closed connections.
     */
    public function bytesWritten(): int
    {
        $total = $this->closedBytesWritten;
        foreach ($this->connections as $connection) {
            $total += $connection->bytesWritten();
        }

        return $total;
    }

    /**
     * Closes the listener and cancels pending TLS handshakes.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertActiveProcessOwner();
        $this->closed = true;
        $this->connectionCallback = null;
        $failure = ListenerSocketRetirement::close($this->loop, $this->acceptWatcher, $this->stream);
        $failure = $this->retireHandshakes($failure);
        if ($this->acceptWatcher === null) {
            $this->loop = null;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Begins graceful closure of all active connections.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function closeConnectionsGracefully(): void
    {
        $this->assertActiveProcessOwner();
        $failure = null;
        foreach ($this->connections as $connection) {
            try {
                $connection->closeGracefully();
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Reports whether the listener is currently accepting connections.
     */
    public function isAccepting(): bool
    {
        return !$this->closed && !$this->acceptPaused && $this->acceptWatcher !== null;
    }

    /**
     * Reports whether the listener has been closed.
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Returns the configured concurrent connection ceiling.
     */
    public function maxConnections(): int
    {
        return $this->options->maxConnections;
    }

    /**
     * Temporarily pauses accepting new connections.
     * @throws \LogicException
     */
    public function pauseAccepting(): void
    {
        $this->assertActiveProcessOwner();
        if ($this->closed) {
            return;
        }
        $this->acceptPaused = true;
        $this->syncAcceptWatcher();
    }

    /**
     * Returns the number of TLS handshakes currently in progress.
     */
    public function pendingHandshakes(): int
    {
        return count($this->handshakes);
    }

    /**
     * Returns the total number of rejected connection attempts.
     */
    public function rejectedConnections(): int
    {
        return $this->rejectedConnections;
    }

    /**
     * Resumes accepting connections after a pause.
     * @throws \LogicException
     */
    public function resumeAccepting(): void
    {
        $this->assertActiveProcessOwner();
        if ($this->closed) {
            return;
        }
        $this->acceptPaused = false;
        $this->syncAcceptWatcher();
    }

    /**
     * Attach a shared worker buffer budget before the listener starts.
     * @throws \LogicException
     */
    public function setBufferBudget(ByteBudget $budget): void
    {
        if ($this->loop !== null) {
            throw new LogicException('Listener buffer budget must be configured before start.');
        }

        $this->bufferBudget = $budget;
    }

    /**
     * @param callable(Connection): void $onConnection
     * @throws \LogicException
     */
    public function start(LoopInterface $loop, callable $onConnection): void
    {
        $this->assertActiveProcessOwner();
        if ($this->closed) {
            throw new LogicException('Closed listener cannot be started.');
        }
        if ($this->loop !== null) {
            throw new LogicException('Listener is already attached to an event loop.');
        }

        $ownerPid = getmypid();
        if (!is_int($ownerPid)) {
            throw new LogicException('Unable to establish active TCP listener process ownership.');
        }
        $this->activeOwnerPid = $ownerPid;
        $this->loop = $loop;
        $this->connectionCallback = Closure::fromCallable($onConnection);
        $this->syncAcceptWatcher();
    }

    private static function ignoreAcceptWarning(int $severity, string $message): bool
    {
        return $severity === E_WARNING
            && str_starts_with($message, 'stream_socket_accept(): Accept failed:');
    }

    /** A TLS callback may deliver an already-closed native stream handle. */
    private static function isLiveAcceptedStream(mixed $stream): bool
    {
        return is_resource($stream);
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    private static function normalizeAddress(string $address): string
    {
        if (str_contains($address, '://')) {
            if (!str_starts_with($address, 'tcp://')) {
                throw new ListenerException('TcpListener accepts only tcp:// addresses.');
            }

            return $address;
        }

        return 'tcp://' . $address;
    }

    /**
     * @throws \Throwable
     */
    private function activateConnection(mixed $stream, ?string $peer, ?string $local, ?string $protocol): void
    {
        $this->assertActiveProcessOwner();
        $loop = $this->loop;
        $callback = $this->connectionCallback;
        if (!is_resource($stream)) {
            ++$this->rejectedConnections;

            return;
        }
        if ($loop === null || $callback === null) {
            fclose($stream);
            ++$this->rejectedConnections;

            return;
        }

        try {
            $connection = ConnectionFactory::accepted(
                $loop,
                $stream,
                $this->connectionLimits,
                $peer,
                $local,
                $protocol,
                $this->tls !== null,
                $this->bufferBudget,
                tcpTransport: true,
                tcpNoDelayOverride: array_key_exists('tcp_nodelay', $this->options->socketContext)
                    ? (bool) $this->options->socketContext['tcp_nodelay']
                    : null,
            );
        } catch (Throwable $error) {
            fclose($stream);
            ++$this->rejectedConnections;

            throw $error;
        }
        $id = spl_object_id($connection);
        $this->connections[$id] = $connection;
        $connection->onClose(function (Connection $closed) use ($id): void {
            $this->closedBytesRead += $closed->bytesRead();
            $this->closedBytesWritten += $closed->bytesWritten();
            unset($this->connections[$id]);
            $this->syncAcceptWatcher();
        });

        try {
            $callback($connection);
        } catch (Throwable $throwable) {
            try {
                $connection->abort();
            } catch (Throwable) {
                // Preserve the originating connection callback failure.
            }

            throw $throwable;
        }
    }

    /**
     * @throws \LogicException
     */
    private function assertActiveProcessOwner(): void
    {
        if ($this->activeOwnerPid !== null && getmypid() !== $this->activeOwnerPid) {
            throw new LogicException('An active listener cannot cross a fork; bind before forking and start on the child loop.');
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function handleAccept(): void
    {
        $this->assertActiveProcessOwner();
        $loop = $this->loop;
        $callback = $this->connectionCallback;
        $listener = $this->stream;
        if ($this->closed || $loop === null || $callback === null || !is_resource($listener)) {
            return;
        }

        for ($accepted = 0; $accepted < $this->options->acceptBatchSize; ++$accepted) {
            if ($this->load() >= $this->options->maxConnections) {
                break;
            }

            $peer = null;
            set_error_handler(self::ignoreAcceptWarning(...));

            try {
                $client = stream_socket_accept($listener, 0, $peer);
            } finally {
                restore_error_handler();
            }

            if (!is_resource($client)) {
                break;
            }

            if (!stream_set_blocking($client, false)) {
                fclose($client);
                ++$this->rejectedConnections;

                continue;
            }
            ++$this->acceptedConnections;
            $this->startAcceptedConnection($loop, $client, $peer);
        }

        $this->syncAcceptWatcher();
    }

    private function load(): int
    {
        return count($this->connections) + count($this->handshakes);
    }

    /** Retain rejected handshake retirement for an explicit close retry. */
    private function retireHandshakes(?Throwable $failure): ?Throwable
    {
        foreach ($this->handshakes as $id => $handshake) {
            try {
                $handshake->cancel();
                unset($this->handshakes[$id]);
            } catch (Throwable $error) {
                $this->handshakes[$id] = $handshake;
                $failure ??= $error;
            }
        }

        return $failure;
    }

    /**
     * An external TLS callback may observe a closed handle.
     *
     * @param resource $client
     * @throws \Throwable
     */
    private function startAcceptedConnection(LoopInterface $loop, mixed $client, mixed $peer): void
    {
        $local = stream_socket_get_name($client, false);
        $peerAddress = is_string($peer) ? $peer : null;
        $localAddress = is_string($local) ? $local : null;
        if ($this->tls === null) {
            $this->activateConnection($client, $peerAddress, $localAddress, null);

            return;
        }

        $id = get_resource_id($client);
        $this->handshakes[$id] = TlsHandshake::start(
            $loop,
            $client,
            $this->tls,
            function (mixed $stream, ?string $protocol) use ($id, $peerAddress, $localAddress): void {
                unset($this->handshakes[$id]);
                if (!self::isLiveAcceptedStream($stream)) {
                    ++$this->rejectedConnections;
                    $this->syncAcceptWatcher();

                    return;
                }
                $this->activateConnection($stream, $peerAddress, $localAddress, $protocol);
                $this->syncAcceptWatcher();
            },
            function () use ($id): void {
                unset($this->handshakes[$id]);
                ++$this->rejectedConnections;
                $this->syncAcceptWatcher();
            },
        );
    }

    private function syncAcceptWatcher(): void
    {
        $loop = $this->loop;
        $stream = $this->stream;
        $shouldWatch = !$this->closed
            && !$this->acceptPaused
            && $loop !== null
            && is_resource($stream)
            && $this->load() < $this->options->maxConnections;

        if ($shouldWatch && $this->acceptWatcher === null) {
            $this->acceptWatcher = $loop->onReadable(
                $stream,
                function (): void {
                    $this->handleAccept();
                },
            );

            return;
        }

        if (!$shouldWatch && $this->acceptWatcher !== null && $loop !== null) {
            $loop->cancel($this->acceptWatcher);
            $this->acceptWatcher = null;
        }
    }
}
