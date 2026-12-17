<?php

declare(strict_types=1);

namespace Infocyph\Runwire;

use Closure;
use Infocyph\Runwire\Control\ControlOptions;
use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\Network\DatagramListener;
use Infocyph\Runwire\Network\Enum\StreamTransport;
use Infocyph\Runwire\Network\ListenerOptions;
use Infocyph\Runwire\Network\SocketActivation;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\UnixListener;
use Infocyph\Runwire\Network\UnixListenerOptions;
use Infocyph\Runwire\Runtime\AdmissionPolicy;
use Infocyph\Runwire\Runtime\DevelopmentWatchPolicy;
use Infocyph\Runwire\Runtime\Driver\SwooleDriver;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Runtime\Host\HostDriverFactory;
use Infocyph\Runwire\Runtime\Host\HostDriverInterface;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use Infocyph\Runwire\Runtime\Internal\ApplicationShutdown;
use Infocyph\Runwire\Runtime\Internal\BoundDatagramServer;
use Infocyph\Runwire\Runtime\Internal\BoundServer;
use Infocyph\Runwire\Runtime\Internal\BoundStreamServer;
use Infocyph\Runwire\Runtime\Internal\NativeDatagramWorker;
use Infocyph\Runwire\Runtime\Internal\NativeDescriptorBudget;
use Infocyph\Runwire\Runtime\Internal\NativeHttpWorker;
use Infocyph\Runwire\Runtime\Internal\NativeStreamWorker;
use Infocyph\Runwire\Runtime\Internal\NativeTopologyValidator;
use Infocyph\Runwire\Runtime\Internal\PortableNativeRuntime;
use Infocyph\Runwire\Runtime\RuntimeApplicationFactoryInterface;
use Infocyph\Runwire\Runtime\RuntimeApplicationInterface;
use Infocyph\Runwire\Runtime\RuntimeEnvironmentProbe;
use Infocyph\Runwire\Runtime\RuntimeSelection;
use Infocyph\Runwire\Runtime\RuntimeSelector;
use Infocyph\Runwire\Supervisor\Enum\WorkerRole;
use Infocyph\Runwire\Supervisor\Supervisor;
use Infocyph\Runwire\Supervisor\SupervisorEvent;
use Infocyph\Runwire\Supervisor\SupervisorStatus;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Configures and runs native or host-owned Runwire application runtimes.
 */
final class Runtime
{
    /** @var array<string, array{SocketActivation, int}> */
    private array $activatedListeners = [];

    private ?ControlOptions $controlOptions = null;

    private ?int $descriptorReserve = null;

    private ?DevelopmentWatchPolicy $developmentWatchPolicy = null;

    private ?RuntimeApplicationInterface $hostApplication = null;

    private ?HostDriverInterface $hostDriver = null;

    /** @var list<Closure(SupervisorEvent): void> */
    private array $lifecycleListeners = [];

    private ?PortableNativeRuntime $portableRuntime = null;

    private ?RuntimeSelection $selection = null;

    /** @var array<string, Server|StreamServer|DatagramServer> */
    private array $servers = [];

    private bool $started = false;

    private ?Supervisor $supervisor = null;

    private function __construct(
        private readonly RuntimeOptions $options,
        private readonly RuntimeEnvironmentProbe $environmentProbe,
        private readonly RuntimeSelector $selector,
    ) {}

    /**
     * Creates a runtime using the supplied or default options.
     * @throws \InvalidArgumentException
     */
    public static function create(?RuntimeOptions $options = null): self
    {
        return new self(
            $options ?? new RuntimeOptions(),
            new RuntimeEnvironmentProbe(),
            new RuntimeSelector(),
        );
    }

    /**
     * Configures the native supervisor control endpoint before startup.
     * @throws \LogicException
     */
    public function control(ControlOptions $options): self
    {
        if ($this->started) {
            throw new LogicException('Runtime topology is frozen after run() starts.');
        }

        $this->controlOptions = $options;

        return $this;
    }

