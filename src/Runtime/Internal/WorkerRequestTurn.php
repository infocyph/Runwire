<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Closure;
use LogicException;
use Throwable;

/**
 * Single-use synchronous host admission with explicit revocation.
 * @internal
 */
final class WorkerRequestTurn
{
    private bool $active = true;

    /** @var (Closure(): bool)|null */
    private ?Closure $dispatch;

    private ?Throwable $failure = null;

    private bool $recycleRequested = false;

    /** @param Closure(): bool $dispatch */
    public function __construct(Closure $dispatch)
    {
        $this->dispatch = $dispatch;
    }

    /** @throws \Throwable */
    public function dispatch(): void
    {
        $dispatch = $this->dispatch;
        $this->dispatch = null;

        try {
            if ($dispatch === null) {
                throw new LogicException('FrankenPHP request callback is no longer owned by this host turn.');
            }
            $this->recycleRequested = $dispatch();
        } catch (Throwable $error) {
            if ($this->active) {
                $this->failure ??= $error;
            }

            throw $error;
        }
    }

    /** Reports whether the admitted request reached its recycle threshold. */
    public function recycleRequested(): bool
    {
        return $this->recycleRequested;
    }

    /** Revoke the callback and release all request-owner references. */
    public function retire(): void
    {
        $this->active = false;
        $this->dispatch = null;
        $this->failure = null;
    }

    /** @throws \Throwable */
    public function throwIfFailed(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
