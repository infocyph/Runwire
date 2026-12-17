<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Fixtures;

use RuntimeException;

/** User-stream operations are called natively by PHP for descriptor close fault injection. */
final class DescriptorCloseFaultStream
{
    /** @var resource|null */
    public mixed $context = null;

    /** @var list<string> */
    public static array $closed = [];

    public string $path = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if ($mode !== 'r') {
            return false;
        }
        $this->path = $path;
        if (($options & STREAM_USE_PATH) !== 0) {
            $openedPath = $path;
        }

        return true;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return $option === STREAM_OPTION_BLOCKING && $arg1 === 0 && ($arg2 === null || $arg2 === 0);
    }

    /** @throws \RuntimeException */
    public function stream_close(): void
    {
        self::$closed[] = $this->path;
        if (!str_ends_with($this->path, '/pass')) {
            throw new RuntimeException($this->path);
        }
    }
}
