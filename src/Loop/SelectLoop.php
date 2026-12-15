<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop;

use Closure;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\Internal\TimerQueue;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/**
 * Implements a portable stream-select event loop with timers and diagnostics.
 */
final class SelectLoop implements LoopDiagnosticsProviderInterface, LoopInterface
{
    private const int MAX_DEFERRED_PER_TICK = 256;

    private const int MAX_TIMERS_PER_TICK = 256;

    private const int MAX_READY_PER_DIRECTION = 256;

    private const int MICROS_PER_SECOND = 1_000_000;

    private readonly int $callbackOverrunNanoseconds;

    private readonly TimerQueue $timers;

    private int $callbackOverrunsTotal = 0;

    private int $deferredBudget = self::MAX_DEFERRED_PER_TICK;

    private int $timerBudget = self::MAX_TIMERS_PER_TICK;

    private int $readinessBudget = self::MAX_READY_PER_DIRECTION;

    /** @var array<int, Closure> */
    private array $deferred = [];

    private int $lastTickNanoseconds = 0;

    private int $maxLagNanoseconds = 0;

    private int $maxTickNanoseconds = 0;

    private int $nextId = 1;

    /** @var array<int, int> */
    private array $readIndex = [];

    /** @var array<int, array{stream: resource|closed-resource, resource_id: int, callback: Closure}> */
    private array $readWatchers = [];

    private bool $running = false;

    /** @var array<int, int> */
    private array $writeIndex = [];

    /** @var array<int, array{stream: resource|closed-resource, resource_id: int, callback: Closure}> */
    private array $writeWatchers = [];

    /**
     * Create a select-loop with the callback-overrun threshold.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function __construct(float $callbackOverrunSeconds = 0.05)
    {
        if (!is_finite($callbackOverrunSeconds) || $callbackOverrunSeconds <= 0 || $callbackOverrunSeconds > 60.0) {
            throw new InvalidArgumentException('Callback overrun threshold must be finite and between 0 and 60 seconds.');
        }

        $this->callbackOverrunNanoseconds = MonotonicTime::secondsToNanoseconds($callbackOverrunSeconds);
        $this->timers = new TimerQueue();
    }

    /**
     * Cancel a watcher, timer, or deferred callback handle.
     */
    #[\Override]
    public function cancel(int $id): bool
    {
        if ($this->cancelWatcher($id, true) || $this->cancelWatcher($id, false)) {
            return true;
        }
        if ($this->timers->cancel($id)) {
            return true;
        }
        if (!isset($this->deferred[$id])) {
            return false;
        }

        unset($this->deferred[$id]);

        return true;
    }

    /**
     * Configure portable per-turn budgets without relaxing hard work ceilings.
     * Read and write readiness each receive an independent budget.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function configureTickBudgets(int $deferred = 256, int $timers = 256, int $readiness = 256): void
    {
        if ($this->running) {
            throw new LogicException('Tick budgets cannot change while the loop is running.');
        }
        self::validateBudget($deferred, self::MAX_DEFERRED_PER_TICK);
        self::validateBudget($timers, self::MAX_TIMERS_PER_TICK);
        self::validateBudget($readiness, self::MAX_READY_PER_DIRECTION);
        $this->deferredBudget = $deferred;
        $this->timerBudget = $timers;
        $this->readinessBudget = $readiness;
    }

    /**
     * Queue a callback for the next loop turn.
     * @throws \OverflowException
     */
    #[\Override]
    public function defer(callable $callback): int
    {
        $id = $this->allocateId();
        $this->deferred[$id] = Closure::fromCallable($callback);

        return $id;
    }

    /**
     * Schedule a one-shot timer.
     * @throws \OverflowException
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function delay(float $seconds, callable $callback): int
    {
        $id = $this->allocateId();
        $this->timers->addDelay($id, $seconds, Closure::fromCallable($callback));

        return $id;
    }

    /**
     * Capture current loop diagnostics.
     */
    #[\Override]
    public function diagnostics(): LoopDiagnosticsSnapshot
    {
        return new LoopDiagnosticsSnapshot(
            sampledAtMonotonicNanoseconds: MonotonicTime::nowNanoseconds(),
            timersActive: $this->timers->count(),
            deferredBacklog: count($this->deferred),
            readWatchers: count($this->readWatchers),
            writeWatchers: count($this->writeWatchers),
            lastTickNanoseconds: $this->lastTickNanoseconds,
            maxTickNanoseconds: $this->maxTickNanoseconds,
            maxLagNanoseconds: $this->maxLagNanoseconds,
            callbackOverrunsTotal: $this->callbackOverrunsTotal,
        );
    }

