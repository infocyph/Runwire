<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Proxy;

use Closure;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\OutboundAddressPolicy;
use Infocyph\Runwire\Network\Proxy\Internal\ProxyTunnelLifecycle;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Experimental nonblocking HTTP CONNECT tunnel on one already established proxy stream.
 *
 * Authenticated CONNECT requires a dialer-proven TLS identity for the proxy.
 * Nested end-to-end TLS to the original target remains a separate gate.
 */
final class HttpConnectTunnel
{
    use ProxyTunnelLifecycle;

    /** @var Closure(?Connection, ?Throwable):void */
    private readonly Closure $completion;

    private string $header = '';

    private string $state = 'new';

    /**
     * @param callable(?Connection, ?Throwable):void $completion
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $connection,
        private readonly HttpConnectHandshake $handshake,
        private readonly string $host,
        private readonly int $port,
        callable $completion,
        private readonly float $timeoutSeconds = 10.0,
        private readonly ?CancellationToken $token = null,
        private readonly ?OutboundAddressPolicy $targetAddressPolicy = null,
        private readonly ?string $verifiedProxyPeerName = null,
    ) {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0 || $timeoutSeconds > 300) {
            throw new InvalidArgumentException('HTTP CONNECT tunnel timeout is invalid.');
        }

        $this->completion = Closure::fromCallable($completion);
    }

    /**
     * Cancel the pending proxy handshake exactly once, retiring all owned resources.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function cancel(): bool
    {
        if ($this->state !== 'pending') {
            return false;
        }
        $this->fail(new CancelledException(CancellationReason::HOST_CANCELLED));

        return true;
    }

    /**
     * Start one bounded nonblocking proxy handshake with exclusive callback ownership.
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function start(): void
    {
        if ($this->state !== 'new') {
            throw new LogicException('HTTP CONNECT tunnel may start exactly once.');
        }
        $this->assertFreshTunnel();
        $this->token?->throwIfCancelled();
        if ($this->handshake->usesAuthentication()) {
            $this->assertVerifiedProxyPeer('HTTP CONNECT');
        }

        $request = $this->handshake->request($this->host, $this->port);
        $this->assertTargetPolicy();
        $this->state = 'pending';

        $this->beginTunnel($request, 'HTTP CONNECT');
    }

    /**
     * Execute the bounded proxy exchange phase.
     * @throws \LogicException
     * @throws \Throwable
     */
    private function fail(Throwable $error): void
    {
        if ($this->state !== 'pending') {
            return;
        }
        $this->state = 'closed';
        $this->finishTunnel($error);
    }

    private function pending(): bool
    {
        return $this->state === 'pending';
    }

    /**
     * Execute the bounded proxy exchange phase.
     * @throws \LogicException
     * @throws \Throwable
     */
    private function receive(Connection $connection): void
    {
        if ($this->state !== 'pending') {
            return;
        }

        try {
            $this->assertTunnelWireStarted();
            while ($connection->receivedBytes() > 0) {
                // Consume only CONNECT header bytes. Any bytes following the
                // 200 response remain in Connection for the next protocol owner.
                $this->header .= $connection->read(1);
                $length = $this->handshake->responseLength($this->header);
                if ($length === null) {
                    continue;
                }
                if ($length !== strlen($this->header)) {
                    throw new RuntimeException('CONNECT header boundary is inconsistent.');
                }
                $this->state = 'ready';
                $this->finishTunnel(null);

                return;
            }
        } catch (Throwable $error) {
            if (!$this->pending()) {
                throw $error;
            }
            $this->fail($error);
        }
    }
}
