<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop;

use Closure;
use Event;
use EventBase;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\Internal\LoopTiming;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Adapts ext-event to Runwire's bounded loop contract without making the extension mandatory.
 */
final class EventLoop implements LoopDiagnosticsProviderInterface, LoopInterface
{
    private readonly EventBase $base;

    private readonly int $callbackOverrunNanoseconds;

    private int $callbackOverrunsTotal = 0;

    /** @var array<int, Event> */
    private array $events = [];

    private int $lastTickNanoseconds = 0;

    private int $maxLagNanoseconds = 0;

    private int $maxTickNanoseconds = 0;

    private int $nextId = 1;

    /** @var array<int, int> */
    private array $readIndex = [];

    private bool $running = false;

    /** @var array<int, array{0: int, 1: bool}> */
    private array $watcherResources = [];

    /** @var array<int, int> */
    private array $writeIndex = [];

    /**
     * Create an ext-event loop with the callback-overrun threshold.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(float $callbackOverrunSeconds = 0.05)
    {
        if (!self::supported()) {
            throw new RuntimeException('EventLoop requires the ext-event extension.');
        }

        $this->callbackOverrunNanoseconds = LoopTiming::overrunThreshold($callbackOverrunSeconds);
        $this->base = new EventBase();
    }

    /**
     * Determine whether the ext-event backend is available.
     */
    public static function supported(): bool
    {
        return extension_loaded('event')
            && class_exists(Event::class, false)
            && class_exists(EventBase::class, false);
    }

    /**
     * Cancel a watcher, timer, or deferred callback handle.
     * @throws \RuntimeException
     */
    #[\Override]
    public function cancel(int $id): bool
    {
        $event = $this->events[$id] ?? null;
        if ($event === null) {
            return false;
        }

        if (!$event->del()) {
            throw new RuntimeException('Unable to cancel an active event-loop registration.');
        }
        unset($this->events[$id]);

        // A timer has no watcher index; stream watcher removal is O(1).
        $resource = $this->watcherResources[$id] ?? null;
        if ($resource !== null) {
            unset($this->watcherResources[$id]);
            [$resourceId, $readable] = $resource;
            if ($readable) {
                unset($this->readIndex[$resourceId]);
            } else {
                unset($this->writeIndex[$resourceId]);
            }
        }

        return true;
    }

    /**
     * Queue a callback for the next event-loop turn.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \RuntimeException
     */
    #[\Override]
    public function defer(callable $callback): int
    {
        return $this->timer(0.0, $callback, false);
    }

    /**
     * Schedule a one-shot timer.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \RuntimeException
     */
    #[\Override]
    public function delay(float $seconds, callable $callback): int
    {
        return $this->timer($seconds, $callback, false);
    }

