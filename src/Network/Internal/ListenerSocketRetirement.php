<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;

/** @internal Retires one listener's native socket even when reactor cancellation fails. */
final class ListenerSocketRetirement
{
    /**
     * Preserve the first failure while allowing rejected watcher retirement to retry.
     * @param resource|closed-resource|null $stream
     * @param-out int|null $watcher
     * @param-out null $stream
     */
    public static function close(?LoopInterface $loop, ?int &$watcher, mixed &$stream): ?Throwable
    {
        $failure = null;

        try {
            self::cancel($loop, $watcher);
            $watcher = null;
        } catch (Throwable $error) {
            $failure = $error;
        }

        $socket = $stream;
        $stream = null;

        try {
            if (is_resource($socket)) {
                fclose($socket);
            }
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        if ($watcher !== null) {
            try {
                self::cancel($loop, $watcher);
                $watcher = null;
            } catch (Throwable) {
                // The native socket is closed; the inert handle remains retryable.
            }
        }

        return $failure;
    }

    /**
     * @throws \Throwable
     */
    private static function cancel(?LoopInterface $loop, ?int $watcher): void
    {
        if ($watcher !== null) {
            $loop?->cancel($watcher);
        }
    }
}
