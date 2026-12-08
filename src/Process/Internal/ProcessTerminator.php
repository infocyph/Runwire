<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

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

    /** @param array<int, string> $tracked */
    private static function discover(?int $root, array &$tracked): void
    {
        $queue = array_keys($tracked);
        if ($root !== null) {
            $queue[] = $root;
        }
        $seen = array_fill_keys($queue, true);
        for ($offset = 0; isset($queue[$offset]) && count($tracked) < self::MAX_TRACKED_DESCENDANTS; ++$offset) {
            $parent = $queue[$offset];
            if (isset($tracked[$parent]) && !self::matches($parent, $tracked[$parent])) {
                continue;
            }
            foreach (self::directChildren($parent) as $child) {
                if (isset($seen[$child])) {
                    continue;
                }
                $seen[$child] = true;
                $stat = self::stat($child);
                if ($stat === null || $stat['parent'] !== $parent || in_array($stat['state'], ['Z', 'X'], true)) {
                    continue;
                }
                $tracked[$child] = $stat['start'];
                $queue[] = $child;
                if (count($tracked) >= self::MAX_TRACKED_DESCENDANTS) {
                    return;
                }
            }
        }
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

        set_error_handler(static fn (int $severity): bool => $severity === E_WARNING);
        try {
            $content = file_get_contents($path, false, null, 0, $limit);
        } finally {
            restore_error_handler();
        }

        return is_string($content) ? $content : null;
    }

    /**
     * @param resource $process
     * @param array<int, string> $tracked
     */
    private static function terminate(mixed $process, ?int $pid, bool $processGroup, int $signal, array &$tracked): bool
    {
        $running = proc_get_status($process)['running'];
        $descendantsSignalled = true;
        if ($pid !== null && $pid > 1 && function_exists('posix_kill')) {
            self::hasLiveDescendants($tracked);
            self::discover($running ? $pid : null, $tracked);
            foreach (array_reverse($tracked, true) as $child => $identity) {
                if (self::matches($child, $identity) && !posix_kill($child, $signal) && self::matches($child, $identity)) {
                    $descendantsSignalled = false;
                }
            }
            if ($running && $processGroup && function_exists('posix_getpgid') && posix_getpgid($pid) === $pid
                && proc_get_status($process)['running'] && posix_kill(-$pid, $signal)) {
                return $descendantsSignalled;
            }
        }

        if (!$running || !proc_get_status($process)['running']) {
            return $descendantsSignalled;
        }

        return proc_terminate($process, $signal) && $descendantsSignalled;
    }
}
