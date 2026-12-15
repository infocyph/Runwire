<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop\Internal;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use OverflowException;
use Throwable;

/** @internal Owns logical loop handles and composite stream/deadline registration. */
final class ReadinessRegistration
{
    /**
     * Retire every independent handle, retaining only rejected native cancellations.
     * @param list<int> $handles
     * @param-out list<int> $handles
     */
    public static function cancel(LoopInterface $loop, array &$handles): ?Throwable
    {
        $failed = [];
        $failure = null;
        foreach ($handles as $handle) {
            try {
                $loop->cancel($handle);
            } catch (Throwable $error) {
                $failed[] = $handle;
                $failure ??= $error;
            }
        }
        $handles = $failed;

        return $failure;
    }

    /**
     * Allocate a never-reused logical handle from a backend-owned sequence.
     * @throws \OverflowException
     */
    public static function nextHandle(int &$next): int
    {
        if ($next === PHP_INT_MAX) {
            throw new OverflowException('Event loop handle space is exhausted.');
        }

        return $next++;
    }

    /**
     * @param list<resource> $read
     * @param list<resource> $write
     * @param Closure(): void $wake
     * @param Closure(int): void $own
     * @throws \Throwable
     */
    public static function register(LoopInterface $loop, array $read, array $write, float $seconds, Closure $wake, Closure $own): int
    {
        foreach ($read as $stream) {
            $own($loop->onReadable($stream, $wake));
        }
        foreach ($write as $stream) {
            $own($loop->onWritable($stream, $wake));
        }

        return $loop->delay($seconds, $wake);
    }
}
