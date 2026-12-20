<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Supervisor\AutoscalePolicy;
use Infocyph\Runwire\Supervisor\Internal\AutoscaleWindowController;
use InvalidArgumentException;
use RuntimeException;

it('requires sustained pressure and prevents scale-in until cooldown and stable idle windows', function (): void {
    $gate = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 2, maxWorkers: 6, sampleSeconds: 10, cooldownSeconds: 30, maxStepPerWindow: 2,
    ));
    expect($gate->observe(4, 0.9, 40, 300, 500, 100))->toBe(4)
        ->and($gate->pendingWindows())->toBe(1)
        ->and($gate->observe(4, 0.9, 40, 300, 500, 110))->toBe(6)
        ->and($gate->lastChangeAt())->toBe(110.0)
        ->and($gate->observe(6, 0.1, 0, 0, 0, 120))->toBe(6)
        ->and($gate->observe(6, 0.1, 0, 0, 0, 140))->toBe(6)
        ->and($gate->pendingWindows())->toBe(1)
        ->and($gate->observe(6, 0.1, 0, 0, 0, 150))->toBe(4);
});

it('rejects non-monotonic samples and resets voting when the pressure direction changes', function (): void {
    $gate = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 2, maxWorkers: 6, sampleSeconds: 10, cooldownSeconds: 30,
    ));
    expect($gate->observe(4, 0.85, 20, 200, 400, 10))->toBe(4)
        ->and($gate->observe(4, 0.85, 20, 200, 400, 11))->toBe(4)
        ->and($gate->pendingWindows())->toBe(1)
        ->and($gate->observe(4, 0.1, 0, 0, 0, 20))->toBe(4)
        ->and($gate->observe(4, 0.85, 20, 200, 400, 30))->toBe(4)
        ->and($gate->pendingWindows())->toBe(1)
        ->and(fn() => $gate->observe(4, 0.85, 20, 200, 400, 30))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $gate->observe(4, 0.85, 20, 200, 400, NAN))->toThrow(InvalidArgumentException::class);
});

it('enforces fixed worker override and safe minimum/maximum correction without pressure votes', function (): void {
    $fixed = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 2, maxWorkers: 8, workerOverride: 3,
    ));
    expect($fixed->observe(7, 0.99, 100, 500, 800, 10))->toBe(3);
    $bounded = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 2, maxWorkers: 6, maxStepPerWindow: 2,
    ));
    expect($bounded->observe(1, 0.5, 0, 2, 20, 10))->toBe(2)
        ->and($bounded->observe(7, 0.5, 0, 2, 20, 20))->toBe(6);
});

it('does not oscillate during 240 alternating overload and idle windows', function (): void {
    $gate = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 2, maxWorkers: 8, sampleSeconds: 10, cooldownSeconds: 30,
    ), consecutiveWindows: 3);
    $workers = 4;
    for ($n = 1; $n <= 240; ++$n) {
        $high = $n % 2 === 0;
        $workers = $gate->observe(
            $workers, $high ? 0.9 : 0.1, $high ? 20 : 0,
            $high ? 100 : 0, $high ? 300 : 0, (float) ($n * 10),
        );
        expect($workers)->toBe(4)
            ->and($gate->pendingWindows())->toBeLessThanOrEqual(1);
    }
    expect(fn() => new AutoscaleWindowController(new AutoscalePolicy(), consecutiveWindows: 1))
        ->toThrow(InvalidArgumentException::class);
});

it('invalidates partial pressure votes when one metrics window is missing or malformed', function (): void {
    $controller = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 1, maxWorkers: 3, scaleOutQueueDepth: 1,
        sampleSeconds: 1.0, cooldownSeconds: 1.0,
    ));
    expect($controller->observe(1, 0.9, 2, 10.0, 300.0, 1.0))->toBe(1)
        ->and($controller->pendingWindows())->toBe(1);
    $controller->invalidateSample();
    expect($controller->pendingWindows())->toBe(0)
        ->and($controller->observe(1, 0.9, 2, 10.0, 300.0, 2.0))->toBe(1)
        ->and($controller->pendingWindows())->toBe(1)
        ->and($controller->observe(1, 0.9, 2, 10.0, 300.0, 3.0))->toBe(2);
});

