<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Closure;

/**
 * Terminates owned child processes and their isolated POSIX process groups when available.
 *
 * @internal
 */
final readonly class ProcessTerminator
{
    private const int FORCE_SIGNAL = 9;

    private const int GRACEFUL_SIGNAL = 15;

    private const int MAX_TRACKED_DESCENDANTS = 4096;

    /**
     * @param resource $process
     * @param array<int, string> $tracked
     */
    public static function force(mixed $process, ?int $pid = null, bool $processGroup = false, array &$tracked = []): bool
    {
        return self::terminate($process, $pid, $processGroup, self::FORCE_SIGNAL, $tracked);
    }

    /**
     * @param resource $process
     * @param array<int, string> $tracked
     */
    public static function graceful(mixed $process, ?int $pid = null, bool $processGroup = false, array &$tracked = []): bool
    {
        return self::terminate($process, $pid, $processGroup, self::GRACEFUL_SIGNAL, $tracked);
    }

    /**
     * Retain only live descendants whose recorded Linux start identity still matches.
     * @param array<int, string> $tracked
     */
    public static function hasLiveDescendants(array &$tracked): bool
    {
        foreach ($tracked as $pid => $identity) {
            if (!self::matches($pid, $identity)) {
                unset($tracked[$pid]);
            }
        }

        return $tracked !== [];
    }

    /**
     * Reap a direct child only after native status confirms it has exited.
     * The caller must independently establish any descendant obligations.
     * @param resource $process
     */
    public static function reapStopped(mixed $process): bool
    {
        if (self::running($process)) {
            return false;
        }
        proc_close($process);

        return true;
    }

    /**
     * Signal through the owning handle's status observer, retaining the first terminal status.
     * @param resource $process
     * @param array<int, string> $tracked
     * @param Closure(): bool $running
     */
    public static function signalOwned(mixed $process, ?int $pid, bool $processGroup, bool $force, array &$tracked, Closure $running): bool
    {
        return self::terminate(
            $process,
            $pid,
            $processGroup,
            $force ? self::FORCE_SIGNAL : self::GRACEFUL_SIGNAL,
            $tracked,
            $running,
        );
    }

    /** Native terminal-session ownership needs safe POSIX group signalling. */
    public static function terminalSignallingAvailable(): bool
    {
        return function_exists('posix_getpgid') && function_exists('posix_kill');
    }

    /**
     * Track live descendants using the existing identity-fenced Linux discovery.
     * @param array<int, string> $tracked
     * @param Closure(): bool $running
     */
    public static function track(int $pid, array &$tracked, Closure $running): void
    {
        self::hasLiveDescendants($tracked);
        self::discover($pid, $tracked, $running);
    }

    private static function childIdentity(int $child, int $parent): ?string
    {
        $stat = self::stat($child);
        if ($stat === null || $stat['parent'] !== $parent || in_array($stat['state'], ['Z', 'X'], true)) {
            return null;
        }

        return $stat['start'];
    }

    /** @return list<int> */
    private static function directChildren(int $pid): array
    {
        $content = self::readProc(sprintf('/proc/%d/task/%d/children', $pid, $pid), 65_536);
        if ($content === null || trim($content) === '') {
            return [];
        }

        $children = [];
        foreach (preg_split('/\s+/', trim($content)) ?: [] as $value) {
            $child = (int) $value;
            if ($child > 1) {
                $children[] = $child;
            }
        }

        return $children;
    }

    /**
     * @param array<int, string> $tracked
     * @param Closure(): bool $running
     */
    private static function discover(?int $root, array &$tracked, Closure $running): void
    {
        $queue = array_keys($tracked);
        $rootIdentity = $root === null ? null : self::liveRootIdentity($root, $running);
        if ($root !== null && $rootIdentity !== null) {
            $queue[] = $root;
        }
        $seen = array_fill_keys($queue, true);
        for ($offset = 0; isset($queue[$offset]) && count($tracked) < self::MAX_TRACKED_DESCENDANTS; ++$offset) {
            $parent = $queue[$offset];
            $identity = $parent === $root ? $rootIdentity : ($tracked[$parent] ?? null);
            if ($identity !== null) {
                self::discoverChildren($parent, $identity, $queue, $seen, $tracked);
            }
        }
    }

    /**
     * @param list<int> $queue
     * @param array<int, true> $seen
     * @param array<int, string> $tracked
     */
    private static function discoverChildren(int $parent, string $parentIdentity, array &$queue, array &$seen, array &$tracked): void
    {
        if (!self::matches($parent, $parentIdentity)) {
            return;
        }
        $discovered = [];
        foreach (self::directChildren($parent) as $child) {
            if (isset($seen[$child])) {
                continue;
            }
            $seen[$child] = true;
            $identity = self::childIdentity($child, $parent);
            if ($identity === null) {
                continue;
            }
            $discovered[$child] = $identity;
            if (count($tracked) + count($discovered) >= self::MAX_TRACKED_DESCENDANTS) {
                break;
            }
        }

        // A recycled or exited parent must not authorize newly observed children.
        $after = self::stat($parent);
        if ($after !== null && $after['start'] === $parentIdentity && !in_array($after['state'], ['Z', 'X'], true)) {
            $tracked += $discovered;
            array_push($queue, ...array_keys($discovered));
        }
    }

    /** @param Closure(): bool $running */
    private static function liveRootIdentity(int $root, Closure $running): ?string
    {
        $stat = self::stat($root);
        if ($stat === null || in_array($stat['state'], ['Z', 'X'], true) || !$running()) {
            return null;
        }

        return $stat['start'];
    }

    private static function matches(int $pid, string $identity): bool
    {
        $stat = self::stat($pid);

        return $stat !== null && $stat['start'] === $identity && !in_array($stat['state'], ['Z', 'X'], true);
    }

    /** @param positive-int $limit */
    private static function readProc(string $path, int $limit): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux' || !is_readable($path)) {
            return null;
        }

        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $content = file_get_contents($path, false, null, 0, $limit);
        } finally {
            restore_error_handler();
        }

        return is_string($content) ? $content : null;
    }

    /** @param resource $process */
    private static function running(mixed $process): bool
    {
        return proc_get_status($process)['running'];
    }

    /** @param array<int, string> $tracked */
    private static function signalDescendants(array $tracked, int $signal): bool
    {
        $signalled = true;
        foreach (array_reverse($tracked, true) as $child => $identity) {
            if (self::matches($child, $identity) && !posix_kill($child, $signal)) {
                $after = self::stat($child);
                if ($after !== null && $after['start'] === $identity && !in_array($after['state'], ['Z', 'X'], true)) {
                    $signalled = false;
                }
            }
        }

        return $signalled;
    }

    /**
     * @param Closure(): bool $running
     */
    private static function signalGroup(int $pid, int $signal, Closure $running): bool
    {
        return function_exists('posix_getpgid') && posix_getpgid($pid) === $pid
            && $running() && posix_kill(-$pid, $signal);
    }

    /** @return array{parent: int, start: string, state: string}|null */
    private static function stat(int $pid): ?array
    {
        $content = self::readProc(sprintf('/proc/%d/stat', $pid), 8192);
        if ($content === null) {
            return null;
        }
        $end = strrpos($content, ')');
        if ($end === false) {
            return null;
        }
        $fields = explode(' ', trim(substr($content, $end + 1)));
        if (!isset($fields[19]) || preg_match('/^[0-9]+$/D', $fields[19]) !== 1) {
            return null;
        }

        return ['parent' => (int) $fields[1], 'start' => $fields[19], 'state' => $fields[0]];
    }

    /**
     * @param resource $process
     * @param array<int, string> $tracked
     * @param (Closure(): bool)|null $observeRunning
     */
    private static function terminate(mixed $process, ?int $pid, bool $processGroup, int $signal, array &$tracked, ?Closure $observeRunning = null): bool
    {
        $observeRunning ??= static fn(): bool => self::running($process);
        $running = $observeRunning();
        $descendantsSignalled = true;
        if ($pid !== null && $pid > 1 && function_exists('posix_kill')) {
            self::hasLiveDescendants($tracked);
            self::discover($running ? $pid : null, $tracked, $observeRunning);
            $descendantsSignalled = self::signalDescendants($tracked, $signal);
            if ($processGroup && $running && self::signalGroup($pid, $signal, $observeRunning)) {
                return $descendantsSignalled;
            }
        }

        if (!$running || !$observeRunning()) {
            return $descendantsSignalled;
        }

        return proc_terminate($process, $signal) && $descendantsSignalled;
    }
}
