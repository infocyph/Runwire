<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

/**
 * Applies optional TCP socket tuning to accepted stream resources.
 *
 * @internal
 */
final class TcpSocketTuner
{
    /**
     * Verify the requested native keepalive setting on the actual TCP socket.
     * @param resource|null $stream
     * @throws \RuntimeException
     */
    public static function applyExplicitKeepalive(mixed $stream, bool $enabled): void
    {
        if (!is_resource($stream) || !function_exists('socket_import_stream')
            || !function_exists('socket_set_option') || !function_exists('socket_get_option')
            || !defined('SO_KEEPALIVE') || !defined('SOL_SOCKET')) {
            throw new \RuntimeException('Explicit TCP keepalive requires an available native TCP socket.');
        }

        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $socket = socket_import_stream($stream);
            $expected = $enabled ? 1 : 0;
            if ($socket === false || !socket_set_option($socket, SOL_SOCKET, SO_KEEPALIVE, $expected)
                || socket_get_option($socket, SOL_SOCKET, SO_KEEPALIVE) !== $expected) {
                throw new \RuntimeException('Explicit TCP keepalive could not be verified.');
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Apply an explicit outbound TCP_NODELAY policy, failing when unavailable.
     * @throws \RuntimeException
     */
    public static function applyExplicitNoDelay(mixed $stream, bool $tcpTransport, ?bool $override): void
    {
        if (!$tcpTransport || $override === null) {
            return;
        }
        if (!is_resource($stream) || !self::supported() || !function_exists('socket_get_option')) {
            throw new \RuntimeException('Explicit TCP_NODELAY requires an available native TCP socket.');
        }

        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $socket = socket_import_stream($stream);
            $expected = $override ? 1 : 0;
            if ($socket === false || !socket_set_option($socket, SOL_TCP, TCP_NODELAY, $expected)
                || socket_get_option($socket, SOL_TCP, TCP_NODELAY) !== $expected) {
                throw new \RuntimeException('Explicit TCP_NODELAY could not be verified.');
            }
        } finally {
            restore_error_handler();
        }
    }

    /** @param resource|null $stream */
    public static function applyNoDelayDefault(
        mixed $stream,
        bool $tcpTransport,
        ?bool $override,
        bool $enabled,
    ): void {
        if (!$tcpTransport || $override !== null || !is_resource($stream) || !self::supported()) {
            return;
        }

        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $socket = socket_import_stream($stream);
            if ($socket !== false) {
                socket_set_option($socket, SOL_TCP, TCP_NODELAY, $enabled ? 1 : 0);
            }
        } finally {
            restore_error_handler();
        }
    }

    private static function supported(): bool
    {
        return function_exists('socket_import_stream')
            && function_exists('socket_set_option')
            && defined('SOL_TCP')
            && defined('TCP_NODELAY');
    }
}
