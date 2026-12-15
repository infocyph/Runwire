<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use FilesystemIterator;
use Infocyph\Runwire\DatagramServer;
use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\Server;
use Infocyph\Runwire\StreamServer;
use InvalidArgumentException;
use UnexpectedValueException;

/** @internal Computes a conservative startup socket ceiling without per-accept kernel probes. */
final class NativeDescriptorBudget
{
    private const int MAX_DESCRIPTOR_SCAN = 1_048_576;

    /**
     * Allocate available descriptor slots after the existing baseline, listener topology and reserve.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     */
    public static function allocate(int $limit, int $open, int $listeners, int $streams, int $reserve, bool $prefork): int
    {
        if ($limit < 1 || $open < 0 || $listeners < 0 || $streams < 0 || $streams > $listeners || $reserve < 1) {
            throw new InvalidArgumentException('Invalid native descriptor budget inputs.');
        }
        $remaining = $limit - $open;
        if ($remaining < $listeners || $remaining - $listeners < $reserve) {
            throw new RuntimeUnavailableException('Native descriptor reserve cannot fit the configured listener topology.');
        }
        if ($streams === 0) {
            return PHP_INT_MAX;
        }
        $available = $remaining - $listeners - $reserve;
        $perListener = $prefork ? $available : intdiv($available, $streams);
        if ($perListener < 1) {
            throw new RuntimeUnavailableException('Native descriptor budget leaves no connection capacity.');
        }

        return $perListener;
    }

    /**
     * Resolve an opt-in Linux startup budget or fail closed when observation is unavailable.
     * @param array<string, Server|StreamServer|DatagramServer> $servers
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     */
    public static function resolve(?int $reserve, array $servers, bool $prefork): int
    {
        if ($reserve === null) {
            return PHP_INT_MAX;
        }
        $snapshot = self::snapshot();
        if ($snapshot === null) {
            throw new RuntimeUnavailableException('Native descriptor budgeting requires a finite Linux descriptor limit and readable fd inventory.');
        }
        $streams = count(array_filter($servers, static fn(Server|StreamServer|DatagramServer $server): bool => !$server instanceof DatagramServer));

        return self::allocate($snapshot['limit'], $snapshot['open'], count($servers), $streams, $reserve, $prefork);
    }

    /** @return array{limit:int,open:int}|null */
    public static function snapshot(): ?array
    {
        $limit = self::softLimit(KernelResourceReader::read('/proc/self/limits'));
        $open = self::openCount();

        return $limit === null || $open === null ? null : ['limit' => $limit, 'open' => $open];
    }

    /** Parse the finite process soft open-files limit; unavailable or unlimited is null. */
    public static function softLimit(?string $limits): ?int
    {
        if ($limits === null || preg_match('/^Max open files\s+([0-9]+)\s+/m', $limits, $matches) !== 1) {
            return null;
        }
        $limit = filter_var($matches[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($limit) ? $limit : null;
    }

    private static function openCount(): ?int
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return null;
        }
        $count = 0;

        try {
            $entries = new FilesystemIterator('/proc/self/fd', FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME);
            for (; $entries->valid(); $entries->next()) {
                if (++$count > self::MAX_DESCRIPTOR_SCAN) {
                    return null;
                }
            }
        } catch (UnexpectedValueException) {
            return null;
        }

        return $count;
    }
}
