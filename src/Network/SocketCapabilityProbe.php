<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

/**
 * Probes runtime support for optional socket capabilities used by listeners.
 */
final class SocketCapabilityProbe
{
    /**
     * Reports whether SO_REUSEPORT can be configured by the runtime.
     */
    public static function supportsReusePort(): bool
    {
        return defined('SO_REUSEPORT') && self::supportsSocketOption(SOL_SOCKET, SO_REUSEPORT);
    }

    /** Verify native TCP keepalive capability without touching an application socket. */
    public static function supportsTcpKeepalive(): bool
    {
        return defined('SO_KEEPALIVE') && self::supportsSocketOption(SOL_SOCKET, SO_KEEPALIVE);
    }

    /** Verify isolated TCP_NODELAY set/readback capability. */
    public static function supportsTcpNoDelay(): bool
    {
        return defined('SOL_TCP') && defined('TCP_NODELAY') && self::supportsSocketOption(SOL_TCP, TCP_NODELAY);
    }

    /**
     * Reports whether Unix-domain stream sockets are available.
     */
    public static function supportsUnixSockets(): bool
    {
        return in_array('unix', stream_get_transports(), true);
    }

    private static function supportsSocketOption(int $level, int $option): bool
    {
        if (!function_exists('socket_create') || !function_exists('socket_set_option')
            || !function_exists('socket_get_option') || !function_exists('socket_close')) {
            return false;
        }

        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
            if ($socket === false) {
                return false;
            }

            try {
                return socket_set_option($socket, $level, $option, 1)
                    && socket_get_option($socket, $level, $option) === 1;
            } finally {
                socket_close($socket);
            }
        } finally {
            restore_error_handler();
        }
    }
}
