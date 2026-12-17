<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Infocyph\Runwire\Exception\ProcessException;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Internal\MonotonicTime;

/**
 * Owns a child-process resource and its termination lifecycle.
 */
final class ProcessHandle
{
    private const int MAX_OWNED_HANDLES = 64;

    private static int $active = 0;

    /** @var list<array{resource: resource|closed-resource, pid: ?int, process_group: bool, tracked: array<int, string>}> */
    private static array $detached = [];

    private static ?int $registryOwner = null;

    private static int $reserved = 0;

    private readonly int $ownerPid;

    private readonly ?int $pid;

    private readonly bool $processGroup;

    private int $nextTerminalScan = 0;

    /** @var resource|null */
    private mixed $resource;

    private bool $terminalGroup = false;

    /** @var array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int}|null */
    private ?array $terminalStatus = null;


    /** @var array<int, string> */
    private array $trackedDescendants = [];

    /**
     * @param resource $resource
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function __construct(mixed $resource, bool $isolateGroup = true)
    {
        $this->ownerPid = self::registryOwner();
        $this->resource = $resource;
        $status = $this->status();
        $this->pid = $status['pid'] > 1 ? $status['pid'] : null;
        $this->processGroup = $isolateGroup && $this->isolateProcessGroup();
        ++self::$active;
    }

    /**
     * Return the number of detached native handles still owned by this process.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public static function detachedCount(): int
    {
        self::registryOwner();

        return count(self::$detached);
    }

    /**
     * Observe the process-local runner ownership budget without reaping or launching a child.
     * @return array{active:int,reserved:int,detached:int,limit:int}
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public static function ownershipSnapshot(): array
    {
        self::registryOwner();

        return ['active' => self::$active, 'reserved' => self::$reserved, 'detached' => count(self::$detached), 'limit' => self::MAX_OWNED_HANDLES];
    }

    /**
     * Reject new launches before a process can exceed bounded handle ownership.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    public static function prepareSpawn(): void
    {
        self::reapDetached();
        if (self::$active + self::$reserved + count(self::$detached) >= self::MAX_OWNED_HANDLES) {
            throw new ProcessStartException('Process handle ownership limit reached; outstanding children must exit before another launch.');
        }
    }

    /**
     * Retry detached termination and reap only handles whose children have stopped.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public static function reapDetached(): void
    {
        self::registryOwner();
        $remaining = [];
        foreach (self::$detached as $entry) {
            $resource = $entry['resource'];
            if (!is_resource($resource)) {
                continue;
            }
            $tracked = $entry['tracked'];
            if (proc_get_status($resource)['running'] || ProcessTerminator::hasLiveDescendants($tracked)) {
                ProcessTerminator::force($resource, $entry['pid'], $entry['process_group'], $tracked);
            }
            if (ProcessTerminator::hasLiveDescendants($tracked) || !ProcessTerminator::reapStopped($resource)) {
                $entry['tracked'] = $tracked;
                $remaining[] = $entry;
            }
        }

        self::$detached = $remaining;
    }

    /**
     * Release the reservation after launch ownership is transferred or rolled back.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public static function releaseSpawnReservation(): void
    {
        self::registryOwner();
        if (self::$reserved < 1) {
            throw new ProcessException('Process launch reservation underflow.');
        }
        --self::$reserved;
    }

    /**
     * Reserve native process capacity before crossing the proc_open boundary.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    public static function reserveSpawn(): void
    {
        self::prepareSpawn();
        ++self::$reserved;
    }

    /**
     * Retain raw native ownership if construction fails after proc_open succeeds.
     * Only the direct child is known at this boundary.
     * @param resource $process
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public static function retainFailedLaunch(mixed $process): void
    {
        self::registryOwner();
        self::$detached[] = [
            'resource' => $process,
            'pid' => null,
            'process_group' => false,
            'tracked' => [],
        ];
        proc_terminate($process, 9);
    }

    /**
     * Forcefully terminates the owned process tree if it is still running.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function abort(): bool
    {
        $this->assertOwner();
        if (!is_resource($this->resource)) {
            return false;
        }

        return ProcessTerminator::signalOwned(
            $this->resource,
            $this->pid,
            $this->processGroup || $this->terminalGroup,
            true,
            $this->trackedDescendants,
            fn(): bool => $this->status()['running'],
        );
    }

    /**
     * Wait only within the configured post-kill budget for owned children to stop.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function awaitStopped(float $seconds): void
    {
        $this->assertOwner();
        $deadline = MonotonicTime::deadlineAfterSeconds(MonotonicTime::nowNanoseconds(), $seconds);
        while (!$this->stopped()) {
            $remaining = $deadline - MonotonicTime::nowNanoseconds();
            if ($remaining <= 0) {
                return;
            }
            usleep(min(10_000, (int) ceil($remaining / 1_000)));
        }
    }

    /**
     * Closes the process handle and returns its exit code when available.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function close(bool $wait = true): ?int
    {
        $this->assertOwner();
        if (!is_resource($this->resource)) {
            return null;
        }

        $resource = $this->resource;
        if (!$wait) {
            if (!$this->stopped()) {
                self::$detached[] = [
                    'resource' => $resource,
                    'pid' => $this->pid,
                    'process_group' => $this->processGroup || $this->terminalGroup,
                    'tracked' => $this->trackedDescendants,
                ];
                $this->resource = null;
                --self::$active;

                return null;
            }
        }
        $this->resource = null;
        --self::$active;

        return proc_close($resource);
    }

    /**
     * Mark a native PTY child whose helper establishes its own controlling session.
     * Never call setpgid before setsid; termination still verifies the actual group identity.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function enableTerminalGroup(): void
    {
        $this->assertOwner();
        $this->terminalGroup = true;
    }

    /**
     * Reports whether a previously identified descendant remains live.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function hasLiveDescendants(): bool
    {
        $this->assertOwner();

        return ProcessTerminator::hasLiveDescendants($this->trackedDescendants);
    }

    /** Whether this handle owns a native terminal session. */
    public function isTerminal(): bool
    {
        return $this->terminalGroup;
    }


