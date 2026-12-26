<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop;

use Closure;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\Internal\LoopTiming;
use Infocyph\Runwire\Loop\Internal\NativeSwooleReactor;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\Internal\SwooleReactorInterface;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/**
 * Bridges Runwire loop semantics onto an active Swoole/OpenSwoole coroutine reactor.
 */
final class SwooleLoop implements LoopDiagnosticsProviderInterface, LoopInterface
{
    private const int CALLBACK_OVERRUN_NANOSECONDS = 50_000_000;

    private const int MILLISECONDS_PER_SECOND = 1_000;

    private const int NANOS_PER_SECOND = 1_000_000_000;

    private readonly SwooleReactorInterface $reactor;

    private int $callbackOverrunsTotal = 0;

    /** @var array<int, Closure> */
    private array $deferred = [];

    private bool $idleCheckScheduled = false;

    private int $lastTickNanoseconds = 0;

    private int $maxLagNanoseconds = 0;

    private int $maxTickNanoseconds = 0;

    private int $nextId = 1;

    /** @var array<int, int> */
    private array $readIndex = [];

    /** @var array<int, array{stream: resource|closed-resource, resource_id: int, callback: Closure}> */
    private array $readWatchers = [];

    /** @var array<int, resource> */
    private array $registeredStreams = [];

    private bool $running = false;

    private bool $stopRequested = false;

    /** @var array<int, array{native:int, callback:Closure|null}> */
    private array $timers = [];

    private ?int $waitingCoroutineId = null;

    /** @var array<int, int> */
    private array $writeIndex = [];

    /** @var array<int, array{stream: resource|closed-resource, resource_id: int, callback: Closure}> */
    private array $writeWatchers = [];

    /** @internal The reactor argument exists for deterministic adapter tests. */
    public function __construct(?SwooleReactorInterface $reactor = null)
    {
        $this->reactor = $reactor ?? new NativeSwooleReactor();
    }

    /**
     * Cancel a deferred callback, timer, or stream watcher.
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function cancel(int $id): bool
    {
        if (isset($this->deferred[$id])) {
            unset($this->deferred[$id]);
            $this->scheduleIdleCheck();

            return true;
        }
        if (isset($this->timers[$id])) {
            return $this->cancelTimer($id);
        }

        return $this->cancelWatcher($id);
    }

    /**
     * Queue a callback on the host reactor.
     * @throws \OverflowException
     * @throws \Throwable
     */
    #[\Override]
    public function defer(callable $callback): int
    {
        $id = ReadinessRegistration::nextHandle($this->nextId);
        $this->deferred[$id] = Closure::fromCallable($callback);

        try {
            $this->reactor->defer(function () use ($id): void {
                $this->dispatchDeferred($id);
            });
        } catch (Throwable $error) {
            unset($this->deferred[$id]);

            throw $error;
        }

        return $id;
    }

    /**
     * Schedule a one-shot timer.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    #[\Override]
    public function delay(float $seconds, callable $callback): int
    {
        $milliseconds = self::milliseconds($seconds, true);
        if ($milliseconds === 0) {
            return $this->defer($callback);
        }

        $id = ReadinessRegistration::nextHandle($this->nextId);
        $scheduledAt = MonotonicTime::nowNanoseconds();
        $nativeId = $this->reactor->after($milliseconds, function () use ($id, $scheduledAt, $milliseconds): void {
            $closure = $this->timers[$id]['callback'] ?? null;
            if ($closure === null) {
                return;
            }

            unset($this->timers[$id]);
            $this->recordTimerLag($scheduledAt, $milliseconds);

            try {
                $this->invoke($closure, $id);
            } finally {
                $this->scheduleIdleCheck();
            }
        });
        $this->timers[$id] = ['native' => $nativeId, 'callback' => $callback(...)];

        return $id;
    }

    /**
     * Capture current host-loop diagnostics.
     */
    #[\Override]
    public function diagnostics(): LoopDiagnosticsSnapshot
    {
        $now = hrtime(true);

        return new LoopDiagnosticsSnapshot(
            sampledAtMonotonicNanoseconds: is_int($now) ? $now : (int) $now,
            timersActive: count($this->timers),
            deferredBacklog: count($this->deferred),
            readWatchers: count($this->readWatchers),
            writeWatchers: count($this->writeWatchers),
            lastTickNanoseconds: $this->lastTickNanoseconds,
            maxTickNanoseconds: $this->maxTickNanoseconds,
            maxLagNanoseconds: $this->maxLagNanoseconds,
            callbackOverrunsTotal: $this->callbackOverrunsTotal,
        );
    }