    /**
     * Opt in to conservative Linux startup descriptor budgeting; zero disables it.
     * Reserve covers additional non-inbound descriptors, including worker control and outgoing I/O.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function descriptorReserve(int $reserve): self
    {
        if ($this->started) {
            throw new LogicException('Runtime topology is frozen after run() starts.');
        }
        if ($reserve < 0) {
            throw new InvalidArgumentException('Native descriptor reserve cannot be negative.');
        }
        $this->descriptorReserve = $reserve === 0 ? null : $reserve;

        return $this;
    }

    /**
     * Registers a native HTTP, stream, or datagram server.
     * @throws \LogicException
     */
    public function listen(Server|StreamServer|DatagramServer $server): self
    {
        if ($this->started) {
            throw new LogicException('Runtime topology is frozen after run() starts.');
        }
        if (isset($this->servers[$server->name])) {
            throw new LogicException(sprintf('Server "%s" is already registered.', $server->name));
        }

        $this->servers[$server->name] = $server;

        return $this;
    }

    /**
     * Register a native server using an explicitly adopted listener at its exact configured endpoint.
     * @throws \LogicException
     */
    public function listenActivated(Server|StreamServer|DatagramServer $server, SocketActivation $activation, int $index): self
    {
        $endpoint = self::activatedEndpoint($server);
        if (!$activation->matches($index, $endpoint)) {
            throw new LogicException('Activated listener must match the configured server endpoint.');
        }
        foreach ($this->activatedListeners as [$owner, $claimedIndex]) {
            if ($owner === $activation && $claimedIndex === $index) {
                throw new LogicException('Activated listener is already registered.');
            }
        }
        $this->listen($server);
        $this->activatedListeners[$server->name] = [$activation, $index];

        return $this;
    }

    /**
     * @param callable(SupervisorEvent): void $listener
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     */
    public function onEvent(callable $listener): self
    {
        if ($this->portableRuntime !== null) {
            throw new RuntimeUnavailableException(
                'Supervisor lifecycle events are unavailable in the single-process native runtime.',
            );
        }

        $closure = Closure::fromCallable($listener);
        $this->lifecycleListeners[] = $closure;
        $this->supervisor?->onEvent($closure);

        return $this;
    }

    /**
     * Requests recycling of a server worker slot.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    public function recycle(string $serverName, int $slot): bool
    {
        $server = $this->servers[$serverName] ?? null;
        if ($server === null) {
            throw new LogicException(sprintf('Unknown server "%s".', $serverName));
        }
        if ($this->supervisor === null) {
            return false;
        }

        return $this->supervisor->recycle(self::serverGroupName($server), $slot);
    }

    /**
     * Requests a graceful native worker reload.
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     */
    public function reload(): void
    {
        if ($this->portableRuntime !== null) {
            throw new RuntimeUnavailableException(
                'Worker reload requires PCNTL/POSIX prefork capabilities and is unavailable in single-process mode.',
            );
        }

        $this->supervisor?->reload();
    }

    /**
     * Runs the configured native listener topology using prefork or portable single-process mode.
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function run(): void
    {
        if ($this->started) {
            throw new LogicException('A Runtime instance can only be run once.');
        }
        if ($this->servers === []) {
            throw new LogicException('At least one server must be registered before run().');
        }

        $this->started = true;
        $selection = $this->selector->select($this->options, $this->environmentProbe->probe());
        $this->selection = $selection;
        if ($selection->driver !== RuntimeDriver::NATIVE) {
            throw new RuntimeUnavailableException(sprintf(
                'Runtime driver "%s" is host-owned; use Runtime::serve() without Runwire listeners.',
                $selection->driver->value,
            ));
        }

        NativeTopologyValidator::assertSupported($this->servers, $selection, $this->options);
        if (!$selection->capabilities->ownsWorkerPool) {
            $this->assertPortableNativeConfiguration();
        }

        $bound = $this->bindServers(NativeDescriptorBudget::resolve($this->descriptorReserve, $this->servers, $selection->capabilities->ownsWorkerPool));

        $failure = null;

        try {
            if ($selection->capabilities->ownsWorkerPool) {
                $this->supervisor = $this->buildSupervisor($bound);
                $this->supervisor->run();
            } else {
                $this->portableRuntime = new PortableNativeRuntime($bound, $selection, $this->options);
                $this->portableRuntime->run();
            }
        } catch (Throwable $error) {
            $failure = $error;
        } finally {
            $this->portableRuntime = null;
            $this->supervisor = null;
        }

        ApplicationShutdown::resolve($failure, self::retireBound($bound, true));
    }

    /**
     * Returns the resolved runtime selection after startup begins.
     */
    public function selection(): ?RuntimeSelection
    {
        return $this->selection;
    }

