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
 * Experimental nonblocking SOCKS5 CONNECT over one established proxy socket.
 *
 * Credential exchange requires the verified outbound TLS identity of the proxy.
 * Nested original-destination TLS is not established by this adapter.
 */
final class Socks5Tunnel
{
    use ProxyTunnelLifecycle;

    /** @var Closure(?Connection, ?Throwable):void */
    private readonly Closure $completion;

    private string $phase = 'new';

    private string $reply = '';

    /**
     * @param callable(?Connection, ?Throwable):void $completion
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $connection,
        private readonly Socks5Handshake $handshake,
        private readonly string $host,
        private readonly int $port,
        callable $completion,
        private readonly float $timeoutSeconds = 10.0,
        private readonly ?CancellationToken $token = null,
        private readonly ?OutboundAddressPolicy $targetAddressPolicy = null,
        private readonly ?string $verifiedProxyPeerName = null,
    ) {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0 || $timeoutSeconds > 300) {
            throw new InvalidArgumentException('SOCKS5 tunnel timeout is invalid.');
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
        if (!$this->pending()) {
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
        if ($this->phase !== 'new') {
            throw new LogicException('SOCKS5 tunnel may start only once.');
        }
        $this->assertFreshTunnel();
        $this->token?->throwIfCancelled();
        if ($this->handshake->usesAuthentication()) {
            $this->assertVerifiedProxyPeer('SOCKS5');
        }
        // Validate DNS disclosure policy and target before writing any bytes.
        $this->handshake->connectRequest($this->host, $this->port);
        $this->assertTargetPolicy();
        $this->phase = 'method';

        $this->beginTunnel($this->handshake->greeting(), 'SOCKS5');
    }

    /**
     * Execute the bounded proxy exchange phase.
     * @throws \LogicException
     * @throws \Throwable
     */
    private function fail(Throwable $error): void
    {
        if (!$this->pending()) {
            return;
        }
        $this->phase = 'closed';
        $this->finishTunnel($error);
    }

    /** Execute the bounded proxy exchange phase. */
    private function pending(): bool
    {
        return $this->phase === 'method' || $this->phase === 'authentication' || $this->phase === 'connect';
    }

    /**
     * Execute the bounded proxy exchange phase.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function readAuthenticationReply(Connection $connection): void
    {
        if (strlen($this->reply) < 2) {
            return;
        }
        $this->handshake->verifyAuthentication($this->reply);
        $this->reply = '';
        $this->phase = 'connect';
        if (!$connection->write($this->handshake->connectRequest($this->host, $this->port))->accepted()) {
            throw new RuntimeException('SOCKS5 authenticated CONNECT exceeds connection write budget.');
        }
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function readConnectReply(): void
    {
        $size = $this->handshake->replyLength($this->reply);
        if ($size === null) {
            return;
        }
        if ($size !== strlen($this->reply)) {
            throw new RuntimeException('SOCKS5 reply boundary mismatch.');
        }
        $this->phase = 'ready';
        $this->finishTunnel(null);
    }

    /**
     * Execute the bounded proxy exchange phase.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function readMethodReply(Connection $connection): void
    {
        if (strlen($this->reply) < 2) {
            return;
        }
        $this->handshake->verifyMethod($this->reply);
        $this->reply = '';
        if ($this->handshake->usesAuthentication()) {
            $this->phase = 'authentication';
            if (!$connection->write($this->handshake->credentials())->accepted()) {
                throw new RuntimeException('SOCKS5 authentication request exceeds connection write budget.');
            }

            return;
        }

        $this->phase = 'connect';
        if (!$connection->write($this->handshake->connectRequest($this->host, $this->port))->accepted()) {
            throw new RuntimeException('SOCKS5 CONNECT request exceeds connection write budget.');
        }
    }

    /**
     * Execute the bounded proxy exchange phase.
     * @throws \LogicException
     * @throws \Throwable
     */
    private function receive(Connection $connection): void
    {
        if (!$this->pending()) {
            return;
        }

        try {
            $this->assertTunnelWireStarted();
            while ($connection->receivedBytes() > 0 && $this->pending()) {
                $this->reply .= $connection->read(1);
                if ($this->phase === 'method') {
                    $this->readMethodReply($connection);
                } elseif ($this->phase === 'authentication') {
                    $this->readAuthenticationReply($connection);
                } else {
                    $this->readConnectReply();
                }
            }
        } catch (Throwable $error) {
            if (!$this->pending()) {
                throw $error;
            }
            $this->fail($error);
        }
    }
}