    /**
     * Return monotonic time in seconds.
     */
    #[\Override]
    public function now(): float
    {
        return MonotonicTime::nowNanoseconds() / MonotonicTime::NANOSECONDS_PER_SECOND;
    }

    /**
     * Register a readable stream watcher.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function onReadable(mixed $stream, callable $callback): int
    {
        return $this->watch($stream, $callback, true);
    }

    /**
     * Register a writable stream watcher.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function onWritable(mixed $stream, callable $callback): int
    {
        return $this->watch($stream, $callback, false);
    }

    /**
     * Schedule a repeating timer.
     * @throws \OverflowException
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function repeat(float $interval, callable $callback): int
    {
        $id = $this->allocateId();
        $this->timers->addRepeat($id, $interval, Closure::fromCallable($callback));

        return $id;
    }

    /**
     * Run the event loop until stopped or idle.
     * Callback-driven stop() can change running within a tick.
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function run(): void
    {
        if ($this->running) {
            throw new LogicException('The event loop is already running.');
        }

        $this->running = true;

        try {
            while ($this->isRunning()) {
                $this->runTick();

                if (!$this->isRunning() || !$this->hasReferences()) {
                    break;
                }

                $this->poll();
            }
        } finally {
            $this->running = false;
        }
    }

    /**
     * Stop a running event loop.
     */
    #[\Override]
    public function stop(): void
    {
        $this->running = false;
    }

    /**
     * Execute one non-polling loop tick.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function tick(): void
    {
        if ($this->running) {
            throw new LogicException('The event loop cannot be ticked while it is running.');
        }

        $this->running = true;

        try {
            $this->runTick();
        } finally {
            $this->running = false;
        }
    }

    /**
     * @throws \RuntimeException
     */
    private static function assertRecoverableSelectFailure(?string $warning, int $prunedWatchers): void
    {
        if ($prunedWatchers > 0) {
            return;
        }
        if ($warning !== null && str_contains($warning, 'Interrupted system call')) {
            return;
        }

        throw new RuntimeException($warning ?? 'stream_select() failed permanently.');
    }

    /**
     * @param array<int, array{stream: resource|closed-resource, resource_id: int, callback: Closure}> $watchers
     * @return list<resource>
     */
    private static function liveStreams(array $watchers): array
    {
        $live = [];
        foreach ($watchers as $watcher) {
            if (is_resource($watcher['stream'])) {
                $live[] = $watcher['stream'];
            }
        }

        return $live;
    }

    /** @throws \InvalidArgumentException */
    private static function validateBudget(int $budget, int $ceiling): void
    {
        if ($budget < 1 || $budget > $ceiling) {
            throw new InvalidArgumentException('Tick work budget must be between 1 and the hard ceiling.');
        }
    }

    /**
     * @throws \OverflowException
     */
    private function allocateId(): int
    {
        if ($this->nextId === PHP_INT_MAX) {
            throw new OverflowException('Event loop handle space is exhausted.');
        }

        return $this->nextId++;
    }

    private function cancelWatcher(int $id, bool $readable): bool
    {
        $watcher = $readable
            ? ($this->readWatchers[$id] ?? null)
            : ($this->writeWatchers[$id] ?? null);
        if ($watcher === null) {
            return false;
        }

        if ($readable) {
            unset($this->readWatchers[$id], $this->readIndex[$watcher['resource_id']]);
        } else {
            unset($this->writeWatchers[$id], $this->writeIndex[$watcher['resource_id']]);
        }

        return true;
    }

