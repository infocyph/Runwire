<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor;

use Infocyph\Runwire\Control\ControlOptions;
use Infocyph\Runwire\Control\ControlServer;
use Infocyph\Runwire\Exception\SupervisorException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Internal\StreamWriter;
use Infocyph\Runwire\Runtime\CgroupMemoryPressureProbe;
use Infocyph\Runwire\Runtime\DevelopmentWatchPolicy;
use Infocyph\Runwire\Runtime\Internal\DevelopmentWatcher;
use Infocyph\Runwire\Runtime\ProcessTreeMemoryProbe;
use Infocyph\Runwire\Supervisor\Enum\ChildExitAction;
use Infocyph\Runwire\Supervisor\Enum\ShutdownReason;
use Infocyph\Runwire\Supervisor\Enum\SupervisorEventType;
use Infocyph\Runwire\Supervisor\Enum\WorkerExitReason;
use Infocyph\Runwire\Supervisor\Enum\WorkerState;
use Infocyph\Runwire\Supervisor\Internal\ChildExitTransition;
use Infocyph\Runwire\Supervisor\Internal\ChildReaper;
use Infocyph\Runwire\Supervisor\Internal\ChildRecord;
use Infocyph\Runwire\Supervisor\Internal\ChildSet;
use Infocyph\Runwire\Supervisor\Internal\LifecycleEmitter;
use Infocyph\Runwire\Supervisor\Internal\ReadinessChannel;
use Infocyph\Runwire\Supervisor\Internal\ReloadCoordinator;
use Infocyph\Runwire\Supervisor\Internal\RestartCoordinator;
use Infocyph\Runwire\Supervisor\Internal\ShutdownCoordinator;
use Infocyph\Runwire\Supervisor\Internal\SignalBridge;
use Infocyph\Runwire\Supervisor\Internal\SupervisorAutoscaler;
use Infocyph\Runwire\Supervisor\Internal\SupervisorResources;
use Infocyph\Runwire\Supervisor\Internal\SupervisorStatusBuilder;
use Infocyph\Runwire\Supervisor\Internal\WorkerChildRuntime;
use Infocyph\Runwire\Supervisor\Internal\WorkerLifecycleCoordinator;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Manages native worker groups, lifecycle events, reloads, recycling, signals, and control-plane state.
 */
final class Supervisor
{
    private const int FORCE_CLEANUP_NANOSECONDS = 1_000_000_000;

    private const int NANOS_PER_SECOND = 1_000_000_000;

    private readonly SupervisorAutoscaler $autoscaler;

    private readonly LifecycleEmitter $events;

    private readonly LoopInterface $loop;

    private readonly int $masterPid;

    private readonly ReloadCoordinator $reloadCoordinator;

    private readonly SupervisorResources $resources;

    private readonly RestartCoordinator $restartCoordinator;

    private readonly string $runtimeId;

    private readonly ShutdownCoordinator $shutdownCoordinator;

    private readonly SignalBridge $signalBridge;

    private readonly WorkerLifecycleCoordinator $workerLifecycleCoordinator;

    /** @var array<int, ChildRecord> */
    private array $children = [];

    private ?ControlOptions $controlOptions = null;

    private ?ControlServer $controlServer = null;

    /** @var array<string, array<int, int>> */
    private array $currentSlots = [];

    private ?DevelopmentWatcher $developmentWatcher = null;

    private int $developmentWatcherFailures = 0;

    private ?DevelopmentWatchPolicy $developmentWatchPolicy = null;

    /** @var array<string, int> */
    private array $exitReasonCounts = [];

    private ?Throwable $failure = null;

    /** @var array<string, WorkerGroup> */
    private array $groups = [];

    private bool $recycleNotificationActive = false;

    private bool $running = false;

    private bool $started = false;

    private ?int $startedAtNs = null;

    private ?float $startedAtUnix = null;

    private bool $stopping = false;

