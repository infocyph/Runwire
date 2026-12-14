<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Throwable;

/** @internal Compose request and dial controls only for the connection phase. */
final class OutboundDial
{
    /**
     * @param callable(?Connection, ?Throwable):void $completion
     * @throws \Throwable
     */
    public static function connect(
        HappyEyeballsDialer $dialer,
        string $endpoint,
        ClientRequest $request,
        DialOptions $options,
        callable $completion,
    ): int {
        $deadline = self::earliest($request->deadline, $options->deadline);
        $token = $request->cancellation;
        $callToken = $options->cancellation;
        if ($token === null || $callToken === null || $token === $callToken) {
            return $dialer->connect($endpoint, $completion, self::options($options, $deadline, $token ?? $callToken));
        }
        $linked = CancellationSource::linked($token, $callToken->deadline());

        try {
            $observer = $callToken->onCancel(static function (CancellationToken $cancelled) use ($linked): void {
                $linked->cancel($cancelled->reason() ?? CancellationReason::HOST_CANCELLED);
            });

            try {
                return $dialer->connect(
                    $endpoint,
                    static function (?Connection $connection, ?Throwable $error) use ($completion, $observer, $linked): void {
                        $observer->unsubscribe();
                        $linked->dispose();
                        $completion($connection, $error);
                    },
                    self::options($options, $deadline, $linked->token()),
                );
            } catch (Throwable $error) {
                $observer->unsubscribe();

                throw $error;
            }
        } catch (Throwable $error) {
            $linked->dispose();

            throw $error;
        }
    }

    /** @throws \InvalidArgumentException */
    private static function earliest(?RequestDeadline $request, ?RequestDeadline $dial): ?RequestDeadline
    {
        $a = $request?->monotonicNanoseconds;
        $b = $dial?->monotonicNanoseconds;
        if ($a === null) {
            return $dial;
        }

        return $b === null || $a <= $b ? $request : $dial;
    }

    /** @throws \InvalidArgumentException */
    private static function options(DialOptions $options, ?RequestDeadline $deadline, ?CancellationToken $token): DialOptions
    {
        return new DialOptions(
            connectTimeoutSeconds: $options->connectTimeoutSeconds,
            deadline: $deadline,
            cancellation: $token,
            connectionLimits: $options->connectionLimits,
            tcpNoDelay: $options->tcpNoDelay,
            tls: $options->tls,
            addressPolicy: $options->addressPolicy,
        );
    }
}
