<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\Internal\LoopTiming;
use Infocyph\Runwire\Loop\Internal\SelectPoll;
use Infocyph\Runwire\Loop\SelectLoop;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;
use stdClass;
use WeakReference;

it('runs deferred callbacks in registration order without consuming newly deferred work in the same batch', function (): void {
    $loop = new SelectLoop();
    $events = [];

    $loop->defer(function () use ($loop, &$events): void {
        $events[] = 'first';
        $loop->defer(function () use (&$events): void {
            $events[] = 'third';
        });
    });
    $loop->defer(function () use (&$events): void {
        $events[] = 'second';
    });

    $loop->run();

    expect($events)->toBe(['first', 'second', 'third']);
});

it('bounds a large deferred queue to the current tick without admitting callbacks scheduled during dispatch', function (): void {
    $loop = new SelectLoop();
    $seen = [];

    for ($i = 0; $i < 600; ++$i) {
        $loop->defer(static function () use ($loop, &$seen, $i): void {
            $seen[] = $i;
            if ($i === 0) {
                $loop->defer(static function () use (&$seen): void {
                    $seen[] = 600;
                });
            }
        });
    }

    $loop->tick();
    expect($seen)->toBe(range(0, 255))
        ->and($loop->diagnostics()->deferredBacklog)->toBe(345);

    $loop->tick();
    expect($seen)->toBe(range(0, 511))
        ->and($loop->diagnostics()->deferredBacklog)->toBe(89);

    $loop->tick();
    expect($seen)->toBe([...range(0, 599), 600])
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('skips a deferred callback cancelled by a prior callback within the same tick', function (): void {
    $loop = new SelectLoop();
    $seen = [];
    /** @var \ArrayObject<string,?int> $cancelled */
    $cancelled = new \ArrayObject(['id' => null]);

    $loop->defer(function () use ($loop, $cancelled, &$seen): void {
        $seen[] = 'first';
        $watcherId = $cancelled['id'];
        if (!is_int($watcherId)) {
            throw new \RuntimeException('Deferred cancellation watcher has not been registered.');
        }
        expect($loop->cancel($watcherId))->toBeTrue();
    });
    $loop->defer(static function () use (&$seen): void {
        $seen[] = 'second';
    });
    $cancelled['id'] = $loop->defer(static function () use (&$seen): void {
        $seen[] = 'cancelled';
    });

    $loop->run();
    expect($seen)->toBe(['first', 'second'])
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('stops immediately after a deferred callback without running due timers in the same tick', function (): void {
    $loop = new SelectLoop();
    $events = [];
    $timer = $loop->delay(0.0, function () use (&$events): void {
        $events[] = 'timer';
    });
    $loop->defer(function () use ($loop, &$events): void {
        $events[] = 'deferred';
        $loop->stop();
    });

    $loop->run();

    expect($events)->toBe(['deferred'])
        ->and($loop->cancel($timer))->toBeTrue();
});

it('preserves due timers that remain after an earlier callback stops the loop', function (): void {
    $loop = new SelectLoop();
    $events = [];

    $loop->delay(0.0, function () use ($loop, &$events): void {
        $events[] = 'first';
        $loop->stop();
    });
    $loop->delay(0.0, function () use (&$events): void {
        $events[] = 'second';
    });

    $loop->run();

    $loop->delay(0.01, function () use ($loop): void {
        $loop->stop();
    });
    $loop->run();

    expect($events)->toBe(['first', 'second']);
});

it('records timer lag introduced by deferred callbacks in the same tick', function (): void {
    $loop = new SelectLoop();
    $loop->delay(0.0, static function (): void {});
    $loop->defer(static function (): void {
        usleep(20_000);
    });

    $loop->run();

    expect($loop->diagnostics()->maxLagNanoseconds)->toBeGreaterThanOrEqual(10_000_000);
});

it('bounds due timer work per tick without dropping pending callbacks', function (): void {
    $loop = new SelectLoop();
    $fired = 0;

    for ($i = 0; $i < 600; ++$i) {
        $loop->delay(0.0, static function () use (&$fired): void {
            ++$fired;
        });
    }

    $loop->tick();
    expect($fired)->toBe(256)
        ->and($loop->diagnostics()->timersActive)->toBe(344);

    $loop->tick();
    expect($fired)->toBe(512);

    $loop->tick();
    expect($fired)->toBe(600)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('lets a readable socket progress during an excessive due-timer burst', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Unable to create the stream fairness pair.');
    }

    [$reader, $writer] = $pair;
    stream_set_blocking($reader, false);
    $loop = new SelectLoop();
    $fired = 0;
    $payload = null;

    for ($i = 0; $i < 600; ++$i) {
        $loop->delay(0.0, static function () use (&$fired): void {
            ++$fired;
        });
    }
    $loop->onReadable($reader, function ($stream) use ($loop, &$payload): void {
        $payload = fread($stream, 1);
        $loop->stop();
    });

    try {
        fwrite($writer, 'x');
        $loop->run();

        expect($payload)->toBe('x')
            ->and($fired)->toBe(256)
            ->and($loop->diagnostics()->timersActive)->toBe(344);
    } finally {
        fclose($reader);
        fclose($writer);
    }
});

it('runs and cancels a repeating timer from its callback', function (): void {
    $loop = new SelectLoop();
    $runs = 0;

    $loop->repeat(0.001, function (int $id) use ($loop, &$runs): void {
        ++$runs;
        if ($runs === 3) {
            expect($loop->cancel($id))->toBeTrue();
        }
    });

    $loop->run();

    expect($runs)->toBe(3);
});

it('dispatches readable streams and permits self cancellation', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Unable to create socket pair.');
    }

    [$reader, $writer] = $pair;
    stream_set_blocking($reader, false);
    stream_set_blocking($writer, false);

    $loop = new SelectLoop();
    $payload = null;

    $loop->onReadable($reader, function ($stream, int $id) use ($loop, &$payload): void {
        $payload = fread($stream, 5);
        $loop->cancel($id);
    });

    fwrite($writer, 'hello');
    $loop->run();

    fclose($reader);
    fclose($writer);

    expect($payload)->toBe('hello');
});

it('prunes streams closed before polling', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Unable to create socket pair.');
    }

    [$reader, $writer] = $pair;
    $loop = new SelectLoop();
    $called = false;

    $loop->onReadable($reader, function () use (&$called): void {
        $called = true;
    });

    fclose($reader);
    fclose($writer);
    $loop->run();

    expect($called)->toBeFalse();
});

