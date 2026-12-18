<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Client\ClientRedirectRetryPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http1ConnectedExchange;
use Infocyph\Runwire\Http\Client\Http2MultiplexConnection;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\PoolTransportIdentity;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use Infocyph\Runwire\Network\TlsClientOptions;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** @internal One negotiated physical socket: exclusive H1 or multiplexed H2. */
trait HttpPoolNegotiatedTransportTrait
{
    /** @throws \Throwable */
    private function admitH1(int $id, Http2PoolSlot $slot, Connection $connection): void
    {
        $next = array_key_first($this->waiting);
        if ($next === null || $slot->h1Busy) {
            return;
        }
        if ($slot->admitted && $connection->hasIdleReadiness()) {
            $this->retire($id);

            return;
        }
        $slot->clearTimer($this->loop);
        $waiter = $this->detach($next);
        if ($waiter === null || $waiter->handle->settled()) {
            return;
        }
        $slot->h1Busy = true;

        try {
            $exchange = new Http1ConnectedExchange(
                $this->loop,
                $connection,
                $waiter->request,
                $waiter->headers,
                $waiter->body,
                function (?Connection $idle, ?Throwable $error) use ($id, $slot, $waiter): void {
                    $this->finishH1($id, $slot, $waiter, $idle, $error);
                },
            );
            $exchange->start();
            $this->poolMetrics?->admit($slot);
            $slot->admitted = true;
        } catch (Throwable $error) {
            if ($waiter->handle->settled()) {
                throw $error;
            }
            $slot->h1Busy = false;
            $slot->retiring = true;

            try {
                $this->retire($id);
            } finally {
                $this->complete($waiter, $error);
                $this->scheduleDrain();
            }
        }
    }

    /** @throws \Throwable */
    private function allowsRequest(ClientRequest $request): bool
    {
        if ($this->negotiation === null) {
            $request->protocol->negotiate('h2', true);
        } elseif (!ClientAlpnOffer::samePolicy($request->protocol, $this->negotiation)) {
            return false;
        } elseif (!in_array('h2', ClientAlpnOffer::forPolicy($this->negotiation), true)) {
            return true;
        }

        return $request->method !== 'CONNECT' && ($request->body !== null || in_array($request->method, ['GET', 'HEAD'], true));
    }

    /** @throws \Throwable */
    private function armSlotTimer(int $id, Http2PoolSlot $slot, float $seconds): void
    {
        $slot->timer = $this->loop->delay($seconds, function (int $handle) use ($id, $slot): void {
            if ($slot->timer !== $handle) {
                return;
            }
            $slot->timer = null;
            if (!$slot->ready && !$slot->retiring) {
                $this->failSlot($id, new RuntimeException('H2 pool connection or SETTINGS timeout.'));

                return;
            }
            $this->retire($id);
            $this->scheduleDrain();
        });
    }

    /** @throws \Throwable */
    private function drainReady(int $id, Http2PoolSlot $slot): void
    {
        if ($slot->admitted && $this->partition !== null && $this->capacity?->shouldYield($this->partition) === true) {
            if ($slot->isIdle()) {
                $this->retire($id);
            }

            return;
        }
        if ($slot->mux !== null) {
            $this->fill($slot, $slot->mux);
        } elseif ($slot->connection !== null && $slot->isIdle()) {
            $this->admitH1($id, $slot, $slot->connection);
        }
        if (!$this->isClosed() && $slot->idle()) {
            $slot->idleExpires ??= $this->loop->now() + $this->idleSeconds;
            $this->armSlotTimer($id, $slot, max(0.0, $slot->idleExpires - $this->loop->now()));
        }
    }