it('requires fresh sustained autoscale evidence after a missed sampling window', function (): void {
    $gate = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 1, maxWorkers: 4, sampleSeconds: 10, cooldownSeconds: 30,
    ));
    expect($gate->observe(2, 0.9, 20, 100, 300, 10))->toBe(2)
        ->and($gate->pendingWindows())->toBe(1)
        ->and($gate->observe(2, 0.9, 20, 100, 300, 30))->toBe(2)
        ->and($gate->pendingWindows())->toBe(1)
        ->and($gate->observe(2, 0.9, 20, 100, 300, 40))->toBe(3);
});

it('starts one autoscale observation timer per configured group across repeated starts', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $autoscaler = new \Infocyph\Runwire\Supervisor\Internal\SupervisorAutoscaler(
        $loop,
        static fn(): bool => false,
        static fn(string $name): \Infocyph\Runwire\Supervisor\WorkerGroup => new \Infocyph\Runwire\Supervisor\WorkerGroup($name, 1, static function (): void {}),
        static function (): void {},
        static fn(): bool => false,
        static function (): void {},
        static function (): void {},
        static fn(): float => 0.0,
    );
    $autoscaler->configure('group', new AutoscalePolicy(), static fn(): array => [
        'cpuRatio' => 0.5,
        'queued' => 0,
        'successfulRps' => 1.0,
        'p99Milliseconds' => 1.0,
    ]);
    try {
        $autoscaler->start();
        $autoscaler->start();
        expect($loop->diagnostics()->timersActive)->toBe(1);
    } finally {
        $autoscaler->stop();
    }
    expect($loop->diagnostics()->timersActive)->toBe(0);
});

it('rearms a complete observation interval after the preceding sample', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $now = 1.25;
    $group = new \Infocyph\Runwire\Supervisor\WorkerGroup('group', 2, static function (): void {});
    $autoscaler = new \Infocyph\Runwire\Supervisor\Internal\SupervisorAutoscaler(
        $loop,
        static fn(): bool => false,
        static function () use (&$group): \Infocyph\Runwire\Supervisor\WorkerGroup { return $group; },
        static function (\Infocyph\Runwire\Supervisor\WorkerGroup $next) use (&$group): void { $group = $next; },
        static fn(): bool => false,
        static function (): void {},
        static function (): void {},
        static function () use (&$now): float { return $now; },
    );
    $timerCounts = [];
    $autoscaler->configure(
        'group',
        new AutoscalePolicy(minWorkers: 1, maxWorkers: 2, sampleSeconds: 1.0),
        static function () use ($loop, &$timerCounts): array {
            $timerCounts[] = $loop->diagnostics()->timersActive;

            return ['cpuRatio' => 0.0, 'queued' => 0, 'successfulRps' => 0.0, 'p99Milliseconds' => 0.0];
        },
    );

    $autoscaler->start();
    try {
        expect($reactor->fireNextTimer())->toBeTrue()
            ->and($group->count)->toBe(2)
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $now = 2.25;
        expect($reactor->fireNextTimer())->toBeTrue()
            ->and($timerCounts)->toBe([0, 0])
            ->and($group->count)->toBe(1)
            ->and($loop->diagnostics()->timersActive)->toBe(1);
    } finally {
        $autoscaler->stop();
    }
    expect($reactor->fireNextTimer())->toBeFalse();
});