it('can stop while idle watchers remain registered', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Unable to create socket pair.');
    }

    [$reader, $writer] = $pair;
    $loop = new SelectLoop();

    $loop->onReadable($reader, static function (): void {
    });
    $loop->delay(0.001, function () use ($loop): void {
        $loop->stop();
    });

    $loop->run();

    fclose($reader);
    fclose($writer);

    expect($loop->diagnostics()->readWatchers)->toBe(1);
});

it('rejects duplicate directional watchers on one stream', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Unable to create socket pair.');
    }

    [$reader, $writer] = $pair;
    $loop = new SelectLoop();
    $loop->onReadable($reader, static function (): void {
    });

    try {
        $loop->onReadable($reader, static function (): void {
        });
    } finally {
        fclose($reader);
        fclose($writer);
    }
})->throws(InvalidArgumentException::class, 'already has a readable watcher');

it('rejects zero repeating intervals', function (): void {
    (new SelectLoop())->repeat(0.0, static function (): void {
    });
})->throws(InvalidArgumentException::class);

it('removes a repeating timer when its callback throws', function (): void {
    $loop = new SelectLoop();
    $loop->repeat(0.0001, static function (): void {
        throw new RuntimeException('timer failed');
    });

    try {
        $loop->run();
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('timer failed');
    }

    $ran = false;
    $loop->defer(function () use (&$ran): void {
        $ran = true;
    });
    $loop->run();

    expect($ran)->toBeTrue();
});

it('restores loop state after callback failure so the instance can run again', function (): void {
    $loop = new SelectLoop();
    $loop->defer(static function (): void {
        throw new RuntimeException('boom');
    });

    try {
        $loop->run();
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('boom');
    }

    $ran = false;
    $loop->defer(function () use (&$ran): void {
        $ran = true;
    });
    $loop->run();

    expect($ran)->toBeTrue();
});

it('fails fast on permanent select failures while retaining recoverable cases', function (): void {
    expect(static fn() => SelectPoll::assertRecoverableFailure(null, 0))
        ->toThrow(RuntimeException::class, 'stream_select() failed permanently')
        ->and(static fn() => SelectPoll::assertRecoverableFailure('stream_select(): FD_SETSIZE limit exceeded', 1))
        ->toThrow(RuntimeException::class, 'native descriptor-set limit');

    SelectPoll::assertRecoverableFailure('stream_select(): Unable to select [4]: Interrupted system call', 0);
    SelectPoll::assertRecoverableFailure(null, 1);
});

