<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process;

use Infocyph\Runwire\Process\Internal\NativeTerminal;
use InvalidArgumentException;

/** Explicit, operator-configured native Linux controlling-terminal policy. */
final readonly class TerminalOptions
{
    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $helper,
        public int $rows = 24,
        public int $columns = 80,
    ) {
        if (!str_starts_with($helper, '/') || str_contains($helper, "\0")) {
            throw new InvalidArgumentException('Native terminal helper must be an absolute trusted executable path.');
        }
        self::validateSize($rows, $columns);
    }

    /** Report availability of the optional native PTY operations on this PHP runtime. */
    public static function supported(): bool
    {
        return NativeTerminal::supported();
    }

    /**
     * Validate Linux terminal dimensions before crossing the ioctl boundary.
     * @throws \InvalidArgumentException
     */
    public static function validateSize(int $rows, int $columns): void
    {
        if ($rows < 1 || $rows > 65_535 || $columns < 1 || $columns > 65_535) {
            throw new InvalidArgumentException('Terminal dimensions must fit positive unsigned 16-bit values.');
        }
    }
}