    /** @throws \Throwable */
    private function failSlot(int $id, Throwable $error): void
    {
        $failure = ConnectionCallbackDispatcher::retire(null, function () use ($id): void {
            $this->retire($id);
        }, function () use ($error): void {
            $this->rejectOldest($error);
        }, $this->scheduleDrain(...));
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @throws \Throwable */
    private function finishH1(int $id, Http2PoolSlot $slot, Http2PoolWaiter $waiter, ?Connection $idle, ?Throwable $error): void
    {
        $slot->h1Busy = false;
        if ($idle === null || $idle !== $slot->connection || !$idle->isPoolIdleSafe()) {
            $slot->retiring = true;
        }
        $slot->markIdle($this->loop, $this->idleSeconds);

        try {
            $this->complete($waiter, $error);
        } finally {
            if (($this->slots[$id] ?? null) === $slot) {
                $this->scheduleDrain();
            }
        }
    }

    /** @throws \Throwable */
    private function startMux(int $id, Http2PoolSlot $slot, Connection $connection): void
    {
        $slot->mux = new Http2MultiplexConnection($this->loop, $connection, function () use ($id, $slot): void {
            if (($this->slots[$id] ?? null) === $slot && !$slot->retiring) {
                $slot->clearTimer($this->loop);
                $slot->ready = true;
                $this->scheduleDrain();
            }
        }, $this->maxStreams);
        $slot->mux->observeCapacity($this->scheduleDrain(...));
        $slot->mux->start();
    }

    /** @throws \Throwable */
    private function startTransport(int $id, Http2PoolSlot $slot, Connection $connection): void
    {
        $this->verifyTransport($connection);
        $protocol = $this->negotiation === null
            ? ProtocolVersion::HTTP_2
            : $this->negotiation->negotiate($connection->negotiatedProtocol(), $connection->isEncrypted());
        PoolTransportIdentity::bind($connection, $this->key->id());
        if ($protocol === ProtocolVersion::HTTP_2) {
            $this->startMux($id, $slot, $connection);

            return;
        }
        $slot->clearTimer($this->loop);
        $slot->ready = true;
        $this->scheduleDrain();
    }

    /**
     * Validate the exact provisioned TLS offer and per-request control boundary.
     * @throws \InvalidArgumentException
     */
    private function verifiedTls(string $peer, string $revision, DialOptions $options): ?TlsClientOptions
    {
        if ($options->deadline !== null || $options->cancellation !== null) {
            throw new InvalidArgumentException('HTTP pool controls belong to each request.');
        }
        if ($this->origin[0] === 'http') {
            if ($this->negotiation === null || !$this->negotiation->allowPlaintext
                || $this->negotiation->preferred !== ProtocolVersion::HTTP_1_1 || $this->negotiation->allowFallback
                || $options->tls !== null || $revision !== '') {
                throw new InvalidArgumentException('Plaintext dynamic pool needs strict H1 opt-in and no TLS policy.');
            }

            return null;
        }
        $offer = $this->negotiation === null ? ['h2'] : ClientAlpnOffer::forPolicy($this->negotiation);
        $tls = $options->tls ?? new TlsClientOptions($peer, alpnProtocols: $offer);
        if ($revision === '' || strcasecmp($peer, $tls->peerName) !== 0 || $tls->alpnProtocols !== $offer) {
            throw new InvalidArgumentException('HTTP pool requires fixed verified TLS origin, revision and exact ALPN offer.');
        }

        return $tls;
    }

    /** @throws \Throwable */
    private function verifyRequest(ClientRequest $request): void
    {
        if (ClientRedirectRetryPolicy::origin($request->uriForSend()) !== $this->origin || !$this->allowsRequest($request)) {
            throw new InvalidArgumentException('HTTP pool requires an authorized same-origin request and supported method.');
        }
    }

    /** @throws \RuntimeException */
    private function verifyTransport(Connection $connection): void
    {
        if (!$this->key->acceptsTransport($connection)) {
            throw new RuntimeException('HTTP pool transport does not match the configured trust partition.');
        }
        if ($connection->isEncrypted() && (VerifiedOutboundTlsPeers::peerName($connection) === null
            || VerifiedOutboundTlsPeers::policyFingerprint($connection) === null
            || VerifiedOutboundTlsPeers::port($connection) !== $this->endpoint->port)) {
            throw new RuntimeException('HTTP pool requires complete native TLS origin provenance.');
        }
    }
}