it('prunes a writable watcher after its underlying resource is closed', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    expect($pair)->toHaveCount(2);

    $loop = new SelectLoop();
    $called = false;
    $loop->onWritable($pair[0], function () use (&$called): void {
        $called = true;
    });
    fclose($pair[0]);
    fclose($pair[1]);

    $loop->run();

    expect($called)->toBeFalse()
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
});

it('retains repeating timer validation and cancels the interval after its first delivery', function (): void {
    $loop = new SelectLoop();
    $count = 0;
    expect(fn() => $loop->repeat(0.0, static function (): void {}))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $loop->repeat(0.0000000001, static function (): void {}))->toThrow(InvalidArgumentException::class)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
    $loop->repeat(0.001, static function (int $id) use ($loop, &$count): void {
        ++$count;
        $loop->cancel($id);
    });
    $loop->run();
    expect($count)->toBe(1)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('does not reinsert an executing repeating timer during cancellation compaction', function (): void {
    $queue = new \Infocyph\Runwire\Loop\Internal\TimerQueue();
    $callback = static function (): void {};
    $queue->addRepeat(1, 0.000001, $callback);
    for ($id = 2; $id <= 129; ++$id) {
        $queue->addDelay($id, 60.0, $callback);
    }
    usleep(100);
    expect($queue->takeNextDue())->toBe(1);
    for ($id = 2; $id <= 129; ++$id) {
        $queue->cancel($id);
    }
    expect($queue->nextDeadline())->toBeNull()
        ->and($queue->count())->toBe(1);
    $queue->rescheduleRepeat(1);
    expect($queue->nextDeadline())->not->toBeNull();
    $queue->cancel(1);
    expect($queue->count())->toBe(0);
});

it('retires a repeat whose next deadline exceeds the platform range', function (): void {
    $queue = new \Infocyph\Runwire\Loop\Internal\TimerQueue();
    $queue->addRepeat(1, 5_000_000_000.0, static function (): void {});
    expect(fn() => $queue->rescheduleRepeat(1))->toThrow(OverflowException::class)
        ->and($queue->count())->toBe(0)
        ->and($queue->nextDeadline())->toBeNull();
});

it('configures bounded deferred and timer work without weakening the portable ceiling', function (): void {
    $loop = new SelectLoop();
    expect(fn() => $loop->configureTickBudgets(0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $loop->configureTickBudgets(timers: 257))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $loop->configureTickBudgets(readiness: 257))->toThrow(InvalidArgumentException::class);
    $loop->configureTickBudgets(deferred: 2, timers: 1, readiness: 1);
    $events = [];
    for ($index = 0; $index < 4; ++$index) {
        $loop->defer(static function () use (&$events, $index): void {
            $events[] = 'd' . $index;
        });
        $loop->delay(0.0, static function () use (&$events, $index): void {
            $events[] = 't' . $index;
        });
    }
    $loop->tick();
    expect($events)->toBe(['d0', 'd1', 't0'])
        ->and($loop->diagnostics()->timersActive)->toBe(3)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(2);
    $loop->run();
    expect($events)->toBe(['d0', 'd1', 't0', 'd2', 'd3', 't1', 't2', 't3']);
});

it('rotates persistently ready sockets under independent read and write budgets', function (): void {
    $loop = new SelectLoop();
    $loop->configureTickBudgets(deferred: 1, timers: 1, readiness: 1);
    $events = [];
    $pairs = [];
    for ($index = 0; $index < 3; ++$index) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        \PHPUnit\Framework\Assert::assertIsArray($pair);
        $pairs[] = $pair;
        [$reader, $writer] = $pair;
        fwrite($writer, 'x');
        $loop->onReadable($reader, static function () use (&$events, $index): void {
            $events[] = 'r' . $index;
        });
        $loop->onWritable($reader, static function () use ($loop, &$events, $index): void {
            $events[] = 'w' . $index;
            if ($index === 2) {
                $loop->stop();
            }
        });
        $loop->defer(static function () use (&$events, $index): void {
            $events[] = 'd' . $index;
        });
        $loop->delay(0.0, static function () use (&$events, $index): void {
            $events[] = 't' . $index;
        });
    }
    try {
        $loop->run();
        expect($events)->toBe(['d0', 't0', 'r0', 'w0', 'd1', 't1', 'r1', 'w1', 'd2', 't2', 'r2', 'w2']);
    } finally {
        foreach ($pairs as [$reader, $writer]) {
            fclose($reader);
            fclose($writer);
        }
    }
});