it('does not carry autoscale pressure votes across blocked transitions or timer restarts', function (bool $restart): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $blocked = false;
    $now = 10.0;
    $group = new \Infocyph\Runwire\Supervisor\WorkerGroup('group', 2, static function (): void {});
    $autoscaler = new \Infocyph\Runwire\Supervisor\Internal\SupervisorAutoscaler(
        $loop,
        static function () use (&$blocked): bool { return $blocked; },
        static function (string $name) use (&$group): \Infocyph\Runwire\Supervisor\WorkerGroup {
            expect($name)->toBe($group->name);

            return $group;
        },
        static function (\Infocyph\Runwire\Supervisor\WorkerGroup $next) use (&$group): void { $group = $next; },
        static fn(): bool => false,
        static function (): void {},
        static function (): void {},
        static function () use (&$now): float { return $now; },
    );
    $autoscaler->configure('group', new AutoscalePolicy(minWorkers: 1, maxWorkers: 4, sampleSeconds: 10), static fn(): array => [
        'cpuRatio' => 0.9,
        'queued' => 20,
        'successfulRps' => 100.0,
        'p99Milliseconds' => 300.0,
    ]);
    $sample = new \ReflectionMethod($autoscaler, 'sample');
    $autoscaler->start();
    try {
        $sample->invoke($autoscaler, 'group');
        if ($restart) {
            $autoscaler->stop();
            $autoscaler->start();
        } else {
            $blocked = true;
            $now = 15.0;
            $sample->invoke($autoscaler, 'group');
            $blocked = false;
        }
        $now = 20.0;
        $sample->invoke($autoscaler, 'group');
        expect($group->count)->toBe(2);
        $now = 30.0;
        $sample->invoke($autoscaler, 'group');
        expect($group->count)->toBe(3);
    } finally {
        $autoscaler->stop();
    }
})->with([false, true]);

it('bounds memory-aware expansion and does not fall back to CPU-only scaling after opt-in', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $now = 10.0;
    $group = new \Infocyph\Runwire\Supervisor\WorkerGroup('group', 2, static function (): void {});
    $metrics = ['cpuRatio' => 0.9, 'queued' => 20, 'successfulRps' => 100.0, 'p99Milliseconds' => 300.0];
    $memory = ['memoryHeadroomBytes' => 150, 'workerMemoryBytes' => 100];
    $spawned = [];
    $retired = [];
    $autoscaler = new \Infocyph\Runwire\Supervisor\Internal\SupervisorAutoscaler(
        $loop,
        static fn(): bool => false,
        static function () use (&$group): \Infocyph\Runwire\Supervisor\WorkerGroup { return $group; },
        static function (\Infocyph\Runwire\Supervisor\WorkerGroup $next) use (&$group): void { $group = $next; },
        static fn(): bool => false,
        static function (\Infocyph\Runwire\Supervisor\WorkerGroup $next, int $slot) use (&$spawned): void {
            $spawned[] = [$next->count, $slot];
        },
        static function (string $name, int $slot) use (&$retired): void { $retired[] = [$name, $slot]; },
        static function () use (&$now): float { return $now; },
    );
    $observe = /**
     * @return array{cpuRatio: float, queued: int, successfulRps: float, p99Milliseconds: float, memoryHeadroomBytes?: int|null, workerMemoryBytes?: int|null}
     */
    static function () use ($metrics, &$memory): array {
        return $metrics + $memory;
    };
    $autoscaler->configure('group', new AutoscalePolicy(
        minWorkers: 1, maxWorkers: 8, sampleSeconds: 10, cooldownSeconds: 10, maxStepPerWindow: 3,
    ), $observe);
    $sample = new \ReflectionMethod($autoscaler, 'sample');

    $sample->invoke($autoscaler, 'group');
    $now = 20.0;
    $sample->invoke($autoscaler, 'group');
    expect($group->count)->toBe(3)->and($spawned)->toBe([[3, 2]]);

    $memory = [];
    foreach ([30.0, 40.0, 50.0] as $now) {
        $sample->invoke($autoscaler, 'group');
    }
    expect($group->count)->toBe(3)->and($spawned)->toHaveCount(1);

    $memory = ['memoryHeadroomBytes' => null, 'workerMemoryBytes' => 100];
    $now = 60.0;
    $sample->invoke($autoscaler, 'group');
    $memory = ['memoryHeadroomBytes' => 0, 'workerMemoryBytes' => 100];
    foreach ([70.0, 80.0] as $now) {
        $sample->invoke($autoscaler, 'group');
    }
    expect($group->count)->toBe(3)->and($spawned)->toHaveCount(1)->and($retired)->toBe([]);
});

