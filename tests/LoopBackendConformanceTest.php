<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\EventLoop;
use Infocyph\Runwire\Loop\Internal\LoopTiming;
use Infocyph\Runwire\Loop\Internal\ReadinessRegistration;
use Infocyph\Runwire\Loop\LoopFactory;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Metrics\DiagnosticsPolicy;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;


it('unregisters read/write watchers and deferred work exactly once on every backend', function (): void {
    $loops = [
        'portable select' => new SelectLoop(),
        'host reactor bridge' => new SwooleLoop(new BatchOSwooleReactor()),
    ];
    if (EventLoop::supported()) {
        $loops['native ext-event'] = new EventLoop();
    } else {
        expect(LoopFactory::native(new DiagnosticsPolicy()))->toBeInstanceOf(SelectLoop::class);
    }

    foreach ($loops as $name => $loop) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('Cannot allocate local watcher test sockets: ' . $name);
        }
        [$reader, $writer] = $pair;
        stream_set_blocking($reader, false);
        stream_set_blocking($writer, false);

        $called = 0;
        $read = $loop->onReadable($reader, static function () use (&$called): void {
            ++$called;
        });
        $write = $loop->onWritable($writer, static function () use (&$called): void {
            ++$called;
        });
        $deferred = $loop->defer(static function () use (&$called): void {
            ++$called;
        });
        expect($loop->cancel($read))->toBeTrue();
        expect($loop->cancel($read))->toBeFalse();
        expect($loop->cancel($write))->toBeTrue();
        expect($loop->cancel($write))->toBeFalse();
        expect($loop->cancel($deferred))->toBeTrue();
        expect($loop->cancel($deferred))->toBeFalse();
        expect($called)->toBe(0);
        $loop->run();
        expect($called)->toBe(0);
        fclose($reader);
        fclose($writer);
    }
});

it('dispatches one real socket read without a stale watcher on both native loop implementations', function (): void {
    $loops = [new SelectLoop()];
    if (EventLoop::supported()) {
        $loops[] = new EventLoop();
    }

    foreach ($loops as $loop) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('Cannot allocate real native loop socket pair.');
        }
        [$reader, $writer] = $pair;
        stream_set_blocking($reader, false);
        stream_set_blocking($writer, false);
        $seen = [];
        $loop->onReadable($reader, static function ($stream, int $watch) use ($loop, &$seen): void {
            $seen[] = fread($stream, 5);
            $loop->cancel($watch);
        });
        fwrite($writer, 'hello');
        $loop->run();
        expect($seen)->toBe(['hello']);
        fclose($reader);
        fclose($writer);
    }
});

it('rejects invalid or overflowing timer deadlines without retaining handles across backends', function (): void {
    $loops = [new SelectLoop(), new SwooleLoop(new BatchOSwooleReactor())];
    if (EventLoop::supported()) {
        $loops[] = new EventLoop();
    } else {
        expect(LoopFactory::native(new DiagnosticsPolicy()))->toBeInstanceOf(SelectLoop::class);
    }

    foreach ($loops as $loop) {
        $callback = static function (): void {};
        expect(fn() => $loop->delay(INF, $callback))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $loop->delay(-1.0, $callback))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $loop->repeat(0.0, $callback))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $loop->repeat(NAN, $callback))->toThrow(InvalidArgumentException::class);
        $overflow = $loop instanceof SwooleLoop ? (float) PHP_INT_MAX / 1_000.0 : (float) PHP_INT_MAX / 1_000_000_000.0;
        expect(fn() => $loop->delay($overflow, $callback))->toThrow(OverflowException::class)
            ->and(fn() => $loop->repeat($overflow, $callback))->toThrow(OverflowException::class)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
        $id = $loop->delay(1.0, $callback);
        expect($loop->cancel($id))->toBeTrue()->and($loop->diagnostics()->timersActive)->toBe(0);
    }
});

it('preserves positive sub-native-resolution repeating timers without immediate rearm', function (): void {
    $loops = [new SwooleLoop(new BatchOSwooleReactor())];
    if (EventLoop::supported()) {
        $loops[] = new EventLoop();
    } else {
        expect(LoopFactory::native(new DiagnosticsPolicy()))->toBeInstanceOf(SelectLoop::class);
    }

    foreach ($loops as $loop) {
        $calls = 0;
        $loop->repeat(0.0000000001, static function (int $id) use ($loop, &$calls): void {
            ++$calls;
            expect($loop->cancel($id))->toBeTrue();
        });
        $loop->run();
        expect($calls)->toBe(1)->and($loop->diagnostics()->timersActive)->toBe(0);
    }
});