it('does not dispatch a replacement watcher against readiness from an earlier registration', function (): void {
    $loop = new SelectLoop();
    $first = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $second = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($first);
    \PHPUnit\Framework\Assert::assertIsArray($second);
    [$readerA, $writerA] = $first;
    [$readerB, $writerB] = $second;
    $events = [];
    // Use a readable callback to replace a writable registration before the write phase.
    $old = $loop->onWritable($readerB, static function () use (&$events): void {
        $events[] = 'old';
    });
    $loop->onReadable($readerA, static function ($ready, int $id) use ($loop, $old, $readerB, &$events): void {
        expect(fread($ready, 1))->toBe('x');
        $loop->cancel($id);
        $loop->cancel($old);
        $loop->onWritable($readerB, static function () use ($loop, &$events): void {
            $events[] = 'replacement';
            $loop->stop();
        });
        $loop->defer(static function () use (&$events): void {
            $events[] = 'next-turn';
        });
    });
    try {
        fwrite($writerA, 'x');
        $loop->run();
        expect($events)->toBe(['next-turn', 'replacement']);
    } finally {
        fclose($readerA);
        fclose($writerA);
        fclose($readerB);
        fclose($writerB);
    }
});

it('records lateness for later due timers delayed by earlier callbacks in the same batch', function (): void {
    $loop = new SelectLoop(0.005);
    $loop->delay(0.0, static function (): void {
        usleep(20_000);
    });
    $loop->delay(0.0, static function (): void {});
    $loop->run();
    $sample = $loop->diagnostics();
    expect($sample->maxLagNanoseconds)->toBeGreaterThanOrEqual(10_000_000)
        ->and($sample->callbackOverrunsTotal)->toBe(1)
        ->and($sample->timersActive)->toBe(0);
});

it('saturates shared callback counters and bounds native interval conversion', function (): void {
    expect(LoopTiming::overruns(PHP_INT_MAX, 50, 1))->toBe(PHP_INT_MAX)
        ->and(LoopTiming::overruns(0, 9, 10))->toBe(0)
        ->and(LoopTiming::overruns(0, 10, 10))->toBe(1)
        ->and(LoopTiming::millisecondLag(5_000_000, PHP_INT_MAX))->toBe(0)
        ->and(LoopTiming::millisecondLag(5_000_000, 4))->toBe(1_000_000);
});

it('compacts cancelled timer churn in deadline order without retaining cancelled callback owners', function (): void {
    $queue = new \Infocyph\Runwire\Loop\Internal\TimerQueue();
    $owner = new stdClass();
    $reference = WeakReference::create($owner);
    $cancelled = static fn(): object => $owner;
    $retained = static function (): void {};

    for ($id = 1; $id <= 256; ++$id) {
        $queue->addDelay($id, 0.0, $id % 2 === 0 ? $cancelled : $retained);
    }
    unset($cancelled, $owner);
    for ($id = 2; $id <= 256; $id += 2) {
        expect($queue->cancel($id))->toBeTrue();
    }
    expect($reference->get())->toBeNull()->and($queue->count())->toBe(128);
    for ($id = 1; $id <= 255; $id += 2) {
        expect($queue->takeNextDue())->toBe($id);
        $queue->consumeOneShot($id);
    }
    expect($queue->count())->toBe(0)->and($queue->nextDeadline())->toBeNull();

    for ($id = 257; $id <= 320; ++$id) {
        $queue->addDelay($id, 60.0, $retained);
        expect($queue->cancel($id))->toBeTrue()->and($queue->nextDeadline())->toBeNull();
    }
    $queue->addDelay(321, 0.0, $retained);
    expect($queue->takeNextDue())->toBe(321);
    $queue->consumeOneShot(321);
    expect($queue->count())->toBe(0);
});

it('rounds positive select wait durations upward without integer overflow or zero-time polling', function (): void {
    expect(LoopTiming::selectTimeout(0))->toBe([0, 0])
        ->and(LoopTiming::selectTimeout(1))->toBe([0, 1])
        ->and(LoopTiming::selectTimeout(1_001))->toBe([0, 2])
        ->and(LoopTiming::selectTimeout(999_999_999))->toBe([1, 0])
        ->and(LoopTiming::selectTimeout(1_000_000_001))->toBe([1, 1])
        ->and(LoopTiming::selectTimeout(PHP_INT_MAX))->toBe([9_223_372_036, 854_776]);
});
