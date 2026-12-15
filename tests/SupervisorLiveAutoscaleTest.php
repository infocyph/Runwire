<?php

declare(strict_types=1);

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Supervisor\AutoscalePolicy;
use Infocyph\Runwire\Supervisor\Supervisor;
use Infocyph\Runwire\Supervisor\WorkerGroup;

it('resizes real native worker slots after sustained windows and drains scaled-in children', function (): void {
    expect(function_exists('pcntl_fork'))->toBeTrue();

    $loop = new SelectLoop();
    $samples = 0;
    $supervisor = new Supervisor($loop);
    $supervisor->group(new WorkerGroup('adaptive-workers', 2, static function ($context): void {
        $context->ready();
        while (!$context->stopping()) {
            usleep(20_000);
        }
    }, automaticReady: false));
    $supervisor->autoscale(
        'adaptive-workers',
        new AutoscalePolicy(
            minWorkers: 1,
            maxWorkers: 2,
            scaleOutQueueDepth: 1,
            sampleSeconds: 1.0,
            cooldownSeconds: 1.0,
        ),
        static function () use (&$samples): array {
            ++$samples;

            return [
                'cpuRatio' => $samples <= 4 ? 0.01 : 0.9,
                'queued' => $samples <= 4 ? 0 : 2,
                'successfulRps' => $samples <= 4 ? 0.0 : 10.0,
                'p99Milliseconds' => 1.0,
            ];
        },
    );

    $observedCounts = [];
    $overlappingSlots = 0;
    $loop->repeat(0.15, static function () use ($supervisor, &$observedCounts, &$overlappingSlots): void {
        $status = $supervisor->status();
        $observedCounts[] = count(array_filter($status->workers, static fn($worker): bool => $worker->current));
        $slots = [];
        foreach ($status->workers as $worker) {
            if (isset($slots[$worker->slot])) {
                ++$overlappingSlots;
            }
            $slots[$worker->slot] = true;
        }
    });
    $loop->delay(10.5, static fn() => $supervisor->stop());
    $supervisor->run();

    expect($samples)->toBeGreaterThanOrEqual(7)
        ->and($observedCounts)->toContain(1)
        ->and($observedCounts)->toContain(2)
        ->and($overlappingSlots)->toBe(0)
        ->and($supervisor->status()->workers)->toBe([]);
});

it('does not resize when a metrics sampler initiates supervisor shutdown', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $spawns = new ArrayObject();
    $supervisor->group(WorkerGroup::callbacks(
        'stop-from-sampler', 1,
        static function ($context): void { while (!$context->stopping()) { usleep(1_000); } },
        shutdownTimeoutSeconds: 0.1,
    ));
    $supervisor->onEvent(static function (\Infocyph\Runwire\Supervisor\SupervisorEvent $event) use ($spawns): void {
        if ($event->type === \Infocyph\Runwire\Supervisor\Enum\SupervisorEventType::WORKER_SPAWNED) {
            $spawns->append($event->pid);
        }
    });
    $supervisor->autoscale('stop-from-sampler', new AutoscalePolicy(
        minWorkers: 1, maxWorkers: 3, sampleSeconds: 1.0, workerOverride: 3,
    ), static function () use ($supervisor): array {
        $supervisor->stop();

        return ['cpuRatio' => 0.9, 'queued' => 100, 'successfulRps' => 1.0, 'p99Milliseconds' => 300.0];
    });
    $safety = $loop->delay(4.0, static fn() => $supervisor->stop(true));
    try {
        $supervisor->run();
        expect($spawns->count())->toBe(1)
            ->and($supervisor->status()->workers)->toBe([]);
    } finally {
        $loop->cancel($safety);
    }
    expect($loop->diagnostics()->timersActive)->toBe(0);
});