    /**
     * Create a supervisor with optional custom event loop and reload policy.
     */
    public function __construct(?LoopInterface $loop = null, ?ReloadPolicy $reloadPolicy = null)
    {
        $this->loop = $loop ?? new SelectLoop();
        $this->masterPid = posix_getpid();
        $this->resources = new SupervisorResources($this->masterPid);
        $this->runtimeId = bin2hex(random_bytes(16));
        $this->shutdownCoordinator = new ShutdownCoordinator($this->loop);
        $this->signalBridge = new SignalBridge($this->loop);
        $this->events = new LifecycleEmitter();
        foreach (WorkerExitReason::cases() as $reason) {
            $this->exitReasonCounts[$reason->value] = 0;
        }
        $this->reloadCoordinator = self::createReloadCoordinator($this, $reloadPolicy ?? new ReloadPolicy());
        $this->restartCoordinator = self::createRestartCoordinator($this);
        $this->workerLifecycleCoordinator = self::createWorkerLifecycleCoordinator($this);
        $this->autoscaler = new SupervisorAutoscaler(
            $this->loop,
            fn(): bool => $this->stopping || $this->reloadCoordinator->busy(),
            fn(string $name): WorkerGroup => $this->groups[$name],
            function (WorkerGroup $group): void {
                $this->groups[$group->name] = $group;
            },
            fn(string $name, int $slot): bool => array_any(
                $this->children,
                static fn(ChildRecord $child): bool => $child->group->name === $name && $child->slot === $slot,
            ),
            function (WorkerGroup $group, int $slot): void {
                $this->spawnWorker(
                    $group,
                    $slot,
                    $this->reloadCoordinator->generation(),
                    $this->restartCoordinator->count($group->name, $slot),
                    null,
                    true,
                );
            },
            function (string $name, int $slot): void {
                $this->restartCoordinator->cancelForSlot($name, $slot);
                $pid = $this->currentSlots[$name][$slot] ?? null;
                if ($pid !== null && isset($this->children[$pid])) {
                    $this->stopChild(
                        $this->children[$pid],
                        WorkerState::DRAINING,
                        false,
                        ShutdownReason::SUPERVISOR_STOP,
                    );
                }
            },
            fn(): float => $this->now(),
        );
        $this->autoscaler->bindMemoryReservations(fn(string $group, int $slot): bool => ChildSet::memoryReservationSettled(
            $group,
            $slot,
            $this->groups,
            $this->children,
        ));
    }

    /**
     * Configure live worker scaling before run(), using an explicit metrics sampler.
     *
     * The initial group count must lie within the policy's bounds. Sampling,
     * fork ownership and drain are all executed by the owning supervisor.
     *
     * @param callable():array{cpuRatio:float,queued:int,successfulRps:float,p99Milliseconds:float,memoryHeadroomBytes?:int|null,workerMemoryBytes?:int|null} $sample
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function autoscale(string $group, AutoscalePolicy $policy, callable $sample): self
    {
        if ($this->started) {
            throw new LogicException('Cannot modify autoscale configuration after supervisor startup.');
        }
        $definition = $this->groups[$group] ?? null;
        if ($definition === null) {
            throw new InvalidArgumentException('Autoscale requires an already registered worker group.');
        }
        if ($definition->count < $policy->minWorkers || $definition->count > $policy->maxWorkers) {
            throw new InvalidArgumentException('Initial worker count is outside autoscale policy bounds.');
        }
        $this->autoscaler->configure($group, $policy, $sample);

        return $this;
    }

    /**
     * Configure the supervisor control endpoint before startup.
     * @throws \LogicException
     */
    public function control(ControlOptions $options): self
    {
        if ($this->started) {
            throw new LogicException('Supervisor topology is frozen after run() starts.');
        }

        $this->controlOptions = $options;

        return $this;
    }

    /**
     * Register a worker group before supervisor startup.
     * @throws \LogicException
     */
    public function group(WorkerGroup $group): self
    {
        if ($this->started) {
            throw new LogicException('Supervisor topology is frozen after run() starts.');
        }
        if (isset($this->groups[$group->name])) {
            throw new LogicException(sprintf('Worker group "%s" is already registered.', $group->name));
        }

        $this->groups[$group->name] = $group;
        $this->restartCoordinator->register($group);

        return $this;
    }

