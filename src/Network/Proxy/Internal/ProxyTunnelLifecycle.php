<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Proxy\Internal;

use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use LogicException;
use RuntimeException;
use Throwable;

/** @internal Shared resource ownership for the two explicit proxy negotiation protocols. */
trait ProxyTunnelLifecycle
{
    private ?int $closeObserver = null;

    private ?CancellationSubscription $subscription = null;

    private ?int $timer = null;

    private bool $wireStarted = false;

    /** @throws \LogicException */
    private function assertFreshTunnel(): void
    {
        if (VerifiedOutboundTlsPeers::tunnelPort($this->connection) !== null) {
            throw new LogicException('Proxy transport has already transferred to a tunnel target.');
        }
    }

    /** @throws \RuntimeException */
    private function assertTargetPolicy(): void
    {
        if ($this->targetAddressPolicy === null) {
            return;
        }
        $target = trim($this->host, '[]');
        if (filter_var($target, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException('Proxy destination IP policy requires a pre-resolved numeric target.');
        }
        $this->targetAddressPolicy->assertCandidate($target);
    }

    /** @throws \RuntimeException */
    private function assertTunnelWireStarted(): void
    {
        if (!$this->wireStarted) {
            throw new RuntimeException('Proxy sent unsolicited data before negotiation started.');
        }
    }

    /** @throws \LogicException */
    private function assertVerifiedProxyPeer(string $protocol): void
    {
        $verified = VerifiedOutboundTlsPeers::peerName($this->connection);
        if ($this->verifiedProxyPeerName === null || $verified === null
            || strcasecmp($this->verifiedProxyPeerName, $verified) !== 0) {
            throw new LogicException($protocol . ' credentials require a verified proxy TLS identity matching the configured peer.');
        }
    }

    /** @throws \Throwable */
    private function beginTunnel(string $wire, string $protocol): void
    {
        try {
            $this->connection->claimCallbacks(
                $this,
                $this->receive(...),
                $this->onDrain(...),
                function () use ($protocol): void {
                    $this->fail(new RuntimeException('Proxy closed during ' . $protocol . ' negotiation.'));
                },
            );
            if (!$this->pending()) {
                return;
            }
            $this->closeObserver = $this->connection->registerCloseObserver(
                function () use ($protocol): void {
                    $this->fail(new RuntimeException('Proxy connection closed during ' . $protocol . ' negotiation.'));
                },
            );
            if (!$this->pending()) {
                return;
            }
            $this->watchTunnel($protocol);
            if (!$this->pending()) {
                return;
            }
            $this->wireStarted = true;
            if (!$this->connection->write($wire)->accepted()) {
                $this->fail(new RuntimeException($protocol . ' request exceeds connection write budget.'));
            }
        } catch (Throwable $error) {
            if (!$this->pending()) {
                throw $error;
            }
            $this->fail($error);
        }
    }

    /** @throws \Throwable */
    private function finishTunnel(?Throwable $error): void
    {
        $ownsTransport = $this->connection->callbacksOwnedBy($this);
        $failure = ConnectionCallbackDispatcher::retire(
            $error,
            $this->retireTunnelTimer(...),
            function (): void {
                $this->subscription?->unsubscribe();
                $this->subscription = null;
            },
            function (): void {
                if ($this->closeObserver !== null) {
                    $this->connection->unregisterCloseObserver($this->closeObserver);
                    $this->closeObserver = null;
                }
            },
            function (): void {
                if ($this->connection->callbacksOwnedBy($this)) {
                    $this->connection->releaseCallbacks($this);
                }
            },
        );
        if ($failure === null) {
            try {
                VerifiedOutboundTlsPeers::registerTunnelPort($this->connection, $this->port);
            } catch (Throwable $registrationError) {
                $failure = $registrationError;
            }
        }
        if ($failure !== null && $ownsTransport) {
            $failure = ConnectionCallbackDispatcher::retire($failure, $this->connection->abort(...));
        }
        ($this->completion)($failure === null ? $this->connection : null, $failure);
    }

    /** @throws \Throwable */
    private function onDrain(Connection $connection): void
    {
        if ($connection->state() === ConnectionState::CLOSED) {
            $this->fail(new RuntimeException('Proxy connection closed before tunnel negotiation completed.'));
        }
    }

    /**
     * Retire a failed native cancellation once more without abandoning the timer handle.
     * @throws \Throwable
     */
    private function retireTunnelTimer(): void
    {
        if ($this->timer === null) {
            return;
        }

        try {
            $this->loop->cancel($this->timer);
        } catch (Throwable $failure) {
            try {
                $this->loop->cancel($this->timer);
            } catch (Throwable) {
                throw $failure;
            }
        }
        $this->timer = null;
    }

    /** @throws \Throwable */
    private function watchTunnel(string $protocol): void
    {
        $remaining = $this->token?->deadline()->remainingSeconds();
        $delay = $remaining === null ? $this->timeoutSeconds : min($this->timeoutSeconds, $remaining);
        $this->timer = $this->loop->delay(max(0, $delay), function () use ($protocol): void {
            $this->timer = null;
            $this->fail(new RuntimeException($protocol . ' negotiation timed out.'));
        });
        $subscription = $this->token?->onCancel(function (CancellationToken $token): void {
            $this->fail(new CancelledException($token->reason() ?? CancellationReason::HOST_CANCELLED));
        });
        if ($this->pending()) {
            $this->subscription = $subscription;
        } else {
            $subscription?->unsubscribe();
        }
    }
}