it('does not lose memory opt-in when the first observation has invalid base telemetry', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $now = 10.0;
    $group = new \Infocyph\Runwire\Supervisor\WorkerGroup('group', 2, static function (): void {});
    $metrics = ['cpuRatio' => NAN, 'queued' => 20, 'successfulRps' => 100.0, 'p99Milliseconds' => 300.0];
    $memory = ['memoryHeadroomBytes' => 150, 'workerMemoryBytes' => 100];
    $autoscaler = new \Infocyph\Runwire\Supervisor\Internal\SupervisorAutoscaler(
        $loop,
        static fn(): bool => false,
        static function () use (&$group): \Infocyph\Runwire\Supervisor\WorkerGroup { return $group; },
        static function (\Infocyph\Runwire\Supervisor\WorkerGroup $next) use (&$group): void { $group = $next; },
        static fn(): bool => false,
        static function (): void {},
        static function (): void {},
        static function () use (&$now): float { return $now; },
    );
    $observe = /**
     * @return array{cpuRatio: float, queued: int, successfulRps: float, p99Milliseconds: float, memoryHeadroomBytes?: int|null, workerMemoryBytes?: int|null}
     */
    static function () use (&$metrics, &$memory): array {
        return $metrics + $memory;
    };
    $autoscaler->configure('group', new AutoscalePolicy(
        minWorkers: 1, maxWorkers: 8, sampleSeconds: 10, cooldownSeconds: 10,
    ), $observe);
    $sample = new \ReflectionMethod($autoscaler, 'sample');
    $sample->invoke($autoscaler, 'group');
    $metrics['cpuRatio'] = 0.9;
    $memory = [];
    foreach ([20.0, 30.0, 40.0] as $now) {
        $sample->invoke($autoscaler, 'group');
    }
    expect($group->count)->toBe(2);
});

it('does not spend cooldown or retain expansion votes when memory admission denies scaling', function (): void {
    $gate = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 1, maxWorkers: 8, sampleSeconds: 10, cooldownSeconds: 60, maxStepPerWindow: 3,
    ));
    expect($gate->observeWithinCapacity(2, 0.9, 20, 100, 300, 10, 2))->toBe(2)
        ->and($gate->observeWithinCapacity(2, 0.9, 20, 100, 300, 20, 2))->toBe(2)
        ->and($gate->lastChangeAt())->toBeNull()
        ->and($gate->pendingWindows())->toBe(0)
        ->and($gate->observeWithinCapacity(2, 0.9, 20, 100, 300, 30, 3))->toBe(2)
        ->and($gate->observeWithinCapacity(2, 0.9, 20, 100, 300, 40, 3))->toBe(3)
        ->and($gate->lastChangeAt())->toBe(40.0)
        ->and($gate->observeWithinCapacity(3, 0.9, 20, 100, 300, 50, 8))->toBe(3);
});

it('applies memory admission to fixed overrides without introducing forced scale-in', function (): void {
    $gate = new AutoscaleWindowController(new AutoscalePolicy(
        minWorkers: 2, maxWorkers: 8, workerOverride: 4,
    ));
    expect($gate->observeWithinCapacity(2, 0.9, 20, 100, 300, 10, 2))->toBe(2)
        ->and($gate->lastChangeAt())->toBeNull()
        ->and($gate->observeWithinCapacity(2, 0.9, 20, 100, 300, 20, 3))->toBe(3)
        ->and($gate->lastChangeAt())->toBe(20.0)
        ->and($gate->observeWithinCapacity(5, 0.1, 0, 0, 0, 30, 5))->toBe(4);
});