    /** Return the cumulative lifecycle log drops, or null when logging is disabled. */
    public function lifecycleLogDroppedEvents(): ?int
    {
        return $this->resources->lifecycleLogDroppedEvents();
    }

    /**
     * Enable bounded newline-delimited lifecycle logging before startup.
     * The caller owns the writable nonblocking pipe or socket.
     * @param resource $stream
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function logTo(mixed $stream): self
    {
        $this->resources->configureLifecycleLog($stream, $this->loop, $this->runtimeId, $this->started);

        return $this;
    }

    /**
     * Schedule optional supervisor process-memory observation and export before startup.
     * @param callable(?array{total:array{processCount:int,rssBytes:int,pssBytes:int|null},workers:array<int,array{processCount:int,rssBytes:int,pssBytes:int|null}>}):void $observer
     * @throws \Throwable
     */
    public function observeProcessMemory(callable $observer, float $intervalSeconds = 5.0, ?ProcessTreeMemoryProbe $probe = null, bool $includePss = false): self
    {
        $this->resources->configureMemoryObserver($observer, $intervalSeconds, fn(): ?array => $this->sampleProcessMemory($probe, $includePss), $this->started);

        return $this;
    }

    /**
     * Register a supervisor lifecycle event listener.
     *
     * @param callable(SupervisorEvent): void $listener
     */
    public function onEvent(callable $listener): self
    {
        $this->events->listen($listener);

        return $this;
    }

    /** Return the number of failed periodic memory observations or exporter calls. */
    public function processMemoryObserverFailures(): int
    {
        return $this->resources->observerFailures();
    }

    /**
     * Start replacement of one currently serving worker slot.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    public function recycle(string $group, int $slot): bool
    {
        $definition = $this->groups[$group] ?? null;
        if ($definition === null) {
            throw new LogicException(sprintf('Unknown worker group "%s".', $group));
        }
        if ($slot < 0 || $slot >= $definition->count) {
            throw new LogicException(sprintf('Worker slot %d is outside group "%s".', $slot, $group));
        }
        if (!$this->running || $this->stopping || $this->reloadCoordinator->busy() || $this->recycleNotificationActive) {
            return false;
        }

        $oldPid = $this->currentSlots[$group][$slot] ?? null;
        $old = $oldPid === null ? null : ($this->children[$oldPid] ?? null);
        if ($oldPid === null || $old === null || !ChildSet::canRecycle($old, $this->children, $oldPid)) {
            return false;
        }

        if (!$this->notifyRecycleStart($old)) {
            return false;
        }
        $this->spawnWorker(
            group: $definition,
            slot: $slot,
            generation: $old->generation,
            restartCount: $this->restartCoordinator->count($group, $slot),
            replacesPid: $oldPid,
            setCurrent: false,
            recycleReplacement: true,
        );

        return true;
    }

    /**
     * Request a rolling reload of all reloadable worker groups.
     */
    public function reload(): void
    {
        $this->reloadCoordinator->request(
            $this->running,
            $this->stopping,
            $this->groups,
            $this->currentSlots,
            $this->children,
        );
    }

