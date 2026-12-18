<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

/** @internal Bounded read owner for runtime procfs and cgroup resource samples. */
final class KernelResourceReader
{
    /** Return a complete bounded kernel resource file, or null if unavailable. */
    public static function read(string $path): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux' || !is_readable($path)) {
            return null;
        }
        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $value = file_get_contents($path, false, null, 0, 1_048_577);
        } finally {
            restore_error_handler();
        }

        return is_string($value) && strlen($value) <= 1_048_576 ? $value : null;
    }
}
