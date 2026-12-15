<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionFactory;
use Infocyph\Runwire\Network\ConnectionLimits;
use Infocyph\Runwire\Network\TlsClientOptions;
use LogicException;
use Throwable;

/** @internal Exclusive post-CONNECT original-target TLS handshake ownership. */
final class VerifiedTargetTlsUpgrade
{
    /**
     * Refuse upgrades unless the cleartext tunnel is exclusively quiescent.
     * @throws \LogicException
     * @throws \Throwable
     */
    public static function assertAllowed(Connection $connection, mixed $stream): void
    {
        if ($connection->isEncrypted()) {
            $connection->abort();

            throw new LogicException('TLS-over-TLS proxy nesting is unavailable; original-target verification cannot be guaranteed.');
        }
        if (!$connection->isPoolIdleSafe() || !is_resource($stream)) {
            throw new LogicException('TLS upgrade requires an unowned, quiescent cleartext tunnel.');
        }
        if (is_array(stream_get_meta_data($stream)['crypto'] ?? null)) {
            $connection->abort();

            throw new LogicException('TLS upgrade refused: an encrypted proxy socket cannot become the original-target TLS peer.');
        }
    }

    /**
     * Bind the successful proxy negotiation target port to the authenticated origin, not the outer proxy socket.
     * @param callable(?Connection,?Throwable):void $completion
     * @return callable(?Connection,?Throwable):void
     */
    public static function bindTunnelPort(Connection $tunnel, TlsClientOptions $policy, callable $completion): callable
    {
        $port = VerifiedOutboundTlsPeers::tunnelPort($tunnel);

        return static function (?Connection $connection, ?Throwable $error) use ($port, $policy, $completion): void {
            if ($connection !== null && $error === null) {
                try {
                    VerifiedOutboundTlsPeers::registerPolicy($connection, $policy, $port);
                    // The original-target TLS proof does not prove a reusable proxy route.
                    PoolTransportIdentity::bind($connection, 'unpooled:tunnel');
                } catch (Throwable $failure) {
                    ConnectionCallbackDispatcher::retire($failure, $connection->abort(...));
                    $completion(null, $failure);

                    return;
                }
            }
            $completion($connection, $error);
        };
    }

    /**
     * The old cleartext Connection has already retired all watchers and given
     * this worker unique ownership of its socket.
     *
     * @param resource|closed-resource $stream
     * @param callable(?Connection, ?Throwable):void $completion
     */
    public static function start(
        LoopInterface $loop,
        mixed $stream,
        TlsClientOptions $policy,
        ConnectionLimits $limits,
        bool $tcpTransport,
        ?bool $tcpNoDelayOverride,
        callable $completion,
    ): void {
        self::startWithBudget($loop, $stream, $policy, $limits, $tcpTransport, $tcpNoDelayOverride, $completion, null);
    }

    /**
     * Preserve the existing queued-byte owner across the verified TLS handoff.
     * @param resource|closed-resource $stream
     * @param callable(?Connection, ?Throwable):void $completion
     */
    public static function startWithBudget(
        LoopInterface $loop,
        mixed $stream,
        TlsClientOptions $policy,
        ConnectionLimits $limits,
        bool $tcpTransport,
        ?bool $tcpNoDelayOverride,
        callable $completion,
        ?ByteBudget $budget,
    ): void {
        $notify = Closure::fromCallable($completion);
        if (!is_resource($stream)) {
            self::failed($stream, $notify, new LogicException('Original target TLS stream is no longer open.'));

            return;
        }

        try {
            ClientTlsHandshake::start(
                $loop,
                $stream,
                $policy,
                function (?string $alpn) use (
                    $loop,
                    $stream,
                    $policy,
                    $limits,
                    $tcpTransport,
                    $tcpNoDelayOverride,
                    $notify,
                    $budget,
                ): void {
                    if (!self::isLiveStream($stream)) {
                        self::failed($stream, $notify, new LogicException('Original target TLS stream closed during handshake.'));

                        return;
                    }
                    self::verified($loop, $stream, $policy, $limits, $tcpTransport, $tcpNoDelayOverride, $notify, $alpn, $budget);
                },
                function (Throwable $error) use ($stream, $notify): void {
                    self::failed($stream, $notify, $error);
                },
            );
        } catch (Throwable $error) {
            self::failed($stream, $notify, $error);
        }
    }

    /**
     * @param Closure(?Connection, ?Throwable):void $notify
     */
    private static function failed(mixed $stream, Closure $notify, Throwable $error): void
    {
        if (is_resource($stream)) {
            fclose($stream);
        }

        $notify(null, $error);
    }

    private static function isLiveStream(mixed $stream): bool
    {
        return is_resource($stream);
    }

    /**
     * @param resource $stream
     * @param Closure(?Connection, ?Throwable):void $notify
     */
    private static function verified(
        LoopInterface $loop,
        mixed $stream,
        TlsClientOptions $policy,
        ConnectionLimits $limits,
        bool $tcpTransport,
        ?bool $tcpNoDelayOverride,
        Closure $notify,
        ?string $alpn,
        ?ByteBudget $budget,
    ): void {
        try {
            $encrypted = ConnectionFactory::accepted(
                $loop,
                $stream,
                $limits,
                negotiatedProtocol: $alpn,
                encrypted: true,
                bufferBudget: $budget,
                tcpTransport: $tcpTransport,
                tcpNoDelayOverride: $tcpNoDelayOverride,
                strictTlsPeerEof: true,
            );
            VerifiedOutboundTlsPeers::registerPolicy($encrypted, $policy);
        } catch (Throwable $error) {
            self::failed($stream, $notify, $error);

            return;
        }

        // Do not catch consumer exceptions and invoke a second completion.
        $notify($encrypted, null);
    }
}
