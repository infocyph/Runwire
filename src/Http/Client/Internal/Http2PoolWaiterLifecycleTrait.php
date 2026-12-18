<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Coroutine\Internal\CancellationWait;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Throwable;

/** @internal Owns logical H2 admission and outstanding native waiter retirement. */
trait Http2PoolWaiterLifecycleTrait
{
    /** @var array<int,array{wait:?CancellationWait,timer:?int}> */
    private array $retiringWaits = [];

    /** @var array<int,Http2PoolWaiter> */
    private array $waiting = [];

    private function complete(Http2PoolWaiter $waiter, ?Throwable $error): void
    {
        if ($waiter->handle->settled()) {
            return;
        }
        $waiter->handle->complete();
        ($waiter->completion)($error);
    }

    /** @throws \Throwable */
    private function detach(int $id): ?Http2PoolWaiter
    {
        $waiter = $this->waiting[$id] ?? null;
        if ($waiter === null) {
            return null;
        }

        unset($this->waiting[$id]);
        $this->retiringWaits[$id] = ['wait' => $waiter->wait, 'timer' => $waiter->timer];
        $this->poolMetrics?->observe($waiter->started);

        try {
            $this->retireWait($id);
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, function () use ($waiter, $error): void {
                $this->complete($waiter, $error);
            }, $this->scheduleDrain(...));

            throw $error;
        }

        return $waiter;
    }

    /** @throws \Throwable */
    private function reject(int $id, Throwable $error): void
    {
        $waiter = $this->detach($id);
        if ($waiter !== null) {
            $this->poolMetrics?->reject();

            $failure = ConnectionCallbackDispatcher::retire(null, function () use ($waiter, $error): void {
                $this->complete($waiter, $error);
            }, $this->scheduleDrain(...));
            if ($failure !== null) {
                throw $failure;
            }
        }
    }

    /** @throws \Throwable */
    private function rejectOldest(Throwable $error): void
    {
        $id = array_key_first($this->waiting);
        if ($id !== null) {
            $this->reject($id, $error);
        }
    }

    /** @throws \Throwable */
    private function retireWait(int $id): void
    {
        $retirement = $this->retiringWaits[$id] ?? null;
        if ($retirement === null) {
            return;
        }
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            function () use ($id, $retirement): void {
                $retirement['wait']?->close();
                $this->retiringWaits[$id]['wait'] = null;
            },
            function () use ($id, $retirement): void {
                if ($retirement['timer'] !== null) {
                    $this->loop->cancel($retirement['timer']);
                }
                $this->retiringWaits[$id]['timer'] = null;
            },
        );
        if ($failure !== null) {
            throw $failure;
        }
        unset($this->retiringWaits[$id]);
    }
}
