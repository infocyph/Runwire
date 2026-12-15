<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;

/**
 * Controls one native worker attachment without owning its event loop.
 */
final class NativeWorkerHandle
{
    private readonly Closure $closeCallback;

    private readonly Closure $drainedCallback;

    private readonly Closure $forceStopCallback;

    private readonly Closure $stopCallback;

    private bool $closed = false;

    private bool $closing = false;

    /**
     * @param callable(): void $stop
     * @param callable(): void $forceStop
     * @param callable(): void $close
     * @param callable(): bool $drained
     */
    public function __construct(callable $stop, callable $forceStop, callable $close, callable $drained)
    {
        $this->stopCallback = Closure::fromCallable($stop);
        $this->forceStopCallback = Closure::fromCallable($forceStop);
        $this->closeCallback = Closure::fromCallable($close);
        $this->drainedCallback = Closure::fromCallable($drained);
    }

    /**
     * Cancel an attachment watcher, retaining its handle on rejection.
     * @param-out int|null $watcher
     * @throws \Throwable
     */
    public static function cancelWatcher(LoopInterface $loop, ?int &$watcher): void
    {
        if ($watcher !== null) {
            $loop->cancel($watcher);
            $watcher = null;
        }
    }

    /**
     * Release resources owned by the attachment.
     */
    public function close(): void
    {
        if ($this->closed || $this->closing) {
            return;
        }

        $this->closing = true;

        try {
            ($this->closeCallback)();
            $this->closed = true;
        } finally {
            $this->closing = false;
        }
    }

    /**
     * Drive an owned loop, preserving its primary failure through teardown.
     * @throws \Throwable
     */
    public function drive(LoopInterface $loop): void
    {
        $failure = null;

        try {
            $loop->run();
        } catch (Throwable $error) {
            $failure = $error;
        }

        $failures = [];
        ApplicationShutdown::collect($failures, $this->close(...));
        ApplicationShutdown::resolve($failure, $failures);
    }

    /**
     * Determine whether graceful shutdown has drained this attachment.
     */
    public function drained(): bool
    {
        return $this->closed || ($this->drainedCallback)();
    }

    /**
     * Begin graceful or forced shutdown of the attachment.
     */
    public function stop(bool $force = false): void
    {
        if ($this->closed) {
            return;
        }

        ($force ? $this->forceStopCallback : $this->stopCallback)();
    }
}
