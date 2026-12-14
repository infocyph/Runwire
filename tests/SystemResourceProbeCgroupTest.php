<?php

declare(strict_types=1);

use Infocyph\Runwire\Runtime\Internal\SystemResourceProbe;

it('respects the lowest host, quota and effective cpuset limits', function (): void {
    $cgroup = [
        '/sys/fs/cgroup/cpu.max' => '250000 100000',
        '/sys/fs/cgroup/cpuset.cpus.effective' => '0-3,6-8',
        '/sys/fs/cgroup/memory.max' => '268435456',
    ];
    $probe = new SystemResourceProbe(
        static fn(string $path): ?string => $cgroup[$path] ?? null,
        hostCpuCount: 16,
        hostMemoryBytes: 2_147_483_648,
    );

    expect($probe->probe()->effectiveCpuCount)->toBe(2)
        ->and($probe->probe()->effectiveMemoryBytes)->toBe(268_435_456);
});

it('conservatively handles fractional CPU quotas without inflating worker capacity', function (): void {
    $probe = new SystemResourceProbe(
        static fn(string $path): ?string => $path === '/sys/fs/cgroup/cpu.max' ? '150000 100000' : null,
        hostCpuCount: 8,
    );

    expect($probe->probe()->effectiveCpuCount)->toBe(1);
});

it('does not overstate container CPUs for malformed or overlapping cpusets', function (): void {
    foreach (['0-3,2-5', '3-1', '0-3,0', '0-', '9999999999999999999999999', '0-1000001'] as $value) {
        $probe = new SystemResourceProbe(
            static fn(string $path): ?string => $path === '/sys/fs/cgroup/cpuset.cpus.effective' ? $value : null,
            hostCpuCount: 32,
        );
        expect($probe->probe()->effectiveCpuCount)->toBe(1);
    }
});

it('keeps valid sparse cpusets bounded without double counting', function (): void {
    $probe = new SystemResourceProbe(
        static fn(string $path): ?string => $path === '/sys/fs/cgroup/cpuset.cpus.effective' ? '0-1,4,8-10' : null,
        hostCpuCount: 32,
    );

    expect($probe->probe()->effectiveCpuCount)->toBe(6);
});

it('rejects malformed resource probe overrides after constructor-bypassing hydration', function (): void {
    $reflection = new ReflectionClass(SystemResourceProbe::class);
    $broken = $reflection->newInstanceWithoutConstructor();
    (new ReflectionProperty(SystemResourceProbe::class, 'hostCpuCount'))->setValue($broken, 0);
    (new ReflectionProperty(SystemResourceProbe::class, 'hostMemoryBytes'))->setValue($broken, 1024);

    expect(fn(): \Infocyph\Runwire\Runtime\RuntimeEnvironmentProbe => new \Infocyph\Runwire\Runtime\RuntimeEnvironmentProbe($broken))
        ->toThrow(InvalidArgumentException::class, 'CPU count override must be positive');
});

it('does not inflate CPU capacity from overflowing or malformed cgroup counters', function (): void {
    foreach ([
        '999999999999999999999999999 100000',
        '100000 999999999999999999999999999',
        '100000 0',
        'invalid 100000',
        '200000 100000 extra',
        'max invalid',
    ] as $value) {
        $probe = new SystemResourceProbe(
            static fn(string $path): ?string => $path === '/sys/fs/cgroup/cpu.max' ? $value : null,
            hostCpuCount: 32,
        );
        expect($probe->probe()->effectiveCpuCount)->toBe(1);
    }
    $probe = new SystemResourceProbe(
        static fn(string $path): ?string => $path === '/sys/fs/cgroup/cpuset.cpus.effective' ? '0-' . PHP_INT_MAX : null,
        hostCpuCount: 32,
    );
    expect($probe->probe()->effectiveCpuCount)->toBe(1);
});

it('respects finite parent limits for a nested unified cgroup with unlimited child limits', function (): void {
    $cgroup = [
        '/proc/self/cgroup' => '0::/services/worker',
        '/proc/self/mountinfo' => '29 23 0:26 / /sys/fs/cgroup rw - cgroup2 cgroup rw',
        '/sys/fs/cgroup/cpu.max' => 'max 100000',
        '/sys/fs/cgroup/services/cpu.max' => '200000 100000',
        '/sys/fs/cgroup/services/worker/cpu.max' => 'max 100000',
        '/sys/fs/cgroup/memory.max' => 'max',
        '/sys/fs/cgroup/services/memory.max' => '268435456',
        '/sys/fs/cgroup/services/worker/memory.max' => 'max',
        '/sys/fs/cgroup/services/worker/cpuset.cpus.effective' => '2-5',
    ];
    $probe = new SystemResourceProbe(
        static fn(string $path): ?string => $cgroup[$path] ?? null,
        hostCpuCount: 32,
        hostMemoryBytes: 2_147_483_648,
    );
    $resources = $probe->probe();
    expect($resources->effectiveCpuCount)->toBe(2)
        ->and($resources->effectiveMemoryBytes)->toBe(268_435_456);
});

it('does not probe membership traversal or an unverified mount root', function (): void {
    foreach ([
        ['0::/services/../other', '29 23 0:26 / /sys/fs/cgroup rw - cgroup2 cgroup rw'],
        ['0::/services/worker', '29 23 0:26 /services /sys/fs/cgroup rw - cgroup2 cgroup rw'],
    ] as [$membership, $mount]) {
        $paths = [];
        $probe = new SystemResourceProbe(
            static function (string $path) use (&$paths, $membership, $mount): ?string {
                $paths[] = $path;

                return match ($path) {
                    '/proc/self/cgroup' => $membership,
                    '/proc/self/mountinfo' => $mount,
                    '/sys/fs/cgroup/cpu.max' => '300000 100000',
                    default => null,
                };
            },
            hostCpuCount: 32,
        );
        expect($probe->probe()->effectiveCpuCount)->toBe(3);
        foreach ($paths as $path) {
            expect($path)->not->toContain('/sys/fs/cgroup/services/');
        }
    }
});

it('caps worker CPU capacity by process affinity as well as cgroup limits', function (): void {
    $files = [
        '/proc/self/status' => "Name:\tphp\nCpus_allowed_list:\t2,5-6\n",
        '/sys/fs/cgroup/cpu.max' => '800000 100000',
        '/sys/fs/cgroup/cpuset.cpus.effective' => '0-15',
    ];
    $probe = new SystemResourceProbe(
        static fn(string $path): ?string => $files[$path] ?? null,
        hostCpuCount: 32,
    );
    expect($probe->probe()->effectiveCpuCount)->toBe(3);
});

it('does not inflate capacity for malformed process affinity data', function (): void {
    $probe = new SystemResourceProbe(
        static fn(string $path): ?string => $path === '/proc/self/status' ? 'Cpus_allowed_list: 0-3,2-5' : null,
        hostCpuCount: 32,
    );
    expect($probe->probe()->effectiveCpuCount)->toBe(1);
});
