<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

/** @internal Resolves bounded cgroup v2 ancestor paths for conventional unified mounts. */
final class CgroupHierarchy
{
    /**
     * @param callable(string): ?string $read
     * @return list<string>
     */
    public static function directories(callable $read): array
    {
        $root = '/sys/fs/cgroup';
        $membership = $read('/proc/self/cgroup');
        if ($membership === null || preg_match('/^0::(\/[^\r\n]*)$/m', $membership, $match) !== 1) {
            return [$root];
        }
        $path = $match[1];
        if ($path === '/' || strlen($path) > 4096 || str_contains($path, "\0")) {
            return [$root];
        }
        $segments = explode('/', substr($path, 1));
        if (count($segments) > 64 || array_intersect($segments, ['', '.', '..']) !== []) {
            return [$root];
        }
        $mountInfo = $read('/proc/self/mountinfo');
        if ($mountInfo === null || !self::hasRootMount($mountInfo, $root)) {
            return [$root];
        }
        $directories = [$root];
        foreach ($segments as $segment) {
            $root .= '/' . $segment;
            $directories[] = $root;
        }

        return $directories;
    }

    private static function hasRootMount(string $mountInfo, string $root): bool
    {
        foreach (explode("\n", $mountInfo) as $line) {
            $parts = explode(' - ', $line, 2);
            if (count($parts) !== 2 || !str_starts_with($parts[1], 'cgroup2 ')) {
                continue;
            }
            $fields = explode(' ', $parts[0]);
            if (($fields[3] ?? null) === '/' && ($fields[4] ?? null) === $root) {
                return true;
            }
        }

        return false;
    }
}