    /** @param array<array-key, resource> $ready */
    private function dispatchReady(array $ready, bool $readable, int $registrationFence): void
    {
        $remaining = $this->readinessBudget;
        $rotate = count($ready) > $remaining;
        foreach ($ready as $stream) {
            $id = null;
            $callback = $this->readyCallback($stream, $readable, $id);
            if ($callback === null || $id === null || $id >= $registrationFence) {
                continue;
            }
            if ($rotate) {
                $this->rotateWatcher($id, $readable);
            }

            $this->invoke($callback, $stream, $id);
            if (!$this->running || --$remaining === 0) {
                return;
            }
        }
    }

    /**
     * @param array{deadline: int, interval: int, callback: Closure} $timer
     * @throws \Throwable
     */
    private function fireTimer(int $id, array $timer): void
    {
        if ($timer['interval'] === 0) {
            $this->timers->consumeOneShot($id);
        }

        try {
            $this->invoke($timer['callback'], $id);
        } catch (Throwable $throwable) {
            $this->timers->cancel($id);

            throw $throwable;
        }

        if ($timer['interval'] !== 0) {
            $this->timers->rescheduleRepeat($id);
        }
    }

    private function hasReferences(): bool
    {
        return $this->readWatchers !== []
            || $this->writeWatchers !== []
            || $this->timers->hasTimers()
            || $this->deferred !== [];
    }

    private function invoke(Closure $callback, mixed ...$arguments): void
    {
        $started = MonotonicTime::nowNanoseconds();

        try {
            $callback(...$arguments);
        } finally {
            if (MonotonicTime::nowNanoseconds() - $started >= $this->callbackOverrunNanoseconds) {
                ++$this->callbackOverrunsTotal;
            }
        }
    }

    /** Re-read the running state after callbacks that can call stop(). */
    private function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * @throws \RuntimeException
     */
    private function poll(): void
    {
        [$read, $write] = $this->selectStreams();
        if ($read === [] && $write === []) {
            $this->sleepUntilNextTimer();

            return;
        }

        [$seconds, $microseconds] = $this->selectTimeout();
        $except = null;
        $selectWarning = null;
        set_error_handler(static function (int $severity, string $message) use (&$selectWarning): bool {
            if ($severity !== E_WARNING || !str_starts_with($message, 'stream_select():')) {
                return false;
            }

            $selectWarning = $message;

            return true;
        });

        try {
            try {
                $result = stream_select($read, $write, $except, $seconds, $microseconds);
            } catch (\ValueError $error) {
                throw new RuntimeException('stream_select() failed permanently.', 0, $error);
            }
        } finally {
            restore_error_handler();
        }

        if ($result === false) {
            self::assertRecoverableSelectFailure($selectWarning, $this->pruneClosedWatchers());

            return;
        }
        if ($result > 0) {
            $registrationFence = $this->nextId;
            $this->dispatchReady($read, true, $registrationFence);
            if ($this->running) {
                $this->dispatchReady($write, false, $registrationFence);
            }
        }
    }

    private function pruneClosedDirection(bool $readable): int
    {
        $watchers = $readable ? $this->readWatchers : $this->writeWatchers;
        $removed = 0;

        foreach ($watchers as $id => $watcher) {
            if (!is_resource($watcher['stream'])) {
                $this->cancelWatcher($id, $readable);
                ++$removed;
            }
        }

        return $removed;
    }

    private function pruneClosedWatchers(): int
    {
        $removed = $this->pruneClosedDirection(true);

        return $removed + $this->pruneClosedDirection(false);
    }

    private function readyCallback(mixed $stream, bool $readable, ?int &$id): ?Closure
    {
        if (!is_resource($stream)) {
            return null;
        }

        $resourceId = get_resource_id($stream);
        $id = $readable
            ? ($this->readIndex[$resourceId] ?? null)
            : ($this->writeIndex[$resourceId] ?? null);
        if ($id === null) {
            return null;
        }

        $watcher = $readable
            ? ($this->readWatchers[$id] ?? null)
            : ($this->writeWatchers[$id] ?? null);

        return $watcher['callback'] ?? null;
    }

    /** Move a served watcher to the tail only during an overloaded readiness pass. */
    private function rotateWatcher(int $id, bool $readable): void
    {
        if ($readable) {
            $watcher = $this->readWatchers[$id];
            unset($this->readWatchers[$id]);
            $this->readWatchers[$id] = $watcher;

            return;
        }
        $watcher = $this->writeWatchers[$id];
        unset($this->writeWatchers[$id]);
        $this->writeWatchers[$id] = $watcher;
    }

