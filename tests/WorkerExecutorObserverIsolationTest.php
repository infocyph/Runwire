<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Supervisor\WorkerContext;
use RuntimeException;
use Throwable;

it('drains every owned executor even when one completion observer throws', function (): void {
    $loop = new SelectLoop();
    $worker = new WorkerContext('executor-shutdown', 0, 1, posix_getpid(), posix_getpid());
    $first = new ProcessExecutor($loop, 1, 3);
    $second = new ProcessExecutor($loop, 1, 3);
    $settled = 0;

    try {
        $worker->ownExecutor($first);
        $worker->ownExecutor($second);
        $first->submit('sleep', ['milliseconds' => 200], static function (): void {
            throw new RuntimeException('Application callback failure during shutdown.');
        });
        $first->submit('sleep', ['milliseconds' => 200], static function () use (&$settled): void {
            ++$settled;
        });
        $second->submit('sleep', ['milliseconds' => 200], static function () use (&$settled): void {
            ++$settled;
        });

        $worker->requestStop();
        $worker->close();
        expect($settled)->toBe(2)
            ->and($first->diagnostics()['workers'])->toBe(0)
            ->and($second->diagnostics()['workers'])->toBe(0)
            ->and($first->diagnostics()['queued'])->toBe(0)
            ->and($second->diagnostics()['queued'])->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $first->close();
        $second->close();
        $worker->close();
    }
});

it('retains worker-owned executors until rejected cleanup handles are retired', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $worker = new WorkerContext('executor-retry', 0, 1, posix_getpid(), posix_getpid());
    $executor = new ProcessExecutor($loop, 1, 1);
    $events = [];
    try {
        $worker->ownExecutor($executor);
        $executor->submit(
            'sleep',
            ['milliseconds' => 1],
            static function (mixed $value, ?Throwable $error) use (&$events): void {
                expect($value)->toBeNull()
                    ->and($error)->toBeInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class);
                $events[] = 'cancelled';
            },
            deadline: \Infocyph\Runwire\RequestDeadline::afterSeconds(60.0, hrtime(true)),
        );
        $reactor->rejectClearCount = 2;
        expect(fn() => $worker->requestStop())->toThrow(RuntimeException::class, 'Worker executor retirement remains unresolved')
            ->and($executor->retirementPending())->toBeTrue()
            ->and($events)->toBe(['cancelled'])
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $worker->close();
        $loop->run();
        expect($executor->retirementPending())->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($events)->toBe(['cancelled']);
    } finally {
        $reactor->rejectClearCount = 0;
        $worker->close();
        $executor->close();
    }
});