    /**
     * Capture current event-loop diagnostics.
     */
    #[\Override]
    public function diagnostics(): LoopDiagnosticsSnapshot
    {
        return new LoopDiagnosticsSnapshot(
            sampledAtMonotonicNanoseconds: MonotonicTime::nowNanoseconds(),
            timersActive: max(0, count($this->events) - count($this->readIndex) - count($this->writeIndex)),
            deferredBacklog: 0,
            readWatchers: count($this->readIndex),
            writeWatchers: count($this->writeIndex),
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
     *
     * @param resource $stream
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function onReadable(mixed $stream, callable $callback): int
    {
        return $this->watch($stream, $callback, Event::READ, $this->readIndex, 'readable');
    }

    /**
     * Register a writable stream watcher.
     *
     * @param resource $stream
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function onWritable(mixed $stream, callable $callback): int
    {
        return $this->watch($stream, $callback, Event::WRITE, $this->writeIndex, 'writable');
    }

    /**
     * Schedule a repeating timer.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \RuntimeException
     */
    #[\Override]
    public function repeat(float $interval, callable $callback): int
    {
        if (!is_finite($interval) || $interval <= 0) {
            throw new InvalidArgumentException('Repeating timer interval must be finite and positive.');
        }

        return $this->timer($interval, $callback, true);
    }

    /**
     * Run until stopped or no referenced event remains.
     * @throws \LogicException
     */
    #[\Override]
    public function run(): void
    {
        if ($this->running) {
            throw new LogicException('The event loop is already running.');
        }

        $this->running = true;

        try {
            $this->base->loop();
        } finally {
            $this->running = false;
        }
    }

    /**
     * Request that the running loop stop.
     */
    #[\Override]
    public function stop(): void
    {
        $this->base->stop();
        $this->running = false;
    }

    /**
     * Keep the initiating callback or rearm failure primary on native retirement rejection.
     * @throws \Throwable
     */
    private function cancelAfterFailure(int $id, Throwable $error): never
    {
        try {
            $this->cancel($id);
        } finally {
            throw $error;
        }
    }

    /** A registered stream may be closed before its native callback fires. */
    private static function isLiveStream(mixed $stream): bool
    {
        return is_resource($stream);
    }

    /**
     * Retire a one-shot or rearm a still-owned repeat, preserving its checked deadline.
     * @throws \Throwable
     */
    private function finishTimer(int $id, bool $repeat, float $seconds, int $interval, int $deadline): int
    {
        if (!$repeat) {
            unset($this->events[$id]);

            return $deadline;
        }
        $event = $this->events[$id] ?? null;
        if ($event === null) {
            return $deadline;
        }

        try {
            $next = MonotonicTime::addNanoseconds(MonotonicTime::nowNanoseconds(), $interval);
            if (!$event->add($seconds)) {
                throw new RuntimeException('Unable to rearm event-loop timer.');
            }

            return $next;
        } catch (Throwable $error) {
            $this->cancelAfterFailure($id, $error);
        }
    }

    /**
     * @throws \Throwable
     */
    private function invoke(Closure $callback, mixed ...$arguments): void
    {
        $started = MonotonicTime::nowNanoseconds();

        try {
            $callback(...$arguments);
        } catch (Throwable $error) {
            // Opt-in failing-soak diagnostics only: preserve propagation and
            // expose the original stack when libevent reports only its wrapper.
            if (getenv('RUNWIRE_SOAK_DIAGNOSTICS') === '1') {
                error_log('Runwire soak callback failure: ' . $error->__toString());
            }

            throw $error;
        } finally {
            $elapsed = MonotonicTime::nowNanoseconds() - $started;
            $this->lastTickNanoseconds = $elapsed;
            $this->maxTickNanoseconds = max($this->maxTickNanoseconds, $elapsed);
            $this->callbackOverrunsTotal = LoopTiming::overruns($this->callbackOverrunsTotal, $elapsed, $this->callbackOverrunNanoseconds);
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \RuntimeException
     */
    private function timer(float $seconds, callable $callback, bool $repeat): int
    {
        if (!is_finite($seconds) || $seconds < 0) {
            throw new InvalidArgumentException('Timer delay must be finite and non-negative.');
        }

        // libevent's timeval resolution is microseconds; a positive repeat
        // must not become an immediate zero-duration rearm.
        $seconds = $seconds === 0.0 ? 0.0 : max(0.000001, $seconds);
        $interval = MonotonicTime::secondsToNanoseconds($seconds, true);
        $deadline = MonotonicTime::addNanoseconds(MonotonicTime::nowNanoseconds(), $interval);
        $id = ReadinessRegistration::nextHandle($this->nextId);
        $closure = Closure::fromCallable($callback);
        $event = Event::timer(
            $this->base,
            function () use ($id, $closure, $repeat, $seconds, $interval, &$deadline): void {
                if (!isset($this->events[$id])) {
                    return;
                }

                $now = MonotonicTime::nowNanoseconds();
                $this->maxLagNanoseconds = max($this->maxLagNanoseconds, max(0, $now - $deadline));

                try {
                    $this->invoke($closure, $id);
                } catch (Throwable $error) {
                    $this->cancelAfterFailure($id, $error);
                }

                $deadline = $this->finishTimer($id, $repeat, $seconds, $interval, $deadline);
            },
        );
        if (!$event->add($seconds)) {
            throw new RuntimeException('Unable to register event-loop timer.');
        }
        $this->events[$id] = $event;

        return $id;
    }

    /**
     * @param array<int, int> $index
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function watch(mixed $stream, callable $callback, int $flag, array &$index, string $direction): int
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('A live stream resource is required.');
        }

        $resourceId = get_resource_id($stream);
        if (isset($index[$resourceId])) {
            throw new InvalidArgumentException(sprintf('Stream %d already has a %s watcher.', $resourceId, $direction));
        }

        $id = ReadinessRegistration::nextHandle($this->nextId);
        $closure = Closure::fromCallable($callback);
        $event = new Event(
            $this->base,
            $stream,
            $flag | Event::PERSIST,
            function (mixed $ready) use ($id, $stream, $closure): void {
                if (!isset($this->events[$id]) || !self::isLiveStream($stream)) {
                    return;
                }
                $this->invoke($closure, $ready, $id);
            },
        );
        if (!$event->add()) {
            throw new RuntimeException('Unable to register event-loop stream watcher.');
        }

        $this->events[$id] = $event;
        $index[$resourceId] = $id;
        $this->watcherResources[$id] = [$resourceId, $flag === Event::READ];

        return $id;
    }
}