    /**
     * @return resource
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function resource(): mixed
    {
        $this->assertOwner();
        if (!is_resource($this->resource)) {
            throw new ProcessException('Child process handle is unavailable.');
        }

        return $this->resource;
    }

    /**
     * Preserve the first terminal status, including fast exits during construction.
     * @return array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int}
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function status(): array
    {
        $resource = $this->resource();
        if ($this->terminalStatus !== null) {
            return $this->terminalStatus;
        }
        $status = proc_get_status($resource);
        if (!$status['running']) {
            $this->terminalStatus = $status;
        }

        return $status;
    }

    /**
     * Observe native termination without waiting or discarding the cached terminal status.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function stopped(): bool
    {
        $this->assertOwner();

        return !is_resource($this->resource)
            || (!$this->status()['running'] && !$this->hasLiveDescendants());
    }

    /**
     * Gracefully signals the owned process tree when it is still running.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function terminateGracefully(): bool
    {
        $this->assertOwner();
        if (!is_resource($this->resource)) {
            return false;
        }

        return ProcessTerminator::signalOwned(
            $this->resource,
            $this->pid,
            $this->processGroup || $this->terminalGroup,
            false,
            $this->trackedDescendants,
            fn(): bool => $this->status()['running'],
        );
    }


    /**
     * Refresh terminal descendant identities at bounded intervals, before shell exit can reparent jobs.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function trackTerminalDescendants(int $now): void
    {
        $this->assertOwner();
        if (!$this->terminalGroup || $this->pid === null || $now < $this->nextTerminalScan) {
            return;
        }
        $this->nextTerminalScan = $now + 50_000_000;
        ProcessTerminator::track($this->pid, $this->trackedDescendants, fn(): bool => $this->status()['running']);
    }


    /** @throws \Infocyph\Runwire\Exception\ProcessException */
    private static function registryOwner(): int
    {
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new ProcessException('Unable to determine process handle owner.');
        }
        if (self::$registryOwner !== $pid) {
            self::$registryOwner = $pid;
            self::$active = 0;
            self::$detached = [];
            self::$reserved = 0;
        }

        return $pid;
    }

    /** @throws \Infocyph\Runwire\Exception\ProcessException */
    private function assertOwner(): void
    {
        if (getmypid() !== $this->ownerPid) {
            throw new ProcessException('Process handle cannot be used by a forked child.');
        }
    }

    private function isolateProcessGroup(): bool
    {
        if (
            DIRECTORY_SEPARATOR === '\\'
            || $this->pid === null
            || !function_exists('posix_setpgid')
            || !function_exists('posix_getpgid')
        ) {
            return false;
        }

        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            return posix_setpgid($this->pid, $this->pid) || posix_getpgid($this->pid) === $this->pid;
        } finally {
            restore_error_handler();
        }
    }
}
