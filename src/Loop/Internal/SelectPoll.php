<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop\Internal;

use RuntimeException;
use ValueError;

/** @internal Owns native select invocation and permanent/recoverable failure classification. */
final class SelectPoll
{
    /**
     * Reject permanent failures, including the actual native descriptor-set limit.
     * @throws \RuntimeException
     */
    public static function assertRecoverableFailure(?string $warning, int $prunedWatchers): void
    {
        if ($warning !== null && str_contains($warning, 'FD_SETSIZE')) {
            throw new RuntimeException('stream_select() exceeded the native descriptor-set limit; reduce inherited descriptors or select a qualified Event backend.');
        }
        if ($prunedWatchers > 0 || ($warning !== null && str_contains($warning, 'Interrupted system call'))) {
            return;
        }

        throw new RuntimeException($warning ?? 'stream_select() failed permanently.');
    }

    /**
     * Wait for ready native streams while preserving the caller's error handler.
     * @param array<array-key, resource> $read
     * @param array<array-key, resource> $write
     * @param-out array<array-key, resource> $read
     * @param-out array<array-key, resource> $write
     * @param-out string|null $warning
     * @throws \RuntimeException
     */
    public static function wait(array &$read, array &$write, ?int $seconds, int $microseconds, ?string &$warning): int|false
    {
        $except = null;
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            if ($severity !== E_WARNING || !str_starts_with($message, 'stream_select():')) {
                return false;
            }

            $warning = $message;

            return true;
        });

        try {
            return stream_select($read, $write, $except, $seconds, $microseconds);
        } catch (ValueError $error) {
            throw new RuntimeException('stream_select() failed permanently.', 0, $error);
        } finally {
            restore_error_handler();
        }
    }
}
