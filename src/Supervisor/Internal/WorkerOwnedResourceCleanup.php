<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Network\BoundedConnectionPool;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Throwable;

/**
 * Retires independent worker-owned I/O without allowing observer exceptions to
 * interrupt the remainder of the shutdown inventory.
 */
final class WorkerOwnedResourceCleanup
{
    /** @param array<int, ProcessExecutor> $executors */
    public static function executors(array $executors): void
    {
        foreach ($executors as $executor) {
            try {
                $executor->close();
            } catch (Throwable) {
                // Independent owned resources must still be retired.
            }
        }
    }

    /**
     * @param array<int, HappyEyeballsDialer> $happyDialers
     * @param array<int, Dialer> $dialers
     * @param array<int, Connection> $connections
     * @param array<int, BoundedConnectionPool> $pools
     */
    public static function network(
        array $happyDialers,
        array $dialers,
        array $connections,
        array $pools,
    ): void {
        self::happyDialers($happyDialers);
        self::dialers($dialers);
        self::connections($connections);
        self::pools($pools);
    }

    /**
     * Preserve unresolved ownership after attempting every executor close.
     * @param array<int, ProcessExecutor> $executors
     * @param array<int, ProcessExecutor> $remaining
     * @throws \RuntimeException
     */
    public static function retireExecutors(array $executors, array &$remaining): void
    {
        self::executors($executors);
        $remaining = array_filter($executors, static fn(ProcessExecutor $executor): bool => $executor->retirementPending());
        if ($remaining !== []) {
            throw new \RuntimeException('Worker executor retirement remains unresolved; retry close.');
        }
    }

    /**
     * Attempt each network owner once, retaining only unresolved native ownership.
     * @param array<int, HappyEyeballsDialer> $happyDialers
     * @param array<int, Dialer> $dialers
     * @param array<int, Connection> $connections
     * @param array<int, BoundedConnectionPool> $pools
     * @throws \RuntimeException
     */
    public static function retireNetwork(array &$happyDialers, array &$dialers, array &$connections, array &$pools): void
    {
        [$happyItems, $dialItems, $connectionItems, $poolItems] = [$happyDialers, $dialers, $connections, $pools];
        $happyDialers = $dialers = $connections = $pools = [];
        self::happyDialers($happyItems);
        self::dialers($dialItems);
        $connections = self::connections($connectionItems);
        self::pools($poolItems);
        $happyDialers = array_filter($happyItems, static fn(HappyEyeballsDialer $dialer): bool => $dialer->retirementPending());
        $dialers = array_filter($dialItems, static fn(Dialer $dialer): bool => $dialer->retirementPending());
        $pools = array_filter($poolItems, static fn(BoundedConnectionPool $pool): bool => $pool->retirementPending());
        if ($happyDialers !== [] || $dialers !== []) {
            throw new \RuntimeException('Worker dialer retirement remains unresolved; retry close.');
        }
        if ($connections !== []) {
            throw new \RuntimeException('Worker connection retirement remains unresolved; retry close.');
        }
        if ($pools !== []) {
            throw new \RuntimeException('Worker pool retirement remains unresolved; retry close.');
        }
    }

    /**
     * @param array<int, Connection> $items
     * @return array<int, Connection>
     */
    private static function connections(array $items): array
    {
        $remaining = [];
        foreach ($items as $id => $connection) {
            try {
                $connection->abort();
            } catch (Throwable) {
                // A close observer may throw after complete retirement. Retry only
                // the inert connection's native handles, not its notification.
                try {
                    $connection->abort();
                } catch (Throwable) {
                    $remaining[$id] = $connection;
                }
            }
        }

        return $remaining;
    }

    /** @param array<int, Dialer> $items */
    private static function dialers(array $items): void
    {
        foreach ($items as $dialer) {
            try {
                $dialer->close();
            } catch (Throwable) {
                // Continue closing independently owned outgoing sockets.
            }
        }
    }

    /** @param array<int, HappyEyeballsDialer> $items */
    private static function happyDialers(array $items): void
    {
        foreach ($items as $dialer) {
            try {
                $dialer->close();
            } catch (Throwable) {
                // Continue retiring other pending connector races.
            }
        }
    }

    /** @param array<int, BoundedConnectionPool> $items */
    private static function pools(array $items): void
    {
        foreach ($items as $pool) {
            try {
                $pool->close();
            } catch (Throwable) {
                // A user completion observer must not stop sibling pool teardown.
            }
        }
    }
}
