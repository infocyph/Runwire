<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use LogicException;


it('drives Runwire Fibers through a host-owned Swoole reactor bridge', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $runtime = new CoroutineRuntime($loop);
    $events = [];

    $result = $runtime->run(function (CoroutineScope $scope) use (&$events): int {
        $task = $scope->spawn(function () use ($scope, &$events): int {
            $events[] = 'child:start';
            $scope->yieldNow();
            $events[] = 'child:end';

            return 42;
        });
        $scope->sleep(0.001);
        $events[] = 'root:awake';

        return $task->await();
    });

    expect($result)->toBe(42)
        ->and($events)->toBe(['child:start', 'child:end', 'root:awake'])
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('refuses to drive the Swoole bridge without an active host coroutine', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor(-1));
    $loop->defer(static function (): void {});

    expect(static fn() => $loop->run())
        ->toThrow(LogicException::class, 'requires an active Swoole/OpenSwoole host coroutine');
});

it('accepts a stop request during suspended host coroutine execution', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor());
    $events = [];

    $loop->defer(function () use ($loop, &$events): void {
        $events[] = 'stop';
        $loop->stop();
    });
    $loop->run();

    expect($events)->toBe(['stop'])
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('rolls back rejected host defer registration and can schedule again', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $reactor->rejectNextDefer = true;
    $called = false;
    $callback = static function () use (&$called): void {
        $called = true;
    };

    expect(fn () => $loop->defer($callback))->toThrow(\RuntimeException::class, 'Injected host defer rejection.')
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0)
        ->and($called)->toBeFalse();
    $loop->defer($callback);
    $loop->run();
    expect($called)->toBeTrue()
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('reports observed host timer lateness and callback overruns without extra host registrations', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $loop->delay(0.001, static function (): void {
        usleep(60_000);
    });
    usleep(20_000);
    expect($reactor->fireNextTimer())->toBeTrue();
    $sample = $loop->diagnostics();
    expect($sample->maxLagNanoseconds)->toBeGreaterThanOrEqual(10_000_000)
        ->and($sample->lastTickNanoseconds)->toBeGreaterThanOrEqual(50_000_000)
        ->and($sample->maxTickNanoseconds)->toBeGreaterThanOrEqual(50_000_000)
        ->and($sample->callbackOverrunsTotal)->toBe(1)
        ->and($sample->timersActive)->toBe(0)
        ->and($sample->deferredBacklog)->toBe(0);
});

it('schedules a host idle wakeup only when the bridge becomes idle or explicitly stops', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $calls = 0;
    $loop->run();
    expect($reactor->deferCalls)->toBe(0);

    for ($index = 0; $index < 4; ++$index) {
        $loop->delay(1.0, static function () use (&$calls): void {
            ++$calls;
        });
    }
    $loop->run();
    expect($calls)->toBe(4)
        ->and($reactor->deferCalls)->toBe(1)
        ->and($loop->diagnostics()->timersActive)->toBe(0);

    $loop->delay(1.0, $loop->stop(...));
    $pending = $loop->delay(2.0, static function (): void {});
    $loop->run();
    expect($reactor->deferCalls)->toBe(2)
        ->and($loop->diagnostics()->timersActive)->toBe(1)
        ->and($loop->cancel($pending))->toBeTrue()
        ->and($reactor->deferCalls)->toBe(2);
});

it('revokes a failed repeating host callback even when native timer retirement is rejected', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $marker = new \stdClass();
    $reference = \WeakReference::create($marker);
    $calls = 0;
    $handle = $loop->repeat(1.0, static function () use ($marker, &$calls): void {
        ++$calls;
        $marker->called = true;

        throw new \RuntimeException('Host callback failed.');
    });
    unset($marker);
    $reactor->rejectClearCount = 1;
    expect($reactor->fireNextTimer(...))->toThrow(\RuntimeException::class, 'Host callback failed.')
        ->and($loop->diagnostics()->timersActive)->toBe(1)
        ->and($reference->get())->toBeNull();
    expect($reactor->fireNextTimer())->toBeTrue()
        ->and($calls)->toBe(1)
        ->and($loop->cancel($handle))->toBeTrue()
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});