it('does not touch native registrations for inactive handles or affect a replacement watcher', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loops = [new SelectLoop(), new SwooleLoop($reactor)];
    if (EventLoop::supported()) {
        $loops[] = new EventLoop();
    } else {
        expect(LoopFactory::native(new DiagnosticsPolicy()))->toBeInstanceOf(SelectLoop::class);
    }

    foreach ($loops as $loop) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        \PHPUnit\Framework\Assert::assertIsArray($pair);
        [$stream, $peer] = $pair;
        /** @var \ArrayObject<string, bool> $owner */
        $owner = new \ArrayObject(['called' => false]);
        $reference = \WeakReference::create($owner);
        $old = $loop->onReadable($stream, static function () use ($owner): void {
            $owner['called'] = true;
        });
        unset($owner);

        try {
            expect($loop->cancel($old))->toBeTrue();
            gc_collect_cycles();
            expect($reference->get())->toBeNull();
            $replacement = $loop->onReadable($stream, static function (): void {});
            $timer = $loop->delay(60.0, static function (): void {});
            $retiredTimer = $loop->delay(60.0, static function (): void {});
            expect($loop->cancel($retiredTimer))->toBeTrue();
            $reactor->rejectDeleteIn = 1;
            $reactor->rejectClearIn = 1;
            for ($index = 0; $index < 1_024; ++$index) {
                expect($loop->cancel($old))->toBeFalse()
                    ->and($loop->cancel($retiredTimer))->toBeFalse()
                    ->and($loop->cancel(PHP_INT_MAX))->toBeFalse();
            }
            expect($loop->diagnostics()->readWatchers)->toBe(1)
                ->and($loop->diagnostics()->timersActive)->toBe(1)
                ->and($reactor->rejectDeleteIn)->toBe(1)
                ->and($reactor->rejectClearIn)->toBe(1);
            $reactor->rejectDeleteIn = $reactor->rejectClearIn = 0;
            expect($loop->cancel($replacement))->toBeTrue()
                ->and($loop->cancel($timer))->toBeTrue()
                ->and($loop->diagnostics()->readWatchers)->toBe(0)
                ->and($loop->diagnostics()->timersActive)->toBe(0);
        } finally {
            $reactor->rejectDeleteIn = $reactor->rejectClearIn = 0;
            fclose($stream);
            fclose($peer);
        }
    }
});

it('preserves one monotonic logical handle namespace across reactor registration kinds', function (): void {
    $loops = [new SelectLoop(), new SwooleLoop(new BatchOSwooleReactor())];
    if (EventLoop::supported()) {
        $loops[] = new EventLoop();
    } else {
        expect(fn() => new EventLoop())->toThrow(RuntimeException::class, 'ext-event');
    }
    foreach ($loops as $loop) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        \PHPUnit\Framework\Assert::assertIsArray($pair);
        [$reader, $writer] = $pair;
        $callback = static function (): void {};
        try {
            $handles = [
                $loop->defer($callback),
                $loop->delay(1.0, $callback),
                $loop->repeat(1.0, $callback),
                $loop->onReadable($reader, $callback),
                $loop->onWritable($writer, $callback),
            ];
            expect($handles)->toBe([1, 2, 3, 4, 5]);
            foreach ($handles as $id) {
                expect($loop->cancel($id))->toBeTrue();
            }
            $next = $loop->defer($callback);
            expect($next)->toBe(6)->and($loop->cancel($next))->toBeTrue();
        } finally {
            fclose($reader);
            fclose($writer);
        }
    }
});

it('rejects logical handle overflow and invalid native thresholds before reuse', function (): void {
    $next = PHP_INT_MAX - 1;
    expect(ReadinessRegistration::nextHandle($next))->toBe(PHP_INT_MAX - 1)
        ->and($next)->toBe(PHP_INT_MAX);
    expect(static function () use (&$next): void {
        ReadinessRegistration::nextHandle($next);
    })->toThrow(OverflowException::class)
        ->and($next)->toBe(PHP_INT_MAX);
    expect(LoopTiming::overrunThreshold(0.05))->toBe(50_000_000)
        ->and(fn() => LoopTiming::overrunThreshold(0.0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => LoopTiming::overrunThreshold(INF))->toThrow(InvalidArgumentException::class)
        ->and(fn() => LoopTiming::overrunThreshold(60.1))->toThrow(InvalidArgumentException::class);
});

it('does not route a previously queued host readiness callback to a replacement watcher', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $seen = new \ArrayObject(['old' => 0, 'replacement' => 0]);

    try {
        $old = $loop->onReadable($stream, static function () use ($seen): void {
            ++$seen['old'];
        });
        $queued = $reactor->readableCallback($stream);
        \PHPUnit\Framework\Assert::assertInstanceOf(\Closure::class, $queued);
        expect($loop->cancel($old))->toBeTrue();

        $replacement = $loop->onReadable($stream, static function () use ($seen): void {
            ++$seen['replacement'];
        });
        $queued();
        expect($seen['old'])->toBe(0)
            ->and($seen['replacement'])->toBe(0);
        expect($reactor->fireReadable($stream))->toBeTrue()
            ->and($seen['replacement'])->toBe(1)
            ->and($loop->cancel($replacement))->toBeTrue()
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        fclose($stream);
        fclose($peer);
    }
});

it('retains one-shot cancellation semantics during delivery on supported native backends', function (): void {
    $loops = [new SelectLoop(), new SwooleLoop(new BatchOSwooleReactor())];
    if (EventLoop::supported()) {
        $loops[] = new EventLoop();
    } else {
        expect(fn() => new EventLoop())->toThrow(RuntimeException::class, 'ext-event');
    }
    foreach ($loops as $loop) {
        $calls = 0;
        $id = $loop->delay(0.001, static function (int $handle) use ($loop, &$calls): void {
            ++$calls;
            $loop->cancel($handle);
        });
        $loop->run();
        expect($calls)->toBe(1)
            ->and($loop->cancel($id))->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    }
});
