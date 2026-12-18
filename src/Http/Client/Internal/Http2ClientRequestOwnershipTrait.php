<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Client\ClientBodyReadyInterface;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use RuntimeException;
use Throwable;

/** @internal Request deadline, cancellation and upload-ready ownership for multiplexed exchanges. */
trait Http2ClientRequestOwnershipTrait
{
    /** @var array<int, array{timer:?int, subscription:?CancellationSubscription,wakeup:?ClientUploadWakeup,retiring:bool}> */
    private array $requestWatchers = [];

    /** @throws \Throwable */
    private function attachUploadWakeup(int $streamId, ClientRequest $request): void
    {
        if (!$request->body instanceof ClientBodyReadyInterface || !isset($this->requestWatchers[$streamId])) {
            return;
        }
        $owner = new ClientUploadWakeup(function () use ($streamId): void {
            $this->resumeUpload($streamId);
        });
        $this->requestWatchers[$streamId]['wakeup'] = $owner;

        try {
            $owner->start($request->body);
        } catch (Throwable $error) {
            $this->cancelRequest($streamId, $error);
        }
    }

    /**
     * Settle a timed-out or token-cancelled stream without abandoning its siblings.
     * @throws \Throwable
     */
    private function cancelRequest(int $streamId, Throwable $error): void
    {
        if ($this->settled || !isset($this->requestWatchers[$streamId])
            || $this->requestWatchers[$streamId]['retiring']) {
            return;
        }

        try {
            $this->queue($this->session->cancel($streamId, $error));
            $this->retireDrained();
            $this->pump();
        } catch (Throwable $failure) {
            $this->close($failure);
        } finally {
            $this->capacityObserver?->__invoke();
        }
    }

    /** @throws \Throwable */
    private function releaseRequest(int $streamId): void
    {
        $watchers = $this->requestWatchers[$streamId] ?? null;
        if ($watchers === null) {
            return;
        }
        $this->requestWatchers[$streamId]['retiring'] = true;
        $watchers['subscription']?->unsubscribe();
        $this->requestWatchers[$streamId]['subscription'] = null;
        $this->requestWatchers[$streamId]['wakeup'] = null;
        $failure = ConnectionCallbackDispatcher::retire(null, function () use ($watchers): void {
            $watchers['wakeup']?->close();
        });
        if ($watchers['timer'] !== null) {
            try {
                $this->loop->cancel($watchers['timer']);
            } catch (Throwable $timerFailure) {
                try {
                    $this->loop->cancel($watchers['timer']);
                } catch (Throwable) {
                    throw $failure ?? $timerFailure;
                }
            }
        }
        unset($this->requestWatchers[$streamId]);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Retain failed pre-stream retirement in the same owner as admitted streams.
     * Stream zero is reserved and cannot collide with a published request.
     * @param array{timer:int,subscription:?CancellationSubscription,wakeup:?ClientUploadWakeup,retiring:bool} $watchers
     */
    private function rollbackAdmission(array $watchers, Throwable $error): void
    {
        $this->requestWatchers[0] = $watchers;

        try {
            $this->releaseRequest(0);
        } catch (Throwable) {
            ConnectionCallbackDispatcher::retire($error, fn() => $this->close($error));
        }
    }

    /**
     * Register ownership before changing shared HPACK or stream state.
     *
     * @return array{timer:int,subscription:?CancellationSubscription,wakeup:?ClientUploadWakeup,retiring:bool}
     * @throws \Throwable
     */
    private function watchAdmission(ClientRequest $request, float $seconds, int &$streamId): array
    {
        $timer = $this->loop->delay($seconds, function () use (&$streamId): void {
            $this->cancelRequest($streamId, new RuntimeException('HTTP/2 request deadline expired.'));
        });
        $subscription = null;

        try {
            $subscription = $request->cancellation?->onCancel(function (CancellationToken $cancelled) use (&$streamId): void {
                $this->cancelRequest($streamId, new CancelledException($cancelled->reason() ?? CancellationReason::HOST_CANCELLED));
            });
            $request->cancellation?->throwIfCancelled();
        } catch (Throwable $error) {
            $this->rollbackAdmission(['timer' => $timer, 'subscription' => $subscription, 'wakeup' => null, 'retiring' => false], $error);

            throw $error;
        }

        return ['timer' => $timer, 'subscription' => $subscription, 'wakeup' => null, 'retiring' => false];
    }
}