it('shares outstanding expansion costs across opted-in groups until authoritative settlement', function (): void {
    $admission = new \Infocyph\Runwire\Supervisor\Internal\AutoscaleMemoryAdmission();
    /** @var array<string, true> $settled */
    $settled = [];
    $admission->bind(static function (string $group, int $slot) use (&$settled): bool {
        return isset($settled[$group . ':' . $slot]);
    });
    $metrics = ['memoryHeadroomBytes' => 200, 'workerMemoryBytes' => 100];
    expect($admission->capacity($metrics, 1, true))->toBe(['limit' => 3, 'workerBytes' => 100]);
    $admission->reserve('alpha', 1, 3, 100);
    expect($admission->capacity($metrics, 1, true))->toBe(['limit' => 1, 'workerBytes' => 100])
        ->and($admission->capacity([], 1, false))->toBe(['limit' => 1_024, 'workerBytes' => 0]);
    $admission->reconcile();
    expect($admission->capacity($metrics, 1, true))->toBe(['limit' => 1, 'workerBytes' => 100]);
    $settled['alpha:1'] = true;
    $admission->reconcile();
    expect($admission->capacity($metrics, 1, true))->toBe(['limit' => 2, 'workerBytes' => 100]);
    $admission->reserve('beta', 1, 2, 100);
    expect($admission->capacity($metrics, 1, true))->toBe(['limit' => 1, 'workerBytes' => 100]);
    $settled['alpha:2'] = true;
    $settled['beta:1'] = true;
    $admission->reconcile();
    expect($admission->capacity($metrics, 1, true))->toBe(['limit' => 3, 'workerBytes' => 100]);
});

it('retains memory reservations through startup replacement and drain until slot ownership settles', function (): void {
    $group = new \Infocyph\Runwire\Supervisor\WorkerGroup('group', 2, static function (): void {});
    $record = new \Infocyph\Runwire\Supervisor\Internal\ChildRecord($group, 1, 10, 1, 0, 0, null, 0, 0);
    $other = new \Infocyph\Runwire\Supervisor\Internal\ChildRecord($group, 1, 11, 2, 0, 0, null, 0, 0);
    $groups = ['group' => $group];
    $settled = \Infocyph\Runwire\Supervisor\Internal\ChildSet::memoryReservationSettled(...);
    expect($settled('group', 1, $groups, []))->toBeFalse()
        ->and($settled('group', 1, $groups, [10 => $record]))->toBeFalse();
    $record->state = \Infocyph\Runwire\Supervisor\Enum\WorkerState::READY;
    expect($settled('group', 1, $groups, [10 => $record]))->toBeTrue()
        ->and($settled('group', 1, $groups, [10 => $record, 11 => $other]))->toBeFalse();
    $record->expectedStop = true;
    $groups['group'] = $group->withCount(1);
    expect($settled('group', 1, $groups, [10 => $record]))->toBeFalse()
        ->and($settled('group', 1, $groups, []))->toBeTrue();
});

it('rolls back partial autoscale timer admission and retries independent cancellation failures', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $autoscaler = new \Infocyph\Runwire\Supervisor\Internal\SupervisorAutoscaler(
        $loop,
        static fn(): bool => false,
        static fn(string $name): \Infocyph\Runwire\Supervisor\WorkerGroup => new \Infocyph\Runwire\Supervisor\WorkerGroup($name, 1, static function (): void {}),
        static function (): void {},
        static fn(): bool => false,
        static function (): void {},
        static function (): void {},
        static fn(): float => 0.0,
    );
    $metrics = static fn(): array => ['cpuRatio' => 0.5, 'queued' => 0, 'successfulRps' => 1.0, 'p99Milliseconds' => 1.0];
    $autoscaler->configure('alpha', new AutoscalePolicy(), $metrics);
    $autoscaler->configure('beta', new AutoscalePolicy(), $metrics);
    try {
        $reactor->rejectAfterIn = 2;
        expect(fn() => $autoscaler->start())->toThrow(RuntimeException::class, 'Injected host timer rejection.')
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        $autoscaler->start();
        expect($loop->diagnostics()->timersActive)->toBe(2);
        $reactor->rejectClearIn = 1;
        expect(fn() => $autoscaler->stop())->toThrow(RuntimeException::class, 'failed to clear')
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $autoscaler->start();
        expect($loop->diagnostics()->timersActive)->toBe(2);
    } finally {
        $autoscaler->stop();
    }
    expect($loop->diagnostics()->timersActive)->toBe(0);
});
