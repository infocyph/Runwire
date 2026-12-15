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
        return defined('SO_REUSEPORT') && self::supportsSocketOption(SO_REUSEPORT);
    }

    /** Verify native TCP keepalive capability without touching an application socket. */
    public static function supportsTcpKeepalive(): bool
    {
        return defined('SO_KEEPALIVE') && self::supportsSocketOption(SO_KEEPALIVE);
    }

    /**
     * Reports whether Unix-domain stream sockets are available.
     */
    public static function supportsUnixSockets(): bool
    {
        return in_array('unix', stream_get_transports(), true);
    }

    private static function supportsSocketOption(int $option): bool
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
                return socket_set_option($socket, SOL_SOCKET, $option, 1)
                    && socket_get_option($socket, SOL_SOCKET, $option) === 1;
            } finally {
                socket_close($socket);
            }
        } finally {
            restore_error_handler();
        }
    }
}
