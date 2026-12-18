<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

/** @internal Contains native TLS read alerts at the transport error boundary. */
final readonly class TlsStreamReader
{
    /**
     * Read decrypted bytes without exporting peer-triggered native SSL warnings.
     * @param resource $stream
     * @param positive-int $length
     */
    public static function read(mixed $stream, int $length): string|false
    {
        /** @var ?\Closure(int, string): bool $handler */
        static $handler = null;
        $handler ??= self::readWarning(...);
        set_error_handler($handler);

        try {
            return fread($stream, $length);
        } finally {
            restore_error_handler();
        }
    }

    private static function readWarning(int $severity, string $message): bool
    {
        return $severity === E_WARNING && str_starts_with($message, 'fread(): SSL operation failed');
    }
}
