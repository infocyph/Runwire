<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Closure;
use Infocyph\Runwire\Exception\ListenerException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\Internal\ListenerSocketRetirement;
use LogicException;
use Throwable;

/**
 * Accepts non-blocking Unix-domain stream connections on a filesystem socket.
 */
final class UnixListener
{
    private int $acceptedConnections = 0;

    private bool $acceptPaused = false;

    private ?int $acceptWatcher = null;

    private ?ByteBudget $bufferBudget = null;

    private bool $closed = false;

    private int $closedBytesRead = 0;

    private int $closedBytesWritten = 0;

    private ?Closure $connectionCallback = null;

    /** @var array<int, Connection> */
    private array $connections = [];

    private ?LoopInterface $loop = null;

    private int $rejectedConnections = 0;

    private bool $unlinkPending = false;

    /**
     * @param resource|null $stream
     * @param array{dev: int, ino: int} $socketIdentity
     */
    private function __construct(
        private mixed $stream,
        private readonly string $path,
        private readonly UnixListenerOptions $options,
        private readonly ConnectionLimits $connectionLimits,
        private readonly array $socketIdentity,
    ) {}

    /**
     * Binds a Unix-domain listener at the supplied absolute socket path.
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    public static function bind(
        string $path,
        ?UnixListenerOptions $options = null,
        ?ConnectionLimits $connectionLimits = null,
    ): self {
        $options ??= new UnixListenerOptions();
        $connectionLimits ??= new ConnectionLimits();

        self::validatePath($path);
        self::preparePath($path, $options);
        $stream = self::openListener($path, $options);
        $identity = self::socketIdentity($path);
        if ($identity === null) {
            fclose($stream);

            throw new ListenerException('Unable to verify bound Unix socket identity.');
        }
        self::configureListener($stream, $path, $options, $identity);

        return new self($stream, $path, $options, $connectionLimits, $identity);
    }

    /**
     * Take a filesystem Unix listener while leaving its path and permissions with the service manager.
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    public static function fromActivation(
        SocketActivation $activation,
        int $index,
        ?UnixListenerOptions $options = null,
        ?ConnectionLimits $connectionLimits = null,
    ): self {
        $options ??= new UnixListenerOptions(unlinkOnClose: false);
        $connectionLimits ??= new ConnectionLimits();
        if ($options->unlinkOnClose || $options->removeStaleSocket || $options->permissions !== null
            || $options->listener->socketContext !== []) {
            throw new ListenerException('Inherited Unix socket path and socket options belong to the service manager.');
        }
        [$stream, $path] = $activation->take($index, 'unix');
        $identity = self::socketIdentity($path);
        if ($identity === null) {
            fclose($stream);

            throw new ListenerException('Inherited Unix path is no longer a filesystem socket.');
        }

        return new self($stream, $path, $options, $connectionLimits, $identity);
    }

    /**
     * Immediately aborts every active connection.
     * @throws \Throwable
     */
    public function abortConnections(): void
    {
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
     * Closes the listener and optionally unlinks its owned socket path.
     * @throws \Throwable
     */
    public function close(bool $unlinkPath = true): void
    {
        if (!$this->closed) {
            $this->unlinkPending = $unlinkPath;
        }
        $this->closed = true;
        $this->connectionCallback = null;
        $failure = ListenerSocketRetirement::close($this->loop, $this->acceptWatcher, $this->stream);
        if ($this->acceptWatcher === null) {
            $this->loop = null;
        }
        if ($this->unlinkPending) {
            try {
                $this->unlinkOwnedPath();
                $this->unlinkPending = false;
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Begins graceful closure of all active connections.
     * @throws \Throwable
     */
    public function closeConnectionsGracefully(): void
    {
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
        return $this->options->listener->maxConnections;
    }

    /**
     * Returns the bound Unix-domain socket path.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Temporarily pauses accepting new connections.
     */
    public function pauseAccepting(): void
    {
        $this->acceptPaused = true;
        $this->syncAcceptWatcher();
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
     */
    public function resumeAccepting(): void
    {
        if ($this->closed) {
            return;
        }
        $this->acceptPaused = false;
        $this->syncAcceptWatcher();
    }

    /**
     * Attach the worker-owned queued-byte budget before accepting connections.
     * @throws \LogicException
     */
    public function setBufferBudget(ByteBudget $budget): void
    {
        if ($this->loop !== null || $this->closed) {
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
        if ($this->closed) {
            throw new LogicException('Closed Unix listener cannot be started.');
        }
        if ($this->loop !== null) {
            throw new LogicException('Unix listener is already attached to an event loop.');
        }
        $this->loop = $loop;
        $this->connectionCallback = Closure::fromCallable($onConnection);
        $this->syncAcceptWatcher();
    }

    /**
     * @param resource $stream
     * @param array{dev:int,ino:int} $identity
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    private static function configureListener(mixed $stream, string $path, UnixListenerOptions $options, array $identity): void
    {
        if (!stream_set_blocking($stream, false)) {
            self::discardListener($stream, $path, $identity);

            throw new ListenerException(sprintf('Unable to make Unix listener "%s" non-blocking.', $path));
        }
        if ($options->permissions !== null && (self::socketIdentity($path) !== $identity || !chmod($path, $options->permissions))) {
            self::discardListener($stream, $path, $identity);

            throw new ListenerException(sprintf('Unable to set Unix socket permissions on "%s".', $path));
        }
    }

    private static function connectionRefused(?int $errno): bool
    {
        if ($errno === null) {
            return false;
        }
        if (defined('SOCKET_ECONNREFUSED')) {
            return $errno === constant('SOCKET_ECONNREFUSED');
        }

        return $errno === match (PHP_OS_FAMILY) {
            'Linux' => 111,
            'Darwin', 'BSD' => 61,
            'Windows' => 10061,
            default => null,
        };
    }

    /**
     * @param resource $stream
     * @param array{dev:int,ino:int} $identity
     */
    private static function discardListener(mixed $stream, string $path, array $identity): void
    {
        fclose($stream);
        if (self::socketIdentity($path) === $identity) {
            unlink($path);
        }
    }

    private static function ignoreAcceptWarning(int $severity, string $message): bool
    {
        return $severity === E_WARNING
            && str_starts_with($message, 'stream_socket_accept(): Accept failed:');
    }

    /**
     * @return resource
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    private static function openListener(string $path, UnixListenerOptions $options): mixed
    {
        $context = stream_context_create([
            'socket' => [
                ...$options->listener->socketContext,
                'backlog' => $options->listener->backlog,
            ],
        ]);
        $errno = 0;
        $error = '';
        $mask = umask();
        if ($options->permissions !== null) {
            umask($mask | (0o777 & ~$options->permissions));
        }

        try {
            $stream = stream_socket_server(
                'unix://' . $path,
                $errno,
                $error,
                STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
                $context,
            );
        } finally {
            if ($options->permissions !== null) {
                umask($mask);
            }
        }
        if (!is_resource($stream)) {
            throw new ListenerException(sprintf(
                'Unable to bind Unix listener "%s": %s (%d).',
                $path,
                $error !== '' ? $error : 'unknown error',
                $errno,
            ));
        }

        return $stream;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    private static function preparePath(string $path, UnixListenerOptions $options): void
    {
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (!$options->removeStaleSocket) {
            throw new ListenerException(sprintf('Unix socket path already exists: %s', $path));
        }
        $identity = self::socketIdentity($path);
        if ($identity === null) {
            throw new ListenerException(sprintf('Refusing to remove non-socket Unix path: %s', $path));
        }

        $errno = 0;
        $error = '';
        set_error_handler(static fn(): bool => true);

        try {
            $live = stream_socket_client(
                'unix://' . $path,
                $errno,
                $error,
                0.1,
                STREAM_CLIENT_CONNECT,
            );
        } finally {
            restore_error_handler();
        }
        if (is_resource($live)) {
            fclose($live);

            throw new ListenerException(sprintf('Refusing to replace live Unix socket path: %s', $path));
        }

        if (!self::connectionRefused($errno) || self::socketIdentity($path) !== $identity) {
            throw new ListenerException(sprintf('Unable to establish stale Unix socket ownership: %s', $path));
        }
        if (!unlink($path)) {
            throw new ListenerException(sprintf('Unable to remove existing Unix socket path: %s', $path));
        }
    }

    /** @return array{dev:int,ino:int}|null */
    private static function socketIdentity(string $path): ?array
    {
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        $entry = lstat($path);

        return $entry !== false && ($entry['mode'] & 0170000) === 0140000
            ? ['dev' => $entry['dev'], 'ino' => $entry['ino']]
            : null;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    private static function validatePath(string $path): void
    {
        if ($path === '' || $path[0] !== '/') {
            throw new ListenerException('Unix socket path must be absolute.');
        }
        if (strlen($path) > 100) {
            throw new ListenerException('Unix socket path is too long for portable sockaddr_un usage.');
        }
    }

    /**
     * @param resource $client
     * @param Closure(Connection): void $callback
     * @throws \Throwable
     */
    private function activateConnection(LoopInterface $loop, mixed $client, mixed $peer, Closure $callback): void
    {
        try {
            $connection = ConnectionFactory::accepted(
                $loop,
                $client,
                $this->connectionLimits,
                is_string($peer) && $peer !== '' ? $peer : null,
                $this->path,
                bufferBudget: $this->bufferBudget,
            );
        } catch (Throwable $error) {
            if (is_resource($client)) {
                fclose($client);
            }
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
        } catch (Throwable $failure) {
            try {
                $connection->abort();
            } catch (Throwable) {
                // Preserve the originating connection callback failure.
            }

            throw $failure;
        }
    }

    /**
     * @throws \Throwable
     */
    private function handleAccept(): void
    {
        $loop = $this->loop;
        $callback = $this->connectionCallback;
        $listener = $this->stream;
        if ($this->closed || $loop === null || $callback === null || !is_resource($listener)) {
            return;
        }
        for ($accepted = 0; $accepted < $this->options->listener->acceptBatchSize; ++$accepted) {
            if (count($this->connections) >= $this->options->listener->maxConnections) {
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
            $this->activateConnection($loop, $client, $peer, $callback);
        }
        $this->syncAcceptWatcher();
    }

    private function syncAcceptWatcher(): void
    {
        $loop = $this->loop;
        $stream = $this->stream;
        $shouldWatch = !$this->closed
            && !$this->acceptPaused
            && $loop !== null
            && is_resource($stream)
            && count($this->connections) < $this->options->listener->maxConnections;
        if ($shouldWatch && $this->acceptWatcher === null) {
            $this->acceptWatcher = $loop->onReadable($stream, fn() => $this->handleAccept());

            return;
        }
        if (!$shouldWatch && $this->acceptWatcher !== null && $loop !== null) {
            $loop->cancel($this->acceptWatcher);
            $this->acceptWatcher = null;
        }
    }

    private function unlinkOwnedPath(): void
    {
        if (!$this->options->unlinkOnClose) {
            return;
        }
        if (self::socketIdentity($this->path) === $this->socketIdentity) {
            unlink($this->path);
        }
    }
}