    /** True at setup inside the extension-backed host coroutine. */
    public function nativeCoroutineActive(): bool
    {
        return $this->reactor instanceof NativeSwooleReactor && $this->reactor->coroutineId() >= 0;
    }

    /**
     * Return monotonic time in seconds.
     */
    #[\Override]
    public function now(): float
    {
        return hrtime(true) / self::NANOS_PER_SECOND;
    }

    /**
     * Register a readable stream watcher.
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function onReadable(mixed $stream, callable $callback): int
    {
        return $this->watch($stream, $callback, true);
    }

    /**
     * Register a writable stream watcher.
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function onWritable(mixed $stream, callable $callback): int
    {
        return $this->watch($stream, $callback, false);
    }

    /**
     * Schedule a repeating timer.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function repeat(float $interval, callable $callback): int
    {
        $milliseconds = self::milliseconds($interval, false);
        $id = ReadinessRegistration::nextHandle($this->nextId);
        $scheduledAt = MonotonicTime::nowNanoseconds();
        $nativeId = $this->reactor->repeat($milliseconds, function () use ($id, $milliseconds, &$scheduledAt): void {
            $closure = $this->timers[$id]['callback'] ?? null;
            if ($closure === null) {
                return;
            }

            $scheduledAt = $this->recordTimerLag($scheduledAt, $milliseconds);

            try {
                $this->invoke($closure, $id);
            } catch (Throwable $error) {
                if (isset($this->timers[$id])) {
                    $this->timers[$id]['callback'] = null;
                }

                try {
                    $this->cancelTimer($id);
                } finally {
                    throw $error;
                }
            }
        });
        $this->timers[$id] = ['native' => $nativeId, 'callback' => $callback(...)];

        return $id;
    }

    /**
     * Suspend the host coroutine until the Runwire loop becomes idle or stops.
     * Host coroutine callbacks may request stop while suspended.
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function run(): void
    {
        if ($this->running) {
            throw new LogicException('The Swoole/OpenSwoole loop bridge is already running.');
        }
        if (!$this->hasReferences()) {
            return;
        }

        $coroutineId = $this->reactor->coroutineId();
        if ($coroutineId < 0) {
            throw new LogicException(
                'SwooleLoop::run() requires an active Swoole/OpenSwoole host coroutine; nested host event loops are not supported.',
            );
        }

        $this->running = true;
        $this->stopRequested = false;
        $this->waitingCoroutineId = $coroutineId;

        try {
            $this->reactor->suspendCoroutine();
            if (!$this->isStopRequested() && $this->hasReferences()) {
                throw new RuntimeException('The Swoole/OpenSwoole host coroutine resumed before the Runwire loop became idle.');
            }
        } finally {
            $this->running = false;
            $this->stopRequested = false;
            $this->waitingCoroutineId = null;
        }
    }

    /**
     * Request that the running bridge resume its host coroutine and stop.
     * @throws \Throwable
     */
    #[\Override]
    public function stop(): void
    {
        if (!$this->running) {
            return;
        }

        $this->stopRequested = true;
        $this->scheduleIdleCheck();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    private static function milliseconds(float $seconds, bool $allowZero): int
    {
        if (!is_finite($seconds) || $seconds < 0.0 || (!$allowZero && $seconds <= 0.0)) {
            throw new InvalidArgumentException(
                $allowZero
                    ? 'Timer delay must be a finite non-negative number.'
                    : 'Repeating timer interval must be a finite positive number.',
            );
        }
        if ($seconds === 0.0) {
            return 0;
        }
        $milliseconds = ceil($seconds * (float) self::MILLISECONDS_PER_SECOND);
        // PHP_INT_MAX rounds to 2^63 as a float; equality is already unsafe.
        if ($milliseconds >= (float) PHP_INT_MAX) {
            throw new OverflowException('Timer duration exceeds the platform integer range.');
        }

        return max(1, (int) $milliseconds);
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function cancelTimer(int $id): bool
    {
        $nativeId = $this->timers[$id]['native'] ?? null;
        if ($nativeId === null) {
            return false;
        }
        if (!$this->reactor->clearTimer($nativeId)) {
            throw new RuntimeException('Swoole/OpenSwoole failed to clear an active Runwire timer.');
        }

        unset($this->timers[$id]);
        $this->scheduleIdleCheck();

        return true;
    }

    /**
     * @throws \Throwable
     */
    private function cancelWatcher(int $id): bool
    {
        $readable = isset($this->readWatchers[$id]);
        $watcher = $readable ? $this->readWatchers[$id] : ($this->writeWatchers[$id] ?? null);
        if ($watcher === null) {
            return false;
        }

        $resourceId = $watcher['resource_id'];
        if ($readable) {
            unset($this->readWatchers[$id], $this->readIndex[$resourceId]);
        } else {
            unset($this->writeWatchers[$id], $this->writeIndex[$resourceId]);
        }

        // The stream may have been closed by its owner after watcher registration.
        // A closed stream cannot be passed back to the native reactor.
        if (!is_resource($watcher['stream'])) {
            unset($this->registeredStreams[$resourceId]);
            $this->scheduleIdleCheck();

            return true;
        }

        try {
            $this->syncWatcher($watcher['stream'], $resourceId);
        } catch (Throwable $error) {
            if ($readable) {
                $this->readWatchers[$id] = $watcher;
                $this->readIndex[$resourceId] = $id;
            } else {
                $this->writeWatchers[$id] = $watcher;
                $this->writeIndex[$resourceId] = $id;
            }

            throw $error;
        }

        $this->scheduleIdleCheck();

        return true;
    }

    private function dispatchAndReturn(int $id, bool $readable): null
    {
        $this->dispatchWatcher($id, $readable);

        return null;
    }

    /**
     * @throws \Throwable If the deferred callback or idle check scheduling fails.
     */
    private function dispatchDeferred(int $id): void
    {
        $callback = $this->deferred[$id] ?? null;
        if ($callback === null) {
            return;
        }
        unset($this->deferred[$id]);

        try {
            $this->invoke($callback, $id);
        } finally {
            $this->scheduleIdleCheck();
        }
    }

    private function dispatchWatcher(int $id, bool $readable): void
    {
        $watcher = $readable ? ($this->readWatchers[$id] ?? null) : ($this->writeWatchers[$id] ?? null);
        if ($watcher === null || !is_resource($watcher['stream'])) {
            return;
        }

        $this->invoke($watcher['callback'], $watcher['stream'], $id);
    }

    private function hasReferences(): bool
    {
        return $this->deferred !== []
            || $this->timers !== []
            || $this->readWatchers !== []
            || $this->writeWatchers !== [];
    }

    /** Measure only Runwire-owned callbacks, not the host reactor's entire tick. */
    private function invoke(Closure $callback, mixed ...$arguments): void
    {
        $started = MonotonicTime::nowNanoseconds();

        try {
            $callback(...$arguments);
        } finally {
            $elapsed = MonotonicTime::nowNanoseconds() - $started;
            $this->lastTickNanoseconds = $elapsed;
            $this->maxTickNanoseconds = max($this->maxTickNanoseconds, $elapsed);
            $this->callbackOverrunsTotal = LoopTiming::overruns($this->callbackOverrunsTotal, $elapsed, self::CALLBACK_OVERRUN_NANOSECONDS);
        }
    }

    /** Re-read the state modified by suspended host coroutines. */
    private function isStopRequested(): bool
    {
        return $this->stopRequested;
    }

    /** Measure positive observed timer-delivery lateness without duration multiplication overflow. */
    private function recordTimerLag(int $scheduledAt, int $milliseconds): int
    {
        $now = MonotonicTime::nowNanoseconds();
        $this->maxLagNanoseconds = max($this->maxLagNanoseconds, LoopTiming::millisecondLag($now - $scheduledAt, $milliseconds));

        return $now;
    }

    /**
     * @param resource $stream
     * @throws \RuntimeException
     */
    private function removeRegisteredWatcher(mixed $stream, int $resourceId): void
    {
        if (isset($this->registeredStreams[$resourceId]) && !$this->reactor->delete($stream)) {
            throw new RuntimeException('Swoole/OpenSwoole failed to remove a Runwire stream watcher.');
        }
        unset($this->registeredStreams[$resourceId]);
    }

    /**
     * @throws \Throwable
     */
    private function scheduleIdleCheck(): void
    {
        if (!$this->running || $this->idleCheckScheduled || (!$this->stopRequested && $this->hasReferences())) {
            return;
        }

        $this->idleCheckScheduled = true;

        try {
            $this->reactor->defer(function (): void {
                $this->idleCheckScheduled = false;
                if (!$this->running || $this->waitingCoroutineId === null) {
                    return;
                }
                if (!$this->stopRequested && $this->hasReferences()) {
                    return;
                }
                if (!$this->reactor->resumeCoroutine($this->waitingCoroutineId)) {
                    throw new RuntimeException('Swoole/OpenSwoole failed to resume the Runwire host coroutine.');
                }
            });
        } catch (Throwable $error) {
            $this->idleCheckScheduled = false;

            throw $error;
        }
    }

    /**
     * @param resource $stream
     * @throws \RuntimeException
     */
    private function syncWatcher(mixed $stream, int $resourceId): void
    {
        $readId = $this->readIndex[$resourceId] ?? null;
        $writeId = $this->writeIndex[$resourceId] ?? null;
        if ($readId === null && $writeId === null) {
            $this->removeRegisteredWatcher($stream, $resourceId);

            return;
        }

        $flags = ($readId !== null ? $this->reactor->readFlag() : 0)
            | ($writeId !== null ? $this->reactor->writeFlag() : 0);
        $read = $readId === null ? null : fn(): null => $this->dispatchAndReturn($readId, true);
        $write = $writeId === null ? null : fn(): null => $this->dispatchAndReturn($writeId, false);

        if (isset($this->registeredStreams[$resourceId])) {
            if (!$this->reactor->set($stream, $read, $write, $flags)) {
                throw new RuntimeException('Swoole/OpenSwoole failed to update a Runwire stream watcher.');
            }

            return;
        }
        if (!$this->reactor->add($stream, $read, $write, $flags)) {
            throw new RuntimeException('Swoole/OpenSwoole failed to register a Runwire stream watcher.');
        }
        $this->registeredStreams[$resourceId] = $stream;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Throwable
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

        $id = ReadinessRegistration::nextHandle($this->nextId);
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

        try {
            $this->syncWatcher($stream, $resourceId);
        } catch (Throwable $error) {
            if ($readable) {
                unset($this->readWatchers[$id], $this->readIndex[$resourceId]);
            } else {
                unset($this->writeWatchers[$id], $this->writeIndex[$resourceId]);
            }

            throw $error;
        }

        return $id;
    }
}
