<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Fixtures;

use Closure;
use Infocyph\Runwire\Loop\Internal\SwooleReactorInterface;
use RuntimeException;

final class BatchOSwooleReactor implements SwooleReactorInterface
{
    /** @var list<Closure> */
    private array $deferred = [];

    public int $deferCalls = 0;

    public bool $rejectNextAdd = false;

    public bool $rejectNextAfter = false;

    public int $rejectAfterIn = 0;

    public bool $rejectNextDefer = false;

    public int $rejectRepeatIn = 0;

    public int $rejectClearCount = 0;

    public int $rejectClearIn = 0;

    public int $rejectDeleteIn = 0;

    public int $rejectDeleteCount = 0;

    private int $nextTimerId = 1;

    private bool $resumed = false;

    /** @var array<int, array{callback: Closure, repeat: bool}> */
    private array $timers = [];

    /** @var array<int, array{read: ?Closure, write: ?Closure, flags: int}> */
    private array $watchers = [];

    public function __construct(private readonly int $currentCoroutineId = 17) {}

    #[\Override]
    public function add(mixed $stream, ?Closure $read, ?Closure $write, int $flags): bool
    {
        if ($this->rejectNextAdd) {
            $this->rejectNextAdd = false;

            return false;
        }
        if (!is_resource($stream)) {
            return false;
        }

        $this->watchers[get_resource_id($stream)] = [
            'read' => $read,
            'write' => $write,
            'flags' => $flags,
        ];

        return true;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function after(int $milliseconds, Closure $callback): int
    {
        if ($this->rejectNextAfter || ($this->rejectAfterIn > 0 && --$this->rejectAfterIn === 0)) {
            $this->rejectNextAfter = false;

            throw new RuntimeException('Injected host timer rejection.');
        }
        unset($milliseconds);
        $id = $this->nextTimerId++;
        $this->timers[$id] = ['callback' => $callback, 'repeat' => false];

        return $id;
    }

    #[\Override]
    public function clearTimer(int $timerId): bool
    {
        if ($this->rejectClearCount > 0) {
            --$this->rejectClearCount;

            return false;
        }
        if (($this->rejectClearIn > 0 && --$this->rejectClearIn === 0) || !isset($this->timers[$timerId])) {
            return false;
        }

        unset($this->timers[$timerId]);

        return true;
    }

    #[\Override]
    public function coroutineId(): int
    {
        return $this->currentCoroutineId;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function defer(Closure $callback): void
    {
        ++$this->deferCalls;
        if ($this->rejectNextDefer) {
            $this->rejectNextDefer = false;

            throw new RuntimeException('Injected host defer rejection.');
        }
        $this->deferred[] = $callback;
    }

    #[\Override]
    public function delete(mixed $stream): bool
    {
        if ($this->rejectDeleteCount > 0) {
            --$this->rejectDeleteCount;

            return false;
        }
        if (($this->rejectDeleteIn > 0 && --$this->rejectDeleteIn === 0) || !is_resource($stream)) {
            return false;
        }

        unset($this->watchers[get_resource_id($stream)]);

        return true;
    }

    /** Dispatch one native timer even when its owning Runwire handle was revoked. */
    public function fireNextTimer(): bool
    {
        $timerId = array_key_first($this->timers);
        if ($timerId === null) {
            return false;
        }

        $timer = $this->timers[$timerId];
        if (!$timer['repeat']) {
            unset($this->timers[$timerId]);
        }
        ($timer['callback'])();

        return true;
    }

    /** Dispatch a still-native readable registration after a rejected deletion. */
    public function fireReadable(mixed $stream): bool
    {
        $callback = $this->readableCallback($stream);
        if ($callback === null) {
            return false;
        }

        $callback();

        return true;
    }

    /** Retain a native delivery callback for stale-readiness regression tests. */
    public function readableCallback(mixed $stream): ?Closure
    {
        return is_resource($stream) ? ($this->watchers[get_resource_id($stream)]['read'] ?? null) : null;
    }

    #[\Override]
    public function readFlag(): int
    {
        return 1;
    }

    /** @throws \RuntimeException */
    #[\Override]
    public function repeat(int $milliseconds, Closure $callback): int
    {
        if ($this->rejectRepeatIn > 0 && --$this->rejectRepeatIn === 0) {
            throw new RuntimeException('Injected host repeat rejection.');
        }
        unset($milliseconds);
        $id = $this->nextTimerId++;
        $this->timers[$id] = ['callback' => $callback, 'repeat' => true];

        return $id;
    }

    #[\Override]
    public function resumeCoroutine(int $coroutineId): bool
    {
        if ($coroutineId !== $this->currentCoroutineId) {
            return false;
        }

        $this->resumed = true;

        return true;
    }

    #[\Override]
    public function set(mixed $stream, ?Closure $read, ?Closure $write, int $flags): bool
    {
        if (!is_resource($stream)) {
            return false;
        }

        $this->watchers[get_resource_id($stream)] = [
            'read' => $read,
            'write' => $write,
            'flags' => $flags,
        ];

        return true;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function suspendCoroutine(): void
    {
        $this->resumed = false;

        for ($iterations = 0; !$this->wasResumed() && $iterations < 1_000; ++$iterations) {
            if ($this->deferred !== []) {
                $callback = array_shift($this->deferred);
                $callback();

                continue;
            }

            if (!$this->fireNextTimer()) {
                throw new RuntimeException('Fake Swoole reactor has no event capable of resuming the host coroutine.');
            }
        }

        if (!$this->wasResumed()) {
            throw new RuntimeException('Fake Swoole reactor exceeded its bounded dispatch budget.');
        }
    }

    #[\Override]
    public function writeFlag(): int
    {
        return 2;
    }
    private function wasResumed(): bool
    {
        return $this->resumed;
    }
}
