<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Throwable;

/**
 * Dispatches connection callbacks while preserving deterministic cleanup semantics.
 */
final class ConnectionCallbackDispatcher
{
    /**
     * @param list<Closure> $callbacks
     * @throws \Throwable
     */
    public static function dispatch(array $callbacks, Connection $connection, CloseReason $reason): void
    {
        $firstFailure = null;

        foreach ($callbacks as $callback) {
            try {
                $callback($connection, $reason);
            } catch (Throwable $throwable) {
                $firstFailure ??= $throwable;
            }
        }

        if ($firstFailure !== null) {
            throw $firstFailure;
        }
    }

    /**
     * Invokes a connection callback and runs the supplied failure cleanup on error.
     * @throws \Throwable
     */
    public static function invoke(?Closure $callback, Connection $connection, Closure $onFailure): void
    {
        if ($callback === null) {
            return;
        }

        try {
            $callback($connection);
        } catch (Throwable $throwable) {
            try {
                $onFailure();
            } catch (Throwable) {
                // Preserve the originating callback failure after deterministic cleanup.
            }

            throw $throwable;
        }
    }

    /**
     * Attempt independent retirement actions, preserving the first failure.
     * @param callable(): void ...$actions
     */
    public static function retire(?Throwable $failure, callable ...$actions): ?Throwable
    {
        foreach ($actions as $action) {
            try {
                $action();
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }

        return $failure;
    }
}