    /**
     * @param callable(\Infocyph\Runwire\Http\HttpRequest, \Infocyph\Runwire\Http\ResponseWriterInterface): void $handler
     * @param callable(): void|null $requestCleanup
     * @param callable(): void|null $shutdown
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function serve(callable $handler, ?callable $requestCleanup = null, ?callable $shutdown = null): void
    {
        $context = $this->prepareHostRuntime();
        $this->runHostApplication(fn(RuntimeContext $worker): RuntimeApplication => new RuntimeApplication(
            $handler,
            $requestCleanup,
            $shutdown,
            $worker,
            $this->options->requestExecution,
            $this->options->applicationLifecycle,
            $this->options->admission,
        ), $context);
    }

    /**
     * Runs an application factory through the selected host-owned runtime driver.
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function serveApplication(RuntimeApplicationFactoryInterface $factory): void
    {
        $context = $this->prepareHostRuntime();
        $this->runHostApplication($factory->create(...), $context);
    }

    /**
     * Returns the current native supervisor status when running.
     */
    public function status(): ?SupervisorStatus
    {
        return $this->supervisor?->status();
    }

    /**
     * Requests host or native runtime shutdown.
     * @throws \Throwable
     */
    public function stop(bool $force = false): void
    {
        $failures = [];
        ApplicationShutdown::collect(
            $failures,
            function (): void {
                $this->hostApplication?->drain();
            },
            function (): void {
                $this->hostDriver?->stop();
            },
            function () use ($force): void {
                $this->portableRuntime?->stop($force);
            },
            function () use ($force): void {
                $this->supervisor?->stop($force);
            },
        );
        ApplicationShutdown::resolve(null, $failures);
    }

    /**
     * Configures development file watching before native runtime startup.
     * @throws \LogicException
     */
    public function watch(DevelopmentWatchPolicy $policy): self
    {
        if ($this->started) {
            throw new LogicException('Runtime topology is frozen after run() starts.');
        }

        $this->developmentWatchPolicy = $policy;

        return $this;
    }

    private static function activatedEndpoint(Server|StreamServer|DatagramServer $server): string
    {
        $scheme = match (true) {
            $server instanceof Server => $server->tls === null ? 'tcp' : 'tls',
            $server instanceof StreamServer => $server->tls === null ? $server->transport->value : 'tls',
            $server instanceof DatagramServer => 'udp',
        };
        $address = $scheme === 'tls' && str_starts_with($server->address, 'tcp://')
            ? substr($server->address, 6)
            : $server->address;

        return str_starts_with($address, $scheme . '://') ? $address : $scheme . '://' . $address;
    }

    /**
     * @throws \Throwable
     */
    private static function closeBound(BoundServer|BoundStreamServer|BoundDatagramServer $target, bool $master): void
    {
        if ($target instanceof BoundStreamServer && $target->listener instanceof UnixListener) {
            $target->listener->close($master);

            return;
        }
        $target->listener->close();
    }

    private static function groupPrefix(BoundServer|BoundStreamServer|BoundDatagramServer $target): string
    {
        return match (true) {
            $target instanceof BoundServer => 'http',
            $target instanceof BoundStreamServer => $target->definition->transport->value,
            $target instanceof BoundDatagramServer => 'udp',
        };
    }