    private function runDeferredBatch(): void
    {
        if ($this->deferred === []) {
            return;
        }

        // Copy only this tick's bounded FIFO snapshot, never every pending key.
        foreach (array_slice($this->deferred, 0, $this->deferredBudget, true) as $id => $callback) {
            // A prior callback may have cancelled this pending entry.
            if (!isset($this->deferred[$id])) {
                continue;
            }
            unset($this->deferred[$id]);
            $this->invoke($callback, $id);

            if (!$this->running) {
                return;
            }
        }
    }

    /**
     * @throws \Throwable
     */
    private function runDueTimers(): void
    {
        for ($processed = 0; $this->running && $processed < $this->timerBudget;) {
            $id = $this->timers->takeNextDue();
            if ($id === null) {
                return;
            }
            ++$processed;

            $timer = $this->timers->timer($id);
            if ($timer === null) {
                continue;
            }
            $this->fireTimer($id, $timer);
        }
    }

    /**
     * @throws \Throwable
     */
    private function runTick(): void
    {
        $tickStart = MonotonicTime::nowNanoseconds();
        $this->runDeferredBatch();
        if ($this->running) {
            $now = MonotonicTime::nowNanoseconds();
            $deadline = $this->timers->nextDeadline();
            if ($deadline !== null && $deadline < $now) {
                $this->maxLagNanoseconds = max($this->maxLagNanoseconds, $now - $deadline);
            }
            $this->runDueTimers();
        }
        $this->lastTickNanoseconds = max(0, MonotonicTime::nowNanoseconds() - $tickStart);
        $this->maxTickNanoseconds = max($this->maxTickNanoseconds, $this->lastTickNanoseconds);
    }

    /** @return array{0: list<resource>, 1: list<resource>} */
    private function selectStreams(): array
    {
        $this->pruneClosedWatchers();

        return [
            self::liveStreams($this->readWatchers),
            self::liveStreams($this->writeWatchers),
        ];
    }

    /** @return array{0: ?int, 1: int} */
    private function selectTimeout(): array
    {
        if ($this->deferred !== []) {
            return [0, 0];
        }

        $deadline = $this->timers->nextDeadline();
        if ($deadline === null) {
            return [null, 0];
        }

        $remaining = max(0, $deadline - MonotonicTime::nowNanoseconds());

        return [
            intdiv($remaining, MonotonicTime::NANOSECONDS_PER_SECOND),
            min(
                intdiv($remaining % MonotonicTime::NANOSECONDS_PER_SECOND, 1_000),
                self::MICROS_PER_SECOND - 1,
            ),
        ];
    }

    private function sleepUntilNextTimer(): void
    {
        if ($this->deferred !== []) {
            return;
        }

        $remaining = ($this->timers->nextDeadline() ?? 0) - MonotonicTime::nowNanoseconds();
        if ($remaining <= 0) {
            return;
        }

        if (time_nanosleep(
            intdiv($remaining, MonotonicTime::NANOSECONDS_PER_SECOND),
            $remaining % MonotonicTime::NANOSECONDS_PER_SECOND,
        ) !== true) {
            return;
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    private function watch(mixed $stream, callable $callback, bool $readable): int
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('A live stream resource is required.');
        }

        $resourceId = get_resource_id($stream);
        $index = $readable ? $this->readIndex : $this->writeIndex;
        if (isset($index[$resourceId])) {
            throw new InvalidArgumentException(sprintf(
                'Stream %d already has a %s watcher.',
                $resourceId,
                $readable ? 'readable' : 'writable',
            ));
        }

        $id = $this->allocateId();
        $watcher = [
            'stream' => $stream,
            'resource_id' => $resourceId,
            'callback' => Closure::fromCallable($callback),
        ];

        if ($readable) {
            $this->readWatchers[$id] = $watcher;
            $this->readIndex[$resourceId] = $id;
        } else {
            $this->writeWatchers[$id] = $watcher;
            $this->writeIndex[$resourceId] = $id;
        }

        return $id;
    }
}
