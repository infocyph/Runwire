<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Runtime\CgroupMemoryPressureProbe;

it('uses the smallest charged memory headroom across verified cgroup ancestors', function (): void {
    $files = [
        '/proc/self/cgroup' => '0::/services/worker',
        '/proc/self/mountinfo' => '29 23 0:26 / /sys/fs/cgroup rw - cgroup2 cgroup rw',
        '/sys/fs/cgroup/memory.max' => '1000',
        '/sys/fs/cgroup/memory.current' => '900',
        '/sys/fs/cgroup/services/memory.max' => '500',
        '/sys/fs/cgroup/services/memory.current' => '200',
        '/sys/fs/cgroup/services/worker/memory.max' => 'max',
    ];
    $probe = new CgroupMemoryPressureProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->headroomBytes())->toBe(100);
});

it('distinguishes exhausted cgroup headroom from unavailable measurements', function (?string $limit, ?string $current, ?int $expected): void {
    $files = [
        '/proc/self/cgroup' => '0::/',
        '/proc/self/mountinfo' => '29 23 0:26 / /sys/fs/cgroup rw - cgroup2 cgroup rw',
        '/sys/fs/cgroup/memory.max' => $limit,
        '/sys/fs/cgroup/memory.current' => $current,
    ];
    $probe = new CgroupMemoryPressureProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->headroomBytes())->toBe($expected);
})->with([
    ['100', '150', 0],
    ['100', '100', 0],
    ['100', '0', 100],
    ['0', '0', 0],
    ['max', '0', null],
    ['100', null, null],
    ['100', '-1', null],
    ['100', '99999999999999999999999', null],
    ['99999999999999999999999', '0', null],
    [null, '0', null],
]);

it('does not substitute root memory telemetry for an unverified nested mount', function (): void {
    $files = [
        '/proc/self/cgroup' => '0::/services/worker',
        '/proc/self/mountinfo' => '29 23 0:26 /services /sys/fs/cgroup rw - cgroup2 cgroup rw',
        '/sys/fs/cgroup/memory.max' => '1000',
        '/sys/fs/cgroup/memory.current' => '100',
    ];
    $probe = new CgroupMemoryPressureProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->headroomBytes())->toBeNull();
});

it('distinguishes hard memory headroom from the tighter reclaim pressure threshold', function (): void {
    $files = [
        '/proc/self/cgroup' => '0::/worker',
        '/proc/self/mountinfo' => '29 23 0:26 / /sys/fs/cgroup rw - cgroup2 cgroup rw',
        '/sys/fs/cgroup/memory.max' => '1000',
        '/sys/fs/cgroup/memory.high' => 'max',
        '/sys/fs/cgroup/memory.current' => '200',
        '/sys/fs/cgroup/worker/memory.max' => 'max',
        '/sys/fs/cgroup/worker/memory.high' => '300',
        '/sys/fs/cgroup/worker/memory.current' => '250',
    ];
    $probe = new CgroupMemoryPressureProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->headroomBytes())->toBe(800)
        ->and($probe->pressureHeadroomBytes())->toBe(50);
});

it('fails closed on missing pressure thresholds and distinguishes exceeded high from unknown', function (?string $high, ?int $expected): void {
    $files = [
        '/proc/self/cgroup' => '0::/',
        '/proc/self/mountinfo' => '29 23 0:26 / /sys/fs/cgroup rw - cgroup2 cgroup rw',
        '/sys/fs/cgroup/memory.max' => '1000',
        '/sys/fs/cgroup/memory.high' => $high,
        '/sys/fs/cgroup/memory.current' => '600',
    ];
    $probe = new CgroupMemoryPressureProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->headroomBytes())->toBe(400)
        ->and($probe->pressureHeadroomBytes())->toBe($expected);
})->with([
    ['500', 0],
    ['700', 100],
    ['max', 400],
    [null, null],
    ['-1', null],
]);