    /**
     * @param array<string, BoundServer|BoundStreamServer|BoundDatagramServer> $bound
     * @return list<Throwable>
     */
    private static function retireBound(array $bound, bool $master): array
    {
        $failures = [];
        foreach (array_reverse($bound) as $target) {
            ApplicationShutdown::collect($failures, static function () use ($target, $master): void {
                self::closeBound($target, $master);
            });
        }

        return $failures;
    }

    private static function serverGroupName(Server|StreamServer|DatagramServer $server): string
    {
        $prefix = match (true) {
            $server instanceof Server => 'http',
            $server instanceof StreamServer => $server->transport->value,
            $server instanceof DatagramServer => 'udp',
        };

        return $prefix . ':' . $server->name;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function workerListenerOptions(
        ListenerOptions $options,
        int $workerLimit,
        AdmissionPolicy $admission,
        int $descriptorLimit = PHP_INT_MAX,
    ): ListenerOptions {
        return new ListenerOptions(
            backlog: $options->backlog,
            maxConnections: $admission->connectionLimit(min($options->maxConnections, $workerLimit, $descriptorLimit)),
            acceptBatchSize: $options->acceptBatchSize,
            socketContext: $options->socketContext,
            reusePort: $options->reusePort,
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function workerUnixOptions(StreamServer $server, AdmissionPolicy $admission, int $descriptorLimit = PHP_INT_MAX): UnixListenerOptions
    {
        $options = $server->unix ?? new UnixListenerOptions(listener: $server->listener);

        return new UnixListenerOptions(
            listener: self::workerListenerOptions($options->listener, $server->workerConnectionLimit, $admission, $descriptorLimit),
            removeStaleSocket: $options->removeStaleSocket,
            permissions: $options->permissions,
            unlinkOnClose: $options->unlinkOnClose,
        );
    }

    /**
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     */
    private function assertPortableNativeConfiguration(): void
    {
        if ($this->controlOptions !== null) {
            throw new RuntimeUnavailableException(
                'The native control endpoint requires PCNTL/POSIX prefork capabilities.',
            );
        }
        if ($this->developmentWatchPolicy?->enabled === true) {
            throw new RuntimeUnavailableException(
                'Development worker watching requires PCNTL/POSIX prefork capabilities.',
            );
        }
        if ($this->lifecycleListeners !== []) {
            throw new RuntimeUnavailableException(
                'Supervisor lifecycle events require PCNTL/POSIX prefork capabilities.',
            );
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ListenerException
     * @throws \InvalidArgumentException
     */
    private function bindActivatedServer(
        Server|StreamServer|DatagramServer $server,
        SocketActivation $activation,
        int $index,
        int $descriptorLimit,
    ): BoundServer|BoundStreamServer|BoundDatagramServer {
        if ($server instanceof DatagramServer) {
            return new BoundDatagramServer($server, DatagramListener::fromActivation($activation, $index, $server->options));
        }
        $options = self::workerListenerOptions(
            $server->listener,
            $server->workerConnectionLimit,
            $this->options->admission,
            $descriptorLimit,
        );
        if ($server instanceof StreamServer && $server->transport === StreamTransport::UNIX) {
            $unix = $server->unix === null
                ? new UnixListenerOptions(listener: $options, unlinkOnClose: false)
                : self::workerUnixOptions($server, $this->options->admission, $descriptorLimit);

            return new BoundStreamServer($server, UnixListener::fromActivation($activation, $index, $unix, $server->connection));
        }
        $listener = TcpListener::fromActivation($activation, $index, $options, $server->connection, $server->tls);

        return $server instanceof Server ? new BoundServer($server, $listener) : new BoundStreamServer($server, $listener);
    }

    /**
     * @return array<string, BoundServer|BoundStreamServer|BoundDatagramServer>
     * @throws \Throwable
     */
    private function bindServers(int $descriptorLimit = PHP_INT_MAX): array
    {
        $bound = [];

        try {
            foreach ($this->servers as $name => $server) {
                if (isset($this->activatedListeners[$name])) {
                    [$activation, $index] = $this->activatedListeners[$name];
                    $bound[$name] = $this->bindActivatedServer($server, $activation, $index, $descriptorLimit);

                    continue;
                }
                $bound[$name] = match (true) {
                    $server instanceof Server => new BoundServer(
                        $server,
                        TcpListener::bind(
                            $server->address,
                            self::workerListenerOptions(
                                $server->listener,
                                $server->workerConnectionLimit,
                                $this->options->admission,
                                $descriptorLimit,
                            ),
                            $server->connection,
                            $server->tls,
                        ),
                    ),
                    $server instanceof StreamServer => $this->bindStreamServer($server, $descriptorLimit),
                    $server instanceof DatagramServer => new BoundDatagramServer(
                        $server,
                        DatagramListener::bind($server->address, $server->options),
                    ),
                };
            }

            ApplicationShutdown::resolve(null, $this->retireActivationOwners());

            return $bound;
        } catch (Throwable $error) {
            ApplicationShutdown::resolve($error, [...self::retireBound($bound, true), ...$this->retireActivationOwners()]);

            throw $error;
        }
    }

    private function bindStreamServer(StreamServer $server, int $descriptorLimit = PHP_INT_MAX): BoundStreamServer
    {
        $listener = match ($server->transport) {
            StreamTransport::TCP => TcpListener::bind(
                $server->address,
                self::workerListenerOptions(
                    $server->listener,
                    $server->workerConnectionLimit,
                    $this->options->admission,
                    $descriptorLimit,
                ),
                $server->connection,
                $server->tls,
            ),
            StreamTransport::UNIX => UnixListener::bind(
                $server->address,
                self::workerUnixOptions($server, $this->options->admission, $descriptorLimit),
                $server->connection,
            ),
        };

        return new BoundStreamServer($server, $listener);
    }

    /**
     * @param array<string, BoundServer|BoundStreamServer|BoundDatagramServer> $bound
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function buildSupervisor(array $bound): Supervisor
    {
        $supervisor = new Supervisor(reloadPolicy: $this->options->reload);
        $this->configureSupervisor($supervisor);
        foreach ($bound as $name => $target) {
            $definition = $target->definition;
            $supervisor->group(WorkerGroup::callbacks(
                name: self::groupPrefix($target) . ':' . $name,
                count: $this->resolvedWorkerCount($definition->workers),
                factory: function (WorkerContext $context) use ($bound, $target): void {
                    $this->runNativeWorker($context, $bound, $target);
                },
                recyclePolicy: $this->options->workerRecycle,
                admissionPolicy: $this->options->admission,
                privilegeDropPolicy: $this->options->privilegeDrop,
                automaticReady: false,
                readyTimeoutSeconds: $definition->workerReadyTimeoutSeconds,
                shutdownTimeoutSeconds: $definition->workerShutdownTimeoutSeconds,
                role: $target instanceof BoundServer ? WorkerRole::HTTP : WorkerRole::CUSTOM,
            ));
        }

        return $supervisor;
    }

    /**
     * @throws \LogicException
     */
    private function configureSupervisor(Supervisor $supervisor): void
    {
        if ($this->controlOptions !== null) {
            $supervisor->control($this->controlOptions);
        }
        if ($this->developmentWatchPolicy !== null) {
            $supervisor->watch($this->developmentWatchPolicy);
        }
        foreach ($this->lifecycleListeners as $listener) {
            $supervisor->onEvent($listener);
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function hostRuntimeContext(): RuntimeContext
    {
        $selection = $this->selection ?? throw new LogicException('Runtime selection is unavailable before startup.');
        $capabilities = $selection->capabilities;
        $mode = match ($selection->driver) {
            RuntimeDriver::FPM => 'request',
            RuntimeDriver::FRANKENPHP => $capabilities->persistentApplication ? 'worker' : 'classic',
            RuntimeDriver::ROADRUNNER, RuntimeDriver::SWOOLE => 'worker',
            RuntimeDriver::AUTO, RuntimeDriver::NATIVE => throw new LogicException('Host runtime context requires a host-owned driver.'),
        };

        return RuntimeContext::fromCapabilities(
            $capabilities,
            $mode,
            concurrent: $capabilities->supportsRunwireCoroutines,
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function nativeRuntimeContext(WorkerContext $context): RuntimeContext
    {
        $selection = $this->selection ?? throw new LogicException('Runtime selection is unavailable before startup.');

        return RuntimeContext::fromCapabilities(
            $selection->capabilities,
            'native',
            workerSlot: $context->slot,
            generation: $context->generation,
            pid: $context->pid,
            concurrent: false,
        );
    }

    /**
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function prepareHostRuntime(): RuntimeContext
    {
        if ($this->started) {
            throw new LogicException('A Runtime instance can only be run once.');
        }
        if ($this->servers !== []) {
            throw new LogicException('Host-owned serve() cannot be combined with Runwire listeners.');
        }
        if (
            $this->controlOptions !== null
            || $this->developmentWatchPolicy?->enabled === true
            || $this->lifecycleListeners !== []
            || $this->descriptorReserve !== null
        ) {
            throw new LogicException('Host-owned serve() cannot use native supervisor control/event/watch or descriptor budgeting.');
        }

        $this->started = true;
        $selection = $this->selector->select($this->options, $this->environmentProbe->probe());
        $this->selection = $selection;
        if ($selection->driver === RuntimeDriver::NATIVE) {
            throw new RuntimeUnavailableException('The native runtime owns its listeners; configure listen() and call run().');
        }

        return $this->hostRuntimeContext();
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function resolvedWorkerCount(int $configured): int
    {
        $selection = $this->selection ?? throw new LogicException('Runtime selection is unavailable before startup.');

        return $selection->capabilities->resources->resolveWorkerCount($configured);
    }

    /** @return list<Throwable> */
    private function retireActivationOwners(): array
    {
        $failures = [];
        foreach ($this->activatedListeners as [$activation]) {
            ApplicationShutdown::collect($failures, $activation->close(...));
        }
        $this->activatedListeners = [];

        return $failures;
    }

    /**
     * @param callable(RuntimeContext): RuntimeApplicationInterface $factory
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function runHostApplication(callable $factory, RuntimeContext $context): void
    {
        $selection = $this->selection ?? throw new LogicException('Runtime selection is unavailable before startup.');
        $this->hostDriver = new HostDriverFactory()->create($selection->driver, $this->options);

        try {
            if ($this->hostDriver instanceof SwooleDriver) {
                $this->hostDriver->runFactory($factory, $context);

                return;
            }
            $application = $factory($context);
            $this->hostApplication = $application;
            $this->hostDriver->run($application);
        } finally {
            $this->hostApplication = null;
            $this->hostDriver = null;
        }
    }

    /**
     * @param array<string, BoundServer|BoundStreamServer|BoundDatagramServer> $bound
     * @throws \Throwable
     */
    private function runNativeWorker(WorkerContext $context, array $bound, BoundServer|BoundStreamServer|BoundDatagramServer $target): void
    {
        ApplicationShutdown::resolve(null, self::retireBound(
            array_filter($bound, static fn(BoundServer|BoundStreamServer|BoundDatagramServer $candidate): bool => $candidate !== $target),
            false,
        ));
        match (true) {
            $target instanceof BoundServer => NativeHttpWorker::run(
                $context,
                $target,
                $this->nativeRuntimeContext($context),
                $this->options->requestExecution,
                $this->options->applicationLifecycle,
                $this->options->diagnostics,
            ),
            $target instanceof BoundStreamServer => NativeStreamWorker::run(
                $context,
                $target,
                $this->options->diagnostics,
            ),
            $target instanceof BoundDatagramServer => NativeDatagramWorker::run(
                $context,
                $target,
                $this->options->diagnostics,
            ),
        };
    }
}
