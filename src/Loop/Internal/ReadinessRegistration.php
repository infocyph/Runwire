<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Loop\Internal;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Throwable;

/** @internal Owns composite stream/deadline registration and rollback. */
final class ReadinessRegistration
{
    /** @param list<int> $handles */
    public static function cancel(LoopInterface $loop, array &$handles): void
    {
        foreach ($handles as $handle) {
            $loop->cancel($handle);
        }
        $handles = [];
    }

    /**
     * @param list<resource> $read
     * @param list<resource> $write
     * @param Closure(): void $wake
     * @return list<int>
     * @throws \Throwable
     */
    public static function register(LoopInterface $loop, array $read, array $write, float $seconds, Closure $wake): array
    {
        $handles = [];

        try {
            foreach ($read as $stream) {
                $handles[] = $loop->onReadable($stream, $wake);
            }
            foreach ($write as $stream) {
                $handles[] = $loop->onWritable($stream, $wake);
            }
            $handles[] = $loop->delay($seconds, $wake);
        } catch (Throwable $error) {
            self::cancel($loop, $handles);

            throw $error;
        }

        return $handles;
    }
}
