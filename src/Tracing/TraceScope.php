<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tracing;

use Closure;
use Fiber;
use LogicException;
use WeakMap;

/**
 * Owner-scoped trace propagation across explicitly wrapped Fiber boundaries.
 * This object is per worker/request owner: no static global trace identity.
 */
final class TraceScope
{
    private readonly int $pid;

    /** @var WeakMap<object, mixed>|null */
    private ?WeakMap $fibers = null;

    private ?TraceContext $root = null;

    /**
     * Initialize request-owned Fiber tracking without global process context.
     * @throws \LogicException
     */
    public function __construct()
    {
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new LogicException('Trace scope requires a process owner.');
        }
        $this->pid = $pid;
    }

    /**
     * Read the current explicitly owned trace context.
     * @throws \LogicException
     */
    public function current(): ?TraceContext
    {
        $this->assertOwner();

        return $this->contextFor(Fiber::getCurrent());
    }

    /**
     * Restore the previous scope even when a callback fails or a Fiber suspends.
     * @throws \LogicException
     */
    public function run(TraceContext $context, callable $callback): mixed
    {
        $this->assertOwner();
        $fiber = Fiber::getCurrent();
        $previous = $this->contextFor($fiber);
        $this->set($fiber, $context);

        try {
            return $callback();
        } finally {
            $this->set($fiber, $previous);
        }
    }

    /**
     * Explicitly capture parent context for deferred callbacks and child Fibers.
     * @throws \LogicException
     */
    public function wrap(callable $callback): Closure
    {
        $context = $this->current();
        $closure = Closure::fromCallable($callback);
        if ($context === null) {
            return $closure;
        }

        return fn(mixed ...$arguments): mixed => $this->run(
            $context,
            static fn(): mixed => $closure(...$arguments),
        );
    }

    /**
     * @throws \LogicException
     */
    private function assertOwner(): void
    {
        if (getmypid() !== $this->pid) {
            throw new LogicException('A tracing scope must be recreated after fork.');
        }
    }

    /**
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed>|null $fiber
     * @psalm-param Fiber[impure]|null $fiber
     */
    private function contextFor(?Fiber $fiber): ?TraceContext
    {
        if ($fiber === null) {
            return $this->root;
        }
        $context = $this->fibers[$fiber] ?? null;

        return $context instanceof TraceContext ? $context : null;
    }

    /**
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed>|null $fiber
     * @psalm-param Fiber[impure]|null $fiber
     */
    private function set(?Fiber $fiber, ?TraceContext $context): void
    {
        if ($fiber === null) {
            $this->root = $context;

            return;
        }
        if ($context === null) {
            if ($this->fibers !== null) {
                unset($this->fibers[$fiber]);
            }

            return;
        }
        $this->fibers ??= new WeakMap();
        $this->fibers[$fiber] = $context;
    }
}
