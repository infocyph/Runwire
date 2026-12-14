<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Runtime\ProcessTreeMemoryProbe;
use InvalidArgumentException;

/** Build a Linux stat fixture, including a command name with closing parentheses. */
function memoryTreeStat(int $pid, int $parent, string $start = '100'): string
{
    return $pid . ' (php ) worker) S ' . $parent . ' ' . str_repeat('0 ', 17) . $start . ' 0';
}

/** @return array<string, string> */
function memoryTreeFiles(): array
{
    return [
        '/proc/10/stat' => memoryTreeStat(10, 1),
        '/proc/10/status' => "Name:\tphp\nVmRSS:\t100 kB\n",
        '/proc/10/smaps_rollup' => "Pss_Anon: 999 kB\nPss: 60 kB\n",
        '/proc/10/task/10/children' => '11 12',
        '/proc/11/stat' => memoryTreeStat(11, 10, '101'),
        '/proc/11/status' => 'VmRSS: 200 kB',
        '/proc/11/smaps_rollup' => 'Pss: 100 kB',
        '/proc/11/task/11/children' => '13',
        '/proc/12/stat' => memoryTreeStat(12, 10, '102'),
        '/proc/12/status' => 'VmRSS: 300 kB',
        '/proc/12/smaps_rollup' => 'Pss: 150 kB',
        '/proc/12/task/12/children' => '',
        '/proc/13/stat' => memoryTreeStat(13, 11, '103'),
        '/proc/13/status' => 'VmRSS: 400 kB',
        '/proc/13/smaps_rollup' => 'Pss: 200 kB',
        '/proc/13/task/13/children' => '',
    ];
}

it('sums visible descendants with distinct RSS and proportional memory fields', function (): void {
    $files = memoryTreeFiles();
    $probe = new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->sample(10))->toBe(['processCount' => 4, 'rssBytes' => 1_024_000, 'pssBytes' => 522_240]);
});

it('preserves RSS when proportional memory is unavailable and avoids smaps in RSS-only mode', function (): void {
    $files = memoryTreeFiles();
    unset($files['/proc/11/smaps_rollup']);
    $probe = new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null);
    $expected = ['processCount' => 4, 'rssBytes' => 1_024_000, 'pssBytes' => null];
    expect($probe->sample(10))->toBe($expected);

    $rssOnly = new ProcessTreeMemoryProbe(static function (string $path) use ($files): ?string {
        expect($path)->not->toContain('smaps_rollup');

        return $files[$path] ?? null;
    });
    expect($rssOnly->sample(10, includePss: false))->toBe($expected);
});

it('rejects incomplete or excessive process trees instead of returning partial RSS', function (string $path, ?string $value): void {
    $files = memoryTreeFiles();
    if ($value === null) {
        unset($files[$path]);
    } else {
        $files[$path] = $value;
    }
    $probe = new ProcessTreeMemoryProbe(static fn(string $file): ?string => $files[$file] ?? null);
    expect($probe->sample(10))->toBeNull();
})->with([
    ['/proc/11/status', null],
    ['/proc/12/status', 'VmRSS: 99999999999999999999999 kB'],
    ['/proc/13/status', 'VmRSS: -1 kB'],
    ['/proc/10/task/10/children', '11 11'],
    ['/proc/13/task/13/children', '10'],
    ['/proc/11/task/11/children', null],
    ['/proc/11/stat', memoryTreeStat(11, 99)],
    ['/proc/11/stat', memoryTreeStat(99, 10)],
]);

it('enforces a total process observation budget including the root', function (): void {
    $files = memoryTreeFiles();
    $read = static fn(string $path): ?string => $files[$path] ?? null;
    expect((new ProcessTreeMemoryProbe($read, 3))->sample(10))->toBeNull()
        ->and((new ProcessTreeMemoryProbe($read, 4))->sample(10))->not->toBeNull()
        ->and(fn() => new ProcessTreeMemoryProbe($read, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => (new ProcessTreeMemoryProbe($read))->sample(0))->toThrow(InvalidArgumentException::class);
});

it('rejects PID reuse at the end of a process-tree sample', function (): void {
    $files = memoryTreeFiles();
    $reads = 0;
    $probe = new ProcessTreeMemoryProbe(static function (string $path) use ($files, &$reads): ?string {
        if ($path === '/proc/10/stat' && ++$reads === 3) {
            return memoryTreeStat(10, 1, '999');
        }

        return $files[$path] ?? null;
    });
    expect($probe->sample(10))->toBeNull();
});

it('rejects overflowing RSS totals but keeps valid RSS when only PSS overflows', function (): void {
    $files = memoryTreeFiles();
    $large = (string) intdiv(PHP_INT_MAX, 1_024) . ' kB';
    $files['/proc/10/status'] = 'VmRSS: ' . $large;
    $probe = new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->sample(10))->toBeNull();

    $files = memoryTreeFiles();
    $files['/proc/10/smaps_rollup'] = 'Pss: ' . $large;
    $probe = new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->sample(10))->toBe(['processCount' => 4, 'rssBytes' => 1_024_000, 'pssBytes' => null]);
});

it('attributes descendant memory to its direct child subtree in a single observation', function (): void {
    $files = memoryTreeFiles();
    $probe = new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->sampleBreakdown(10, includePss: true))->toBe([
        'total' => ['processCount' => 4, 'rssBytes' => 1_024_000, 'pssBytes' => 522_240],
        'children' => [
            11 => ['processCount' => 2, 'rssBytes' => 614_400, 'pssBytes' => 307_200],
            12 => ['processCount' => 1, 'rssBytes' => 307_200, 'pssBytes' => 153_600],
        ],
    ]);
    unset($files['/proc/13/smaps_rollup']);
    $incomplete = new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($incomplete->sampleBreakdown(10, includePss: true))->toBe([
        'total' => ['processCount' => 4, 'rssBytes' => 1_024_000, 'pssBytes' => null],
        'children' => [
            11 => ['processCount' => 2, 'rssBytes' => 614_400, 'pssBytes' => null],
            12 => ['processCount' => 1, 'rssBytes' => 307_200, 'pssBytes' => 153_600],
        ],
    ]);
    expect((new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null, 3))->sampleBreakdown(10))->toBeNull();
});

it('keeps a root-only breakdown empty and rejects incomplete descendant attribution', function (): void {
    $files = memoryTreeFiles();
    $files['/proc/10/task/10/children'] = '';
    $probe = new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($probe->sampleBreakdown(10))->toBe([
        'total' => ['processCount' => 1, 'rssBytes' => 102_400, 'pssBytes' => null],
        'children' => [],
    ]);

    $files = memoryTreeFiles();
    unset($files['/proc/13/status']);
    $incomplete = new ProcessTreeMemoryProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($incomplete->sampleBreakdown(10))->toBeNull();
});