    /**
     * Configure optional native Linux process-local RSS recycling before startup.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function rssRecycle(string $group, int $maxRssBytes): self
    {
        $this->resources->configureRssRecycle($group, $maxRssBytes, $this->started, isset($this->groups[$group]));

        return $this;
    }

    /**
     * Start the supervisor, spawn workers, and run until shutdown completes.
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\ListenerException
     * @throws \Throwable
     */
    public function run(): void
    {
        if ($this->started) {
            throw new LogicException('A Supervisor instance can only be run once.');
        }
        if ($this->groups === []) {
            throw new LogicException('At least one worker group is required.');
        }

        $this->started = true;
        $this->running = true;
        $this->startedAtNs = (int) hrtime(true);
        $this->startedAtUnix = microtime(true);

        try {
            $this->runStarted();
        } catch (Throwable $exception) {
            $this->failure ??= $exception;
        } finally {
            $this->running = false;
            $this->failure = ShutdownCoordinator::cleanup(
                $this->failure,
                $this->shutdownCoordinator->cancel(...),
                $this->autoscaler->stop(...),
                $this->resources->stopMemoryObserver(...),
                $this->resources->stopWatchdog(...),
                $this->stopDevelopmentWatcher(...),
                $this->restartCoordinator->cancelAll(...),
                $this->forceCleanupChildren(...),
                $this->shutdownCoordinator->cancel(...),
                $this->signalBridge->close(...),
                $this->closeControlServer(...),
                function (): void {
                    $this->emit(new SupervisorEvent(SupervisorEventType::SUPERVISOR_STOPPED, $this->now()));
                },
                $this->resources->finishLifecycleLog(...),
            );
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    /**
     * Sample conservative visible worker-subtree RSS costs and cgroup pressure headroom.
     * Both fields are null when capacity or worker cost cannot be observed.
     * @return array{memoryHeadroomBytes:int|null,workerMemoryBytes:int|null}
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function sampleAutoscaleMemory(
        string $group,
        int $minimumWorkerBytes,
        int $reserveBytes = 0,
        ?ProcessTreeMemoryProbe $tree = null,
        ?CgroupMemoryPressureProbe $cgroup = null,
    ): array {
        return $this->resources->sampleAutoscaleMemory($this->children, $group, $minimumWorkerBytes, $reserveBytes, $tree, $cgroup);
    }

    /**
     * Explicit resource diagnostic; normal status/control calls perform no procfs I/O.
     * Includes all currently owned children, including draining/replacement generations.
     * @return array{total:array{processCount:int,rssBytes:int,pssBytes:int|null},workers:array<int,array{processCount:int,rssBytes:int,pssBytes:int|null}>}|null
     * @throws \LogicException
     * @throws \InvalidArgumentException
     */
    public function sampleProcessMemory(?ProcessTreeMemoryProbe $probe = null, bool $includePss = false): ?array
    {
        return $this->resources->sample($this->children, $probe, $includePss);
    }

    /**
     * Build a point-in-time supervisor status snapshot.
     */
    public function status(): SupervisorStatus
    {
        return SupervisorStatusBuilder::build(
            runtimeId: $this->runtimeId,
            masterPid: $this->masterPid,
            startedAtNs: $this->startedAtNs,
            startedAtUnix: $this->startedAtUnix,
            running: $this->running,
            stopping: $this->stopping,
            reloading: $this->reloadCoordinator->reloading(),
            reloadQueued: $this->reloadCoordinator->queued(),
            generation: $this->reloadCoordinator->generation(),
            children: $this->children,
            currentSlots: $this->currentSlots,
            pendingRestartCount: $this->restartCoordinator->pendingCount(),
            lifecycleListenerFailures: $this->events->listenerFailures(),
            generationReady: $this->reloadCoordinator->generationReady(),
            reloadFailed: $this->reloadCoordinator->failed(),
            exitReasonCounts: $this->exitReasonCounts,
            restartReasonCounts: $this->restartCoordinator->reasonCounts(),
            developmentWatcherActive: $this->developmentWatcher?->running() ?? false,
            developmentWatcherFailures: $this->developmentWatcher?->failureCount()
                ?? $this->developmentWatcherFailures,
        );
    }

    /**
     * Request graceful or forced supervisor shutdown for all workers.
     */
    public function stop(
        bool $force = false,
        ShutdownReason $reason = ShutdownReason::SUPERVISOR_STOP,
    ): void {
        if (!$this->running || ($this->stopping && !$force)) {
            return;
        }

        if (!$this->stopping) {
            $this->stopping = true;
            $this->failure = ShutdownCoordinator::cleanup(
                $this->failure,
                $this->autoscaler->stop(...),
                $this->resources->stopMemoryObserver(...),
                $this->resources->stopWatchdog(...),
                $this->reloadCoordinator->resetForStop(...),
                fn() => $this->emit(new SupervisorEvent(SupervisorEventType::SUPERVISOR_STOPPING, $this->now())),
                $this->restartCoordinator->cancelAll(...),
            );
        }
        $this->failure = $this->shutdownCoordinator->stopChildren(
            $this->children,
            $force,
            fn(ChildRecord $record) => $this->stopChild($record, WorkerState::STOPPING, $force, $reason),
            $this->reapChildren(...),
            $this->failure,
        );
    }

    /**
     * Configure development file watching before supervisor startup.
     * @throws \LogicException
     */
    public function watch(DevelopmentWatchPolicy $policy): self
    {
        if ($this->started) {
            throw new LogicException('Supervisor topology is frozen after run() starts.');
        }

        $this->developmentWatchPolicy = $policy;

        return $this;
    }

    /**
     * Enable a reactor watchdog for an existing native loop-driven worker group.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function watchdog(string $group, float $heartbeatSeconds = 1.0, float $timeoutSeconds = 10.0): self
    {
        $this->resources->configureWatchdog(
            $group,
            $heartbeatSeconds,
            $timeoutSeconds,
            $this->started,
            isset($this->groups[$group]),
            fn(): array => $this->children,
            $this->workerLifecycleCoordinator->heartbeatTimeout(...),
        );

        return $this;
    }

    /** Return the number of watchdog timeouts observed by this supervisor. */
    public function watchdogTimeouts(): int
    {
        return $this->resources->watchdogTimeouts();
    }

    private static function createReloadCoordinator(self $owner, ReloadPolicy $policy): ReloadCoordinator
    {
        return new ReloadCoordinator(
            $policy,
            $owner->spawnWorker(...),
            $owner->stopChild(...),
            $owner->emit(...),
            $owner->cancelRestart(...),
            $owner->restartCount(...),
            $owner->now(...),
        );
    }

    private static function createRestartCoordinator(self $owner): RestartCoordinator
    {
        return new RestartCoordinator(
            $owner->loop,
            $owner->reloadCoordinator,
            $owner->spawnWorker(...),
            $owner->emit(...),
            $owner->fail(...),
            $owner->now(...),
            static fn(): bool => $owner->stopping,
        );
    }

    private static function createWorkerLifecycleCoordinator(self $owner): WorkerLifecycleCoordinator
    {
        return new WorkerLifecycleCoordinator(
            $owner->loop,
            $owner->reloadCoordinator,
            $owner->emitWorker(...),
            $owner->stopChild(...),
        );
    }

    private function cancelRestart(string $key): null
    {
        return $this->restartCoordinator->cancel($key);
    }

    /** @throws \Throwable */
    private function closeControlServer(): void
    {
        $this->controlServer?->close();
        $this->controlServer = null;
    }

    private function emit(SupervisorEvent $event): void
    {
        $this->events->emit($event);
    }

    private function emitWorker(
        SupervisorEventType $type,
        ChildRecord $record,
        ?int $exitCode = null,
        ?int $termSignal = null,
        ?bool $expected = null,
    ): void {
        $this->emit(new SupervisorEvent(
            type: $type,
            atMonotonic: $this->now(),
            group: $record->group->name,
            slot: $record->slot,
            pid: $record->pid,
            generation: $record->generation,
            state: $record->state,
            restartCount: $record->restartCount,
            exitCode: $exitCode,
            termSignal: $termSignal,
            expected: $expected,
            replacesPid: $record->replacesPid,
            shutdownReason: $record->shutdownReason,
            exitReason: $record->exitReason,
        ));
    }

    private function fail(SupervisorException $exception): void
    {
        $this->failure ??= $exception;
        $this->stop(reason: ShutdownReason::FATAL_RUNTIME_ERROR);
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function forceCleanupChildren(): void
    {
        $unreaped = ChildReaper::forceKillAndWait(
            $this->children,
            (int) hrtime(true) + self::FORCE_CLEANUP_NANOSECONDS,
        );
        foreach ($this->children as $record) {
            $error = $this->shutdownCoordinator->retireChild($record);
            $this->failure ??= $error;
        }

        $this->children = array_intersect_key($this->children, array_fill_keys($unreaped, true));
        $this->currentSlots = [];
        $this->failure = $this->shutdownCoordinator->retryRetired($this->failure);
        if ($unreaped !== []) {
            throw new SupervisorException(sprintf(
                'Force-cleanup deadline expired with unreaped child PID(s): %s.',
                implode(', ', $unreaped),
            ));
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function handleChildExit(int $pid, int $status): void
    {
        $record = $this->children[$pid] ?? null;
        if ($record === null) {
            return;
        }

        $retirementFailure = $this->shutdownCoordinator->retireChild($record);

        $exitCode = ChildReaper::exitCode($status);
        $termSignal = ChildReaper::termSignal($status);
        $transition = ChildExitTransition::evaluate(
            record: $record,
            exitCode: $exitCode,
            termSignal: $termSignal,
            hasReplacement: ChildSet::hasReplacementFor($this->children, $pid),
            supervisorStopping: $this->stopping,
            childrenEmptyAfterRemoval: count($this->children) === 1,
        );
        $this->restartCoordinator->resetStreak(
            $record,
            $transition,
            $this->currentSlots[$record->group->name][$record->slot] ?? null,
        );

        unset($this->children[$pid]);
        ChildSet::removeCurrentSlot($record, $this->currentSlots);

        ++$this->exitReasonCounts[$transition->reason->value];
        if ($transition->plannedRecycle) {
            $this->emitWorker(SupervisorEventType::WORKER_RECYCLE_STARTED, $record);
        }
        $this->emitWorker(
            SupervisorEventType::WORKER_EXITED,
            $record,
            exitCode: $exitCode,
            termSignal: $termSignal,
            expected: $record->expectedStop,
        );

        if ($retirementFailure !== null) {
            $this->failure ??= $retirementFailure;
            $this->stop(reason: ShutdownReason::FATAL_RUNTIME_ERROR);
            $this->loop->stop();

            return;
        }
        $replacement = $this->replacementFor($pid);
        if ($replacement !== null && $replacement->replacesPid === $pid) {
            $replacement->replacesPid = null;
        }
        if ($this->reloadCoordinator->reloading() && $record->group->reloadable) {
            $this->reloadCoordinator->completeSlot(
                $record->group->name,
                $record->slot,
                $this->groups,
                $this->currentSlots,
                $this->children,
                $pid,
            );
        }

        $this->performExitAction(
            $this->stopping && $transition->action === ChildExitAction::SPAWN_RECYCLE
                ? ChildExitAction::NONE
                : $transition->action,
            $record,
        );

        // A scale-out may have restored a slot while its earlier scale-in
        // shutdown was still draining. Wait for the old PID to be reaped
        // before issuing a new owner for that slot.
        $name = $record->group->name;
        if (ChildSet::shouldRestoreAfterScaleIn(
            $record,
            $this->groups,
            $this->currentSlots,
            $this->children,
            $this->stopping,
            $this->reloadCoordinator->reloading(),
        )) {
            $this->spawnWorker(
                $this->groups[$name],
                $record->slot,
                $this->reloadCoordinator->generation(),
                $this->restartCoordinator->count($name, $record->slot),
                null,
                true,
            );
        }
    }

    /**
     * @param resource $stream
     * @throws \Throwable
     */
    private function handleReadyStream(int $pid, mixed $stream): void
    {
        $record = $this->children[$pid] ?? null;
        if ($record === null || $record->readyStream !== $stream) {
            return;
        }

        ReadinessChannel::readMessages($record, $stream, function (string $message) use ($record): void {
            $this->workerLifecycleCoordinator->handle(
                $record,
                $message,
                $this->children,
                $this->currentSlots,
                $this->groups,
            );
        });
        if ($record->readyStream === $stream && feof($stream)) {
            ReadinessChannel::close($this->loop, $record);
        }
    }

    /**
     * @throws \Throwable
     */
    private function normalizeChildProcess(): void
    {
        $this->controlServer?->closeInheritedInChild();
        $this->signalBridge->normalizeChild();
        ReadinessChannel::closeInherited($this->children);
    }

    private function notifyRecycleStart(ChildRecord $record): bool
    {
        $this->recycleNotificationActive = true;

        try {
            $this->emit(new SupervisorEvent(
                SupervisorEventType::WORKER_RECYCLE_STARTED,
                $this->now(),
                group: $record->group->name,
                slot: $record->slot,
                pid: $record->pid,
                generation: $record->generation,
            ));
        } finally {
            $this->recycleNotificationActive = false;
        }

        return !$this->stopping && !$this->reloadCoordinator->busy()
            && ChildSet::canRecycle($record, $this->children, $record->pid);
    }

    private function now(): float
    {
        return hrtime(true) / self::NANOS_PER_SECOND;
    }

    private function performExitAction(ChildExitAction $action, ChildRecord $record): void
    {
        match ($action) {
            ChildExitAction::CHECK_RELOAD => $this->reloadCoordinator->checkCompletion(
                $this->groups,
                $this->currentSlots,
                $this->children,
            ),
            ChildExitAction::NONE => null,
            ChildExitAction::RESTART => $this->restartCoordinator->schedule(
                $record,
                $this->currentSlots,
                $this->children,
            ),
            ChildExitAction::SPAWN_RECYCLE => $this->spawnWorker(
                group: $record->group,
                slot: $record->slot,
                generation: $record->generation,
                restartCount: $this->restartCoordinator->count($record->group->name, $record->slot),
                replacesPid: null,
                setCurrent: true,
            ),
            ChildExitAction::STOP_LOOP => $this->loop->stop(),
        };
    }

    /**
     * @param list<int> $signals
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function processSignals(array $signals): void
    {
        if (in_array(SIGCHLD, $signals, true)) {
            $this->reapChildren();
        }
        if (in_array(SIGTERM, $signals, true) || in_array(SIGINT, $signals, true)) {
            $this->stop();

            return;
        }
        if (in_array(SIGHUP, $signals, true)) {
            $this->reload();
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function reapChildren(): void
    {
        ChildReaper::reapOwned(
            array_keys($this->children),
            $this->handleChildExit(...),
            $this->reconcileMissingChild(...),
        );
    }

    private function reconcileMissingChild(int $pid): void
    {
        $record = $this->children[$pid] ?? null;
        if ($record === null) {
            return;
        }

        unset($this->children[$pid]);
        ChildSet::removeCurrentSlot($record, $this->currentSlots);
        $error = $this->shutdownCoordinator->retireChild($record);
        $this->failure ??= $error;
        if (!$this->stopping) {
            // Keep remaining worker ownership so the fatal drain can retire it safely.
            $this->fail(new SupervisorException('Kernel child state diverged from the supervisor child table.'));

            return;
        }
        if ($this->children === []) {
            $this->loop->stop();
        }
    }

    private function replacementFor(int $pid): ?ChildRecord
    {
        return array_find($this->children, static fn(ChildRecord $record): bool => $record->replacesPid === $pid);
    }

    private function restartCount(string $group, int $slot): int
    {
        return $this->restartCoordinator->count($group, $slot);
    }

    /**
     * @param resource $childReady
     * @throws \Throwable
     */
    private function runChild(WorkerGroup $group, int $slot, int $generation, mixed $childReady): never
    {
        $this->normalizeChildProcess();
        WorkerChildRuntime::runWithResources($group, $slot, $generation, $childReady, $this->resources->rssRecycleLimit($group->name), $this->resources->heartbeatInterval($group->name));
    }

    /** @throws \Throwable */
    private function runStarted(): void
    {
        $this->resources->startLifecycleLog($this->events);
        $this->emit(new SupervisorEvent(SupervisorEventType::SUPERVISOR_STARTING, $this->now()));
        if ($this->stopping) {
            return;
        }

        if ($this->controlOptions !== null) {
            $this->controlServer = new ControlServer($this->controlOptions);
            $this->controlServer->open($this->loop, $this);
        }
        $this->signalBridge->open($this->processSignals(...));
        $this->spawnInitialWorkers();
        $this->startObserversAndDrive();
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function spawnInitialWorkers(): void
    {
        foreach (ChildSet::slots($this->groups) as [$group, $slot]) {
            if ($this->stopping) {
                return;
            }

            $this->spawnWorker($group, $slot, $this->reloadCoordinator->generation(), 0, null, true);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function spawnWorker(
        WorkerGroup $group,
        int $slot,
        int $generation,
        int $restartCount,
        ?int $replacesPid,
        bool $setCurrent,
        bool $recycleReplacement = false,
        ?float $readyTimeoutSeconds = null,
    ): void {
        if ($this->stopping) {
            return;
        }
        if ($replacesPid !== null && !isset($this->currentSlots[$group->name][$slot])) {
            $replacesPid = null;
            $setCurrent = true;
            $recycleReplacement = false;
        }

        [$pid, $parentReady] = WorkerChildRuntime::fork(
            $group->name,
            $slot,
            fn($childReady) => $this->runChild($group, $slot, $generation, $childReady),
        );
        $record = new ChildRecord(
            group: $group,
            slot: $slot,
            pid: $pid,
            generation: $generation,
            restartCount: $restartCount,
            startedAtNs: (int) hrtime(true),
            readyStream: $parentReady,
            readyWatcherId: 0,
            readyTimerId: 0,
            replacesPid: $replacesPid,
            recycleReplacement: $recycleReplacement,
        );
        $this->children[$pid] = $record;
        $this->restartCoordinator->cancelForSlot($group->name, $slot);
        $record->readyWatcherId = $this->loop->onReadable(
            $parentReady,
            function ($stream) use ($record): void {
                if (($this->children[$record->pid] ?? null) === $record) {
                    $this->handleReadyStream($record->pid, $stream);
                }
            },
        );
        $timeout = $readyTimeoutSeconds ?? $group->readyTimeoutSeconds;
        $record->readyTimerId = $this->loop->delay(
            $timeout,
            function () use ($record): void {
                if (($this->children[$record->pid] ?? null) === $record) {
                    $this->workerLifecycleCoordinator->readinessTimeout($record);
                }
            },
        );
        if ($setCurrent) {
            $this->currentSlots[$group->name][$slot] = $pid;
        }
        $this->emit(new SupervisorEvent(
            SupervisorEventType::WORKER_SPAWNED,
            $this->now(),
            group: $group->name,
            slot: $slot,
            pid: $pid,
            generation: $generation,
            state: WorkerState::STARTING,
            restartCount: $restartCount,
            replacesPid: $replacesPid,
        ));
    }

    private function startDevelopmentWatcher(): void
    {
        $policy = $this->developmentWatchPolicy;
        if ($policy?->enabled !== true) {
            return;
        }

        $this->developmentWatcher = new DevelopmentWatcher(
            $this->loop,
            $policy,
            $this->reload(...),
        );
        $this->developmentWatcher->start();
    }

    /** @throws \Throwable */
    private function startObserversAndDrive(): void
    {
        if (!$this->stopping) {
            $this->autoscaler->start();
            $this->resources->startMemoryObserver($this->loop);
            $this->resources->startWatchdog($this->loop);
            $this->startDevelopmentWatcher();
        }
        if ($this->failure === null) {
            $this->loop->run();
        }
    }

    private function stopChild(
        ChildRecord $record,
        WorkerState $state,
        bool $force,
        ShutdownReason $reason,
        ?float $timeoutSeconds = null,
    ): void {
        $firstRequest = !$record->expectedStop;
        $record->expectedStop = true;
        $record->state = $state;
        $record->shutdownReason ??= $reason;
        if ($firstRequest) {
            if (is_resource($record->readyStream)) {
                StreamWriter::write($record->readyStream, 'S:' . $record->shutdownReason->value . "\n");
            }
            $this->emitWorker(SupervisorEventType::WORKER_STOP_REQUESTED, $record);
        }

        posix_kill($record->pid, $force ? SIGKILL : SIGTERM);
        if ($force || $record->killTimerId !== null) {
            return;
        }

        $record->killTimerId = $this->loop->delay(
            $timeoutSeconds ?? $record->group->shutdownTimeoutSeconds,
            function () use ($record): void {
                if (($this->children[$record->pid] ?? null) === $record) {
                    posix_kill($record->pid, SIGKILL);
                }
            },
        );
    }

    private function stopDevelopmentWatcher(): void
    {
        $this->developmentWatcher?->stop();
        $this->developmentWatcherFailures = $this->developmentWatcher?->failureCount()
            ?? $this->developmentWatcherFailures;
        $this->developmentWatcher = null;
    }
}
