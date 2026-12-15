<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Coroutine\Channel;
use Infocyph\Runwire\Coroutine\CoroutinePolicy;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Exception\ChannelClosedException;
use Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException;
use Infocyph\Runwire\Coroutine\Internal\CancellationWait;
use Infocyph\Runwire\Coroutine\Internal\FiberScheduler;
use Infocyph\Runwire\Coroutine\Internal\ReadyQueue;
use Infocyph\Runwire\Coroutine\Internal\TaskLocalState;
use Infocyph\Runwire\Coroutine\Task;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Loop\EventLoop;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use InvalidArgumentException;
use RuntimeException;


it('cleans child cancellation ownership when task admission is rejected', function (): void {
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(maxTasks: 1, maxReadyBacklog: 1));

    $subscriptionCount = $runtime->run(function (CoroutineScope $scope): int {
        for ($attempt = 0; $attempt < 128; ++$attempt) {
            try {
                $scope->spawn(static function (): void {});
                \PHPUnit\Framework\Assert::fail('Expected child task admission to be rejected.');
            } catch (CoroutineOverflowException) {
                // The root task consumes the only task slot; rejected child sources must be disposed.
            }
        }

        return $scope->cancellation()->subscriptionCount();
    });

    expect($subscriptionCount)->toBe(0)
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('keeps cancellation observers registered when unsubscribe handles are discarded', function (): void {
    $source = new CancellationSource();
    $called = 0;
    $source->token()->onCancel(static function () use (&$called): void {
        ++$called;
    });

    gc_collect_cycles();

    expect($source->token()->subscriptionCount())->toBe(1)
        ->and($source->cancel(CancellationReason::HOST_CANCELLED))->toBeTrue()
        ->and($called)->toBe(1)
        ->and($source->token()->subscriptionCount())->toBe(0);
});


it('settles suspended task cancellation and concurrent future completion only once under repeated races', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $states = $runtime->run(static function (CoroutineScope $scope): array {
        $states = [];

        for ($i = 0; $i < 64; ++$i) {
            $deferred = $scope->deferred();
            $future = $deferred->future();
            $task = $scope->spawn(static fn(): mixed => $future->await());
            $scope->yieldNow();

            if (($i & 1) === 0) {
                $task->cancel(CancellationReason::HOST_CANCELLED);
                $deferred->resolve($i);
            } else {
                $deferred->resolve($i);
                $task->cancel(CancellationReason::HOST_CANCELLED);
            }

            expect(fn() : mixed => $task->await())->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
                ->and($future->result())->toBe($i)
                ->and(fn() => $deferred->resolve(-1))->toThrow(
                    \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException::class,
                );

            $states[] = $task->state();
        }

        return $states;
    });

    expect($states)->toHaveCount(64);
    foreach ($states as $state) {
        expect($state)->toBe(\Infocyph\Runwire\Coroutine\Enum\TaskState::CANCELLED);
    }
    expect($runtime->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});


it('preserves task-local inheritance through barrier, mutex and bounded channel cooperation', function (): void {
    $runtime = new CoroutineRuntime();
    $result = $runtime->run(static function (CoroutineScope $scope): array {
        $local = new \Infocyph\Runwire\Coroutine\TaskLocal();
        $scope->setLocal($local, 'request');
        $barrier = $scope->barrier(2);
        $mutex = $scope->mutex();
        $channel = $scope->channel(1);

        $child = $scope->spawn(static function () use ($scope, $local, $barrier, $mutex, $channel): array {
            $original = $scope->local($local);
            $generation = $barrier->wait();
            $mutex->synchronized(static function () use ($channel): void {
                $channel->send('shared-core');
            });
            $scope->setLocal($local, 'child');

            return [$original, $generation, $scope->local($local)];
        });

        $generation = $barrier->wait();
        $message = $channel->receive();
        $childResult = $child->await();

        return [$generation, $message, $childResult, $scope->local($local)];
    });

    expect($result)->toBe([0, 'shared-core', ['request', 0, 'child'], 'request'])
        ->and($runtime->activeTaskCount())->toBe(0);
});


it('enforces one channel waiter per primitive without leaking the accepted suspended child', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new CoroutineRuntime($loop, new CoroutinePolicy(
        maxTasks: 4,
        maxReadyBacklog: 4,
        maxWaitersPerPrimitive: 1,
    ));

    $result = $runtime->run(static function (CoroutineScope $scope): string {
        $channel = $scope->channel();
        $child = $scope->spawn(static fn(): mixed => $channel->receive());
        $scope->yieldNow();

        expect(fn() : mixed => $channel->receive())->toThrow(CoroutineOverflowException::class);
        $channel->send('accepted');

        $result = $child->await();
        \PHPUnit\Framework\Assert::assertIsString($result);

        return $result;
    });

    expect($result)->toBe('accepted')
        ->and($runtime->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('releases cancellation observation when a future rejects a waiter', function (): void {
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(maxFutureWaiters: 1));

    $runtime->run(static function (CoroutineScope $scope): void {
        $future = $scope->deferred()->future();
        $occupied = $future->subscribe(static function (): void {});
        $before = $scope->cancellation()->subscriptionCount();

        try {
            expect(fn(): mixed => $future->await())->toThrow(CoroutineOverflowException::class);
            expect($scope->cancellation()->subscriptionCount())->toBe($before);
        } finally {
            if ($occupied !== null) {
                $future->unsubscribe($occupied);
            }
        }
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('releases cancellation observation when a deadline timer cannot be registered', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $source = new CancellationSource(RequestDeadline::afterSeconds(10.0, hrtime(true)));
    $called = false;
    $wait = new CancellationWait($loop, $source->token(), static function () use (&$called): void {
        $called = true;
    });

    try {
        $reactor->rejectNextAfter = true;
        expect(fn() => $wait->start())->toThrow(RuntimeException::class, 'Injected host timer rejection.');
        expect($source->token()->subscriptionCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        $source->cancel(CancellationReason::HOST_CANCELLED);
        expect($called)->toBeFalse();
    } finally {
        $wait->close();
        $source->dispose();
    }
});

it('breaks a barrier generation on rejected wait registration rather than retaining a phantom party', function (): void {
    $runtime = new CoroutineRuntime();

    $runtime->run(static function (CoroutineScope $scope): void {
        $barrier = $scope->barrier(2);
        $subscriptions = [];
        $token = $scope->cancellation();

        try {
            while ($token->subscriptionCount() < 64) {
                $subscriptions[] = $token->onCancel(static function (): void {});
            }
            expect(fn(): int => $barrier->wait())->toThrow(\OverflowException::class);
            expect($barrier->generation())->toBe(1);
        } finally {
            foreach ($subscriptions as $subscription) {
                $subscription->unsubscribe();
            }
        }

        $child = $scope->spawn(static fn(): int => $barrier->wait());
        expect($barrier->wait())->toBe(1)
            ->and($child->await())->toBe(1)
            ->and($barrier->generation())->toBe(2);
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('isolates task-local snapshot writes and excludes non-inherited entries across forks', function (): void {
    $state = new \Infocyph\Runwire\Coroutine\Internal\TaskLocalState();
    $snapshot = new \Infocyph\Runwire\Coroutine\TaskLocal('default');
    $private = new \Infocyph\Runwire\Coroutine\TaskLocal('private-default', \Infocyph\Runwire\Coroutine\Enum\TaskLocalInheritance::NONE);
    $state->set($snapshot, ['value' => 1]);
    $state->set($private, 'parent-only');
    $first = $state->fork();
    $second = $state->fork();
    $first->set($snapshot, ['value' => 2]);
    $state->set($snapshot, ['value' => 3]);

    expect($first->get($snapshot))->toBe(['value' => 2])
        ->and($second->get($snapshot))->toBe(['value' => 1])
        ->and($state->get($snapshot))->toBe(['value' => 3])
        ->and($first->get($private))->toBe('private-default')
        ->and($first->has($private))->toBeFalse()
        ->and($state->get($private))->toBe('parent-only');

    $second->clear();
    expect($state->has($snapshot))->toBeTrue()
        ->and($first->has($snapshot))->toBeTrue();
});

it('rejects a root task without retaining scheduler admission when host defer fails', function (): void {
    $reactor = new BatchOSwooleReactor();
    $runtime = new CoroutineRuntime(new SwooleLoop($reactor));
    $reactor->rejectNextDefer = true;
    $called = false;
    $work = static function () use (&$called): int {
        $called = true;

        return 42;
    };

    expect(fn() => $runtime->run($work))->toThrow(RuntimeException::class, 'Injected host defer rejection.');
    expect($runtime->activeTaskCount())->toBe(0)
        ->and($called)->toBeFalse();
    expect($runtime->run($work))->toBe(42)
        ->and($runtime->activeTaskCount())->toBe(0)
        ->and($called)->toBeTrue();
});

it('awaits borrowed futures in input order and selects the earliest settled future', function (): void {
    $runtime = new CoroutineRuntime();
    $result = $runtime->run(static function (CoroutineScope $scope): array {
        $first = $scope->deferred();
        $second = $scope->deferred();
        $scope->spawn(static function () use ($scope, $first, $second): void {
            $second->resolve('second');
            $scope->yieldNow();
            $first->resolve('first');
        });
        $futures = [$first->future(), $second->future()];
        $winner = $scope->awaitFirst($futures);

        return [$winner, $scope->awaitAll($futures), $scope->awaitAll([])];
    });

    expect($result)->toBe([['index' => 1, 'value' => 'second'], ['first', 'second'], []])
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('releases previously registered selection observers after a later future rejects admission', function (): void {
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(maxFutureWaiters: 1));
    $runtime->run(static function (CoroutineScope $scope): void {
        $first = $scope->deferred();
        $second = $scope->deferred();
        $handle = $second->future()->subscribe(static function (): void {});
        try {
            expect(fn() => $scope->awaitFirst([$first->future(), $second->future()]))
                ->toThrow(CoroutineOverflowException::class);
            $reusable = $first->future()->subscribe(static function (): void {});
            \PHPUnit\Framework\Assert::assertIsInt($reusable);
            $first->future()->unsubscribe($reusable);
        } finally {
            if ($handle !== null) {
                $second->future()->unsubscribe($handle);
            }
        }
        $first->resolve('ready');
        expect($scope->awaitFirst([$first->future(), $second->future()]))->toBe(['index' => 0, 'value' => 'ready']);
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('propagates an unobserved task failure if the host rejects its failure check', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $runtime = new CoroutineRuntime($loop);
    $cleaned = false;

    expect(static function () use ($runtime, $reactor, &$cleaned): void {
        $runtime->run(static function (CoroutineScope $scope) use ($reactor, &$cleaned): void {
            $scope->spawn(static function () use ($scope, &$cleaned): void {
                try {
                    $scope->sleep(5.0);
                } finally {
                    $cleaned = true;
                }
            });
            $scope->spawn(static function () use ($reactor): never {
                $reactor->rejectNextDefer = true;

                throw new RuntimeException('unobserved child failure');
            });
        });
    })->toThrow(RuntimeException::class, 'unobserved child failure');

    expect($cleaned)->toBeTrue()
        ->and($runtime->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('selects an already settled future without consuming pending waiter capacity', function (): void {
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(maxFutureWaiters: 1));
    $runtime->run(static function (CoroutineScope $scope): void {
        $pending = $scope->deferred();
        $ready = $scope->deferred();
        $ready->resolve('ready');
        $handle = $pending->future()->subscribe(static function (): void {});
        \PHPUnit\Framework\Assert::assertIsInt($handle);

        try {
            expect($scope->awaitFirst([$pending->future(), $ready->future()]))
                ->toBe(['index' => 1, 'value' => 'ready']);
        } finally {
            $pending->future()->unsubscribe($handle);
        }
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('starts cancellation observation once and closes all owned registrations', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $source = new CancellationSource(RequestDeadline::afterSeconds(10.0, hrtime(true)));
    $calls = 0;
    $wait = new CancellationWait($loop, $source->token(), static function () use (&$calls): void {
        ++$calls;
    });

    try {
        $wait->start();
        $wait->start();
        expect($source->token()->subscriptionCount())->toBe(1)
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $wait->close();
        $wait->start();
        expect($source->token()->subscriptionCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        $source->cancel(CancellationReason::WORKER_SHUTDOWN);
        expect($calls)->toBe(0);
    } finally {
        $wait->close();
        $source->dispose();
    }
});

it('cancels and joins a nested group before closing it when its caller is cancelled', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $events = [];

    $runtime->run(static function (CoroutineScope $scope) use (&$events): void {
        $ready = $scope->deferred();
        $caller = $scope->spawn(static function () use ($scope, $ready, &$events): void {
            $scope->group(static function (CoroutineScope $group) use ($ready, &$events): void {
                $group->spawn(static function () use ($group, $ready, &$events): void {
                    try {
                        $ready->resolve(null);
                        $group->sleep(10.0);
                    } finally {
                        $events[] = 'child-cleanup';
                    }
                });
                $group->registerShutdown(static function () use (&$events): void {
                    $events[] = 'group-close';
                });
            });
        });

        $ready->future()->await();
        $caller->cancel(CancellationReason::HOST_CANCELLED);
        expect(fn() => $caller->await())->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        expect($events)->toBe(['child-cleanup', 'group-close']);
    });

    expect($runtime->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('releases a cancellation wait consumer when observation closes', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $source = new CancellationSource();
    $marker = new \stdClass();
    $observer = static function () use ($marker): void {
        $marker->called = true;
    };
    $reference = \WeakReference::create($marker);
    $wait = new CancellationWait($loop, $source->token(), $observer);
    unset($observer, $marker);

    try {
        $wait->start();
        expect($reference->get() !== null)->toBeTrue();
        $wait->close();
        expect($reference->get() === null)->toBeTrue()
            ->and($source->token()->subscriptionCount())->toBe(0);
    } finally {
        $wait->close();
        $source->dispose();
    }
});

it('allows periodic task registration retry after a host timer rejection', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $registry = new \Infocyph\Runwire\Supervisor\Internal\PeriodicTaskRegistry();
    $registry->attach($loop);
    try {
        $reactor->rejectNextAfter = true;
        expect(fn() => $registry->register('retry', 1.0, static function (): void {}))
            ->toThrow(RuntimeException::class, 'Injected host timer rejection');
        $handle = $registry->register('retry', 1.0, static function (): void {});
        expect($loop->diagnostics()->timersActive)->toBe(1);
        $handle->cancel();
        expect($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $registry->close();
    }
});

it('retries partial periodic loop attachment without duplicating an active timer', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $registry = new \Infocyph\Runwire\Supervisor\Internal\PeriodicTaskRegistry();
    $registry->register('first', 1.0, static function (): void {});
    $registry->register('second', 1.0, static function (): void {});
    try {
        $reactor->rejectAfterIn = 2;
        expect(fn() => $registry->attach($loop))->toThrow(RuntimeException::class, 'Injected host timer rejection');
        expect($loop->diagnostics()->timersActive)->toBe(1);
        $registry->attach($loop);
        $registry->attach($loop);
        expect($loop->diagnostics()->timersActive)->toBe(2);
    } finally {
        $registry->close();
    }
    expect($loop->diagnostics()->timersActive)->toBe(0);
});

it('prevents a stale periodic task handle from cancelling its replacement', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $registry = new \Infocyph\Runwire\Supervisor\Internal\PeriodicTaskRegistry();
    $registry->attach($loop);
    try {
        $old = $registry->register('reused', 1.0, static function (): void {});
        expect($registry->cancel('reused'))->toBeTrue();
        $current = $registry->register('reused', 1.0, static function (): void {});
        expect($old->cancel())->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(1)
            ->and($current->cancel())->toBeTrue()
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $registry->close();
    }
});

it('permits retry of a periodic task handle when its cancellation callback throws', function (): void {
    $attempts = 0;
    $handle = new \Infocyph\Runwire\Supervisor\PeriodicTaskHandle(static function () use (&$attempts): bool {
        if (++$attempts === 1) {
            throw new RuntimeException('cancel failed');
        }

        return true;
    });
    expect(fn() => $handle->cancel())->toThrow(RuntimeException::class, 'cancel failed');
    expect($handle->cancelled())->toBeFalse()
        ->and($handle->cancel())->toBeTrue()
        ->and($handle->cancelled())->toBeTrue()
        ->and($handle->cancel())->toBeFalse()
        ->and($attempts)->toBe(2);
});

it('rejects exhausted synchronization waiter identifiers without admitting a waiter', function (): void {
    $runtime = new CoroutineRuntime();
    $runtime->run(static function (CoroutineScope $scope): void {
        $semaphore = $scope->semaphore(1);
        $semaphore->acquire();
        $channel = $scope->channel();
        foreach ([$semaphore, $channel] as $primitive) {
            new \ReflectionProperty($primitive, 'nextWaiterId')->setValue($primitive, PHP_INT_MAX);
        }
        expect(fn() => $semaphore->acquire())->toThrow(CoroutineOverflowException::class)
            ->and(fn(): mixed => $channel->receive())->toThrow(CoroutineOverflowException::class)
            ->and(fn() => $channel->send('value'))->toThrow(CoroutineOverflowException::class);
        $semaphore->release();
        expect($semaphore->availablePermits())->toBe(1)
            ->and($channel->size())->toBe(0);
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('preserves semaphore FIFO handoff when a middle waiter is cancelled', function (string $backend): void {
    if ($backend === 'event' && !EventLoop::supported()) {
        expect(fn() => new EventLoop())->toThrow(RuntimeException::class, 'ext-event');

        return;
    }
    $loop = match ($backend) {
        'event' => new EventLoop(),
        'swoole' => new SwooleLoop(new BatchOSwooleReactor()),
        default => new SelectLoop(),
    };
    $runtime = new CoroutineRuntime($loop);
    $order = $runtime->run(static function (CoroutineScope $scope): array {
        $semaphore = $scope->semaphore(1);
        $semaphore->acquire();
        $order = [];
        $tasks = [];
        foreach ([1, 2, 3] as $id) {
            $tasks[] = $scope->spawn(static function () use ($semaphore, $id, &$order): void {
                $semaphore->acquire();
                try {
                    $order[] = $id;
                } finally {
                    $semaphore->release();
                }
            });
        }
        $scope->yieldNow();
        $tasks[1]->cancel(CancellationReason::HOST_CANCELLED);
        $semaphore->release();
        $tasks[0]->await();
        expect(function () use ($tasks): void {
            $tasks[1]->await();
        })->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        $tasks[2]->await();
        expect($semaphore->availablePermits())->toBe(1);

        return $order;
    });
    expect($order)->toBe([1, 3])
        ->and($runtime->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
})->with(['select', 'event', 'swoole']);

it('preserves mutex FIFO ownership when a middle waiter is cancelled', function (string $backend): void {
    if ($backend === 'event' && !EventLoop::supported()) {
        expect(fn() => new EventLoop())->toThrow(RuntimeException::class, 'ext-event');

        return;
    }
    $loop = match ($backend) {
        'event' => new EventLoop(),
        'swoole' => new SwooleLoop(new BatchOSwooleReactor()),
        default => new SelectLoop(),
    };
    $runtime = new CoroutineRuntime($loop);
    $order = $runtime->run(static function (CoroutineScope $scope): array {
        $mutex = $scope->mutex();
        $mutex->lock();
        $order = [];
        $tasks = [];
        foreach ([1, 2, 3] as $id) {
            $tasks[] = $scope->spawn(static function () use ($mutex, $id, &$order): void {
                $mutex->lock();
                try {
                    $order[] = $id;
                } finally {
                    $mutex->unlock();
                }
            });
        }
        $scope->yieldNow();
        $tasks[1]->cancel(CancellationReason::HOST_CANCELLED);
        $mutex->unlock();
        $tasks[0]->await();
        expect(function () use ($tasks): void {
            $tasks[1]->await();
        })->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        $tasks[2]->await();
        expect($mutex->isLocked())->toBeFalse()
            ->and($mutex->ownerTaskId())->toBeNull();

        return $order;
    });
    expect($order)->toBe([1, 3])
        ->and($runtime->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
})->with(['select', 'event', 'swoole']);

it('rejects exhausted barrier handles before changing the arrival count', function (): void {
    $runtime = new CoroutineRuntime();
    $runtime->run(static function (CoroutineScope $scope): void {
        $barrier = $scope->barrier(2);
        $waiterId = new \ReflectionProperty($barrier, 'nextWaiterId');
        $waiterId->setValue($barrier, PHP_INT_MAX);
        expect(fn() => $barrier->wait())->toThrow(\Infocyph\Runwire\Coroutine\Exception\SynchronizationException::class);
        $waiterId->setValue($barrier, 1);
        $child = $scope->spawn(static fn(): int => $barrier->wait());
        expect($barrier->wait())->toBe(0)
            ->and($child->await())->toBe(0)
            ->and($barrier->generation())->toBe(1);
        new \ReflectionProperty($barrier, 'generation')->setValue($barrier, PHP_INT_MAX);
        expect(fn() => $barrier->wait())->toThrow(\Infocyph\Runwire\Coroutine\Exception\SynchronizationException::class);
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('drains buffered channel values in order after rejecting blocked sends on close', function (): void {
    $runtime = new CoroutineRuntime();
    $runtime->run(static function (CoroutineScope $scope): void {
        $channel = $scope->channel(2);
        $channel->send(null);
        $channel->send(false);
        $sender = $scope->spawn(static function () use ($channel): void {
            $channel->send('not committed');
        });
        $scope->yieldNow();
        expect($channel->close())->toBeTrue()
            ->and($channel->close())->toBeFalse()
            ->and($channel->receive())->toBeNull()
            ->and($channel->receive())->toBeFalse()
            ->and($channel->size())->toBe(0)
            ->and(fn(): mixed => $channel->receive())->toThrow(\Infocyph\Runwire\Coroutine\Exception\ChannelClosedException::class)
            ->and(function () use ($sender): void {
                $sender->await();
            })->toThrow(\Infocyph\Runwire\Coroutine\Exception\ChannelClosedException::class);
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('settles a composite readiness wait once and removes every sibling watcher and timer', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    try {
        $runtime->run(static function (CoroutineScope $scope) use ($pair): void {
            $scope->waitStreams([$pair[0]], [$pair[1]], 1.0);
        });
        expect($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        $runtime->run(static function (CoroutineScope $scope) use ($pair): void {
            $scope->waitStreams([$pair[0]], [], 0.001);
        });
        expect($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        fclose($pair[0]);
        fclose($pair[1]);
    }
});

it('rolls back composite readiness registration when a later stream already has a watcher', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    $existing = $loop->onReadable($pair[1], static function (): void {});
    try {
        $runtime->run(static function (CoroutineScope $scope) use ($pair, $loop, $existing): void {
            try {
                expect(fn () => $scope->waitStreams([$pair[0], $pair[1]], [], 1.0))
                    ->toThrow(\InvalidArgumentException::class);
                expect($loop->diagnostics()->readWatchers)->toBe(1)
                    ->and($loop->diagnostics()->timersActive)->toBe(0);
            } finally {
                $loop->cancel($existing);
            }
        });
        expect($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $loop->cancel($existing);
        fclose($pair[0]);
        fclose($pair[1]);
    }
});

it('selects ready cases in list order without consuming the other channels or confusing null', function (): void {
    $runtime = new CoroutineRuntime();
    $runtime->run(static function (CoroutineScope $scope): void {
        $left = $scope->channel(1);
        $right = $scope->channel(1);
        $left->send(null);
        $right->send(false);

        expect($scope->select([['channel' => $left], ['channel' => $right]]))
            ->toBe(['index' => 0, 'value' => null])
            ->and($right->receive())->toBeFalse()
            ->and($scope->select([['channel' => $right, 'send' => null], ['channel' => $left, 'send' => 'unused']]))
            ->toBe(['index' => 0, 'value' => null])
            ->and($right->receive())->toBeNull()
            ->and($left->size())->toBe(0);
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('commits one blocked receive and keeps a losing channel value even before the selector resumes', function (): void {
    $runtime = new CoroutineRuntime();
    $runtime->run(static function (CoroutineScope $scope): void {
        $left = $scope->channel(1);
        $right = $scope->channel(1);
        $task = $scope->spawn(static fn(): array => $scope->select([['channel' => $left], ['channel' => $right]]));
        $scope->yieldNow();

        $right->send('winner');
        $left->send('retained');
        expect($task->await())->toBe(['index' => 1, 'value' => 'winner'])
            ->and($left->receive())->toBe('retained')
            ->and($right->size())->toBe(0);
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('matches two selectors on a rendezvous channel while leaving losing send and receive cases untouched', function (): void {
    $runtime = new CoroutineRuntime();
    $runtime->run(static function (CoroutineScope $scope): void {
        $left = $scope->channel();
        $right = $scope->channel();
        $unused = $scope->channel();
        $sender = $scope->spawn(static fn(): array => $scope->select([
            ['channel' => $left, 'send' => 'loser'],
            ['channel' => $right, 'send' => false],
        ]));
        $scope->yieldNow();

        expect($scope->select([['channel' => $unused], ['channel' => $right]]))->toBe(['index' => 1, 'value' => false])
            ->and($sender->await())->toBe(['index' => 1, 'value' => null]);

        $receiver = $scope->spawn(static fn(): mixed => $left->receive());
        $scope->yieldNow();
        $left->send('new');
        expect($receiver->await())->toBe('new');
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('removes all selection registrations on cancellation and on channel close', function (): void {
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(maxWaitersPerPrimitive: 1));
    $runtime->run(static function (CoroutineScope $scope): void {
        $left = $scope->channel();
        $right = $scope->channel();
        $task = $scope->spawn(static fn(): array => $scope->select([['channel' => $left], ['channel' => $right]]));
        $scope->yieldNow();
        $task->cancel(CancellationReason::HOST_CANCELLED);
        expect($task->await(...))->toThrow(CancelledException::class);

        $next = $scope->spawn(static fn(): array => $scope->select([['channel' => $left], ['channel' => $right]]));
        $scope->yieldNow();
        $right->close();
        expect($next->await(...))->toThrow(ChannelClosedException::class);
        $receiver = $scope->spawn(static fn(): mixed => $left->receive());
        $scope->yieldNow();
        $left->send('after');
        expect($receiver->await())->toBe('after');
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('rolls back partial selection admission and rejects foreign or duplicate cases before consuming values', function (): void {
    $foreign = (new CoroutineRuntime())->run(static fn(CoroutineScope $scope): Channel => $scope->channel());
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(maxWaitersPerPrimitive: 1));
    $runtime->run(static function (CoroutineScope $scope) use ($foreign): void {
        $left = $scope->channel(1);
        $right = $scope->channel();
        $left->send('preserved');
        expect(fn() => $scope->select([['channel' => $left], ['channel' => $foreign]]))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $scope->select([['channel' => $left], ['channel' => $left]]))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $scope->select([]))->toThrow(InvalidArgumentException::class)
            ->and($left->receive())->toBe('preserved');

        $occupied = $scope->spawn(static fn(): mixed => $right->receive());
        $scope->yieldNow();
        expect(fn() => $scope->select([['channel' => $left], ['channel' => $right]]))->toThrow(CoroutineOverflowException::class);
        $next = $scope->spawn(static fn(): mixed => $left->receive());
        $scope->yieldNow();
        $left->send('clean');
        $right->send('existing');
        expect($next->await())->toBe('clean')->and($occupied->await())->toBe('existing');
    });
    expect($runtime->activeTaskCount())->toBe(0);
});

it('keeps ready queue admission bounded and FIFO under repeated fill and drain without retaining payload owners', function (): void {
    $scheduler = new FiberScheduler(new SelectLoop(), new CoroutinePolicy());
    $queue = new ReadyQueue(16);
    $tasks = [];
    for ($id = 1; $id <= 17; ++$id) {
        $tasks[] = new Task($id, $scheduler, new CancellationSource(), static function (): void {}, new TaskLocalState());
    }

    for ($round = 0; $round < 64; ++$round) {
        $owner = new \stdClass();
        $reference = \WeakReference::create($owner);
        for ($index = 0; $index < 16; ++$index) {
            expect($queue->enqueue($tasks[$index], $owner))->toBeTrue()
                ->and($queue->enqueue($tasks[$index], 'duplicate'))->toBeFalse();
        }
        unset($owner);
        expect($queue->count())->toBe(16)
            ->and(fn() => $queue->enqueue($tasks[16]))->toThrow(CoroutineOverflowException::class);
        for ($index = 0; $index < 16; ++$index) {
            $item = $queue->dequeue();
            expect($item->task)->toBe($tasks[$index])
                ->and($item->value)->toBe($reference->get());
            unset($item);
        }
        expect($queue->isEmpty())->toBeTrue()
            ->and($queue->count())->toBe(0)
            ->and($reference->get())->toBeNull();
    }
});

it('drains repeated bounded scheduler waves without increasing the ready backlog ceiling', function (): void {
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(maxTasks: 17, maxReadyBacklog: 17, maxResumesPerTick: 8));
    $runtime->run(static function (CoroutineScope $scope): void {
        for ($round = 0; $round < 32; ++$round) {
            $tasks = [];
            for ($index = 0; $index < 16; ++$index) {
                $tasks[] = $scope->spawn(static function () use ($scope, $index): int {
                    $scope->yieldNow();

                    return $index;
                });
            }
            foreach ($tasks as $index => $task) {
                expect($task->await())->toBe($index);
            }
        }
    });
    $snapshot = $runtime->diagnostics();
    expect($snapshot->activeTasks)->toBe(0)
        ->and($snapshot->readyQueueDepth)->toBe(0)
        ->and($snapshot->readyQueueMaxDepth)->toBeLessThanOrEqual(17)
        ->and($snapshot->spawnedTotal)->toBe(513)
        ->and($snapshot->completedTotal)->toBe(513);
});

it('retries deadline retirement after a native rejection and still delivers cancellation once', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $source = new CancellationSource(RequestDeadline::afterSeconds(30.0, hrtime(true)));
    $reasons = [];
    $wait = new CancellationWait($loop, $source->token(), static function (CancelledException $error) use (&$reasons): void {
        $reasons[] = $error->reason;
    });

    try {
        $wait->start();
        $reactor->rejectClearCount = 1;
        expect($source->cancel(CancellationReason::HOST_CANCELLED))->toBeTrue()
            ->and($reasons)->toBe([CancellationReason::HOST_CANCELLED])
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        $wait->close();
        expect($reasons)->toHaveCount(1);
    } finally {
        $reactor->rejectClearCount = 0;
        $wait->close();
        $source->dispose();
    }
});

it('revokes cancellation consumers before persistent native rejection and allows explicit retry', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $source = new CancellationSource(RequestDeadline::afterSeconds(30.0, hrtime(true)));
    $owner = new \stdClass();
    $reference = \WeakReference::create($owner);
    $wait = new CancellationWait($loop, $source->token(), static function () use ($owner): void {
        $owner->called = true;
    });
    unset($owner);

    try {
        $wait->start();
        $reactor->rejectClearCount = 2;
        expect($wait->close(...))->toThrow(RuntimeException::class)
            ->and($reference->get())->toBeNull()
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $wait->close();
        expect($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $reactor->rejectClearCount = 0;
        $wait->close();
        $source->dispose();
    }
});

it('preserves committed semaphore and mutex ownership when cancellation arrives before the granted task resumes', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $runtime->run(static function (CoroutineScope $scope): void {
        $semaphore = $scope->semaphore(1);
        $mutex = $scope->mutex();
        $semaphore->acquire();
        $mutex->lock();
        $seen = [];

        $permitTask = $scope->spawn(static function () use ($semaphore, &$seen): void {
            $semaphore->withPermit(static function () use (&$seen): void {
                $seen[] = 'permit';
            });
        });
        $lockTask = $scope->spawn(static function () use ($mutex, &$seen): void {
            $mutex->synchronized(static function () use (&$seen): void {
                $seen[] = 'lock';
            });
        });
        $scope->yieldNow();
        $semaphore->release();
        $mutex->unlock();
        $permitTask->cancel(CancellationReason::HOST_CANCELLED);
        $lockTask->cancel(CancellationReason::HOST_CANCELLED);
        $permitTask->await();
        $lockTask->await();
        expect($seen)->toBe(['permit', 'lock'])
            ->and($semaphore->availablePermits())->toBe(1)
            ->and($mutex->isLocked())->toBeFalse()
            ->and($mutex->ownerTaskId())->toBeNull();
    });
    expect($runtime->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('inherits the earliest caller and owner deadline even when grouping through a longer-lived outer scope', function (): void {
    $runtime = new CoroutineRuntime();
    $now = hrtime(true);
    $early = RequestDeadline::afterSeconds(10.0, $now);
    $late = RequestDeadline::afterSeconds(30.0, $now);
    $result = $runtime->run(static function (CoroutineScope $outer) use ($early, $late): array {
        return $outer->group(static function (CoroutineScope $inner) use ($outer, $early, $late): array {
            $inherited = $outer->group(
                static fn(CoroutineScope $group): ?int => $group->cancellation()->deadline()->monotonicNanoseconds,
                deadline: $late,
            );
            $explicit = $inner->group(
                static fn(CoroutineScope $group): ?int => $group->cancellation()->deadline()->monotonicNanoseconds,
                deadline: $early,
            );

            return [$inherited, $explicit];
        }, deadline: $early);
    });
    expect($result)->toBe([$early->monotonicNanoseconds, $early->monotonicNanoseconds])
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('rejects nested group admission after caller cancellation before starting any group work', function (): void {
    $runtime = new CoroutineRuntime();
    $runtime->run(static function (CoroutineScope $scope): void {
        $started = false;
        $caller = $scope->spawn(static function () use ($scope, &$started): void {
            try {
                $scope->sleep(30.0);
            } catch (CancelledException) {
                expect(static function () use ($scope, &$started): void {
                    $scope->group(static function () use (&$started): void {
                        $started = true;
                    });
                })->toThrow(CancelledException::class);
            }
        });
        $scope->yieldNow();
        $caller->cancel(CancellationReason::HOST_CANCELLED);
        $caller->await();
        expect($started)->toBeFalse();
    });
    expect($runtime->activeTaskCount())->toBe(0)
        ->and($runtime->diagnostics()->loopTimersActive)->toBe(0);
});

it('preserves the original coroutine failure and runs every independent shutdown callback', function (): void {
    $runtime = new CoroutineRuntime();
    $original = new RuntimeException('primary coroutine failure');
    $cleanup = new RuntimeException('secondary shutdown failure');
    $captured = null;
    $events = [];

    try {
        $runtime->run(static function (CoroutineScope $scope) use ($original, $cleanup, &$captured, &$events): never {
            $captured = $scope;
            $scope->registerShutdown(static function () use ($cleanup, &$events): never {
                $events[] = 'failed-cleanup';

                throw $cleanup;
            });
            $scope->registerShutdown(static function () use (&$events): void {
                $events[] = 'independent-cleanup';
            });

            throw $original;
        });
    } catch (RuntimeException $error) {
        $observed = $error;
    }

    \PHPUnit\Framework\Assert::assertInstanceOf(CoroutineScope::class, $captured);
    expect($observed)->toBe($original)
        ->and($captured->secondaryFailures())->toBe([$cleanup])
        ->and($events)->toBe(['failed-cleanup', 'independent-cleanup'])
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('reports cleanup failure when scope work itself succeeds and still runs sibling cleanup', function (): void {
    $runtime = new CoroutineRuntime();
    $cleanup = new RuntimeException('only shutdown failure');
    $called = false;
    $observed = null;
    try {
        $runtime->run(static function (CoroutineScope $scope) use ($cleanup, &$called): void {
            $scope->registerShutdown(static function () use ($cleanup): never {
                throw $cleanup;
            });
            $scope->registerShutdown(static function () use (&$called): void {
                $called = true;
            });
        });
    } catch (RuntimeException $error) {
        $observed = $error;
    }
    expect($observed)->toBe($cleanup)
        ->and($called)->toBeTrue()
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('preserves the composite registration failure while retiring sibling watchers and fencing failed ownership', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $runtime = new CoroutineRuntime($loop);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$left, $right] = $pair;

    try {
        $reactor->rejectNextAfter = true;
        $reactor->rejectDeleteCount = 1;
        expect(fn() => $runtime->run(static function (CoroutineScope $scope) use ($left, $right): void {
            $scope->waitStreams([$left, $right], [], 30.0);
        }))->toThrow(RuntimeException::class, 'Injected host timer rejection.');
        expect($runtime->activeTaskCount())->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(1)
            ->and($loop->diagnostics()->timersActive)->toBe(0);

        expect($reactor->fireReadable($left))->toBeTrue()
            ->and($runtime->activeTaskCount())->toBe(0);
        $reactor->rejectDeleteCount = 1;
        expect(fn() => $runtime->run(static fn(): int => 42))->toThrow(RuntimeException::class);
        expect($runtime->activeTaskCount())->toBe(0);

        $reactor->rejectDeleteCount = 0;
        expect($runtime->run(static fn(): int => 42))->toBe(42)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($runtime->activeTaskCount())->toBe(0);
    } finally {
        fclose($left);
        fclose($right);
    }
});

it('delivers loop cancellation once when native timer retirement is rejected and allows later recovery', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $scheduler = new FiberScheduler($loop, new CoroutinePolicy());
    $source = new CancellationSource();
    $calls = 0;
    $task = $scheduler->spawn(static function () use ($scheduler, &$calls): void {
        try {
            $scheduler->sleep(30.0);
        } finally {
            ++$calls;
        }
    }, $source);
    $loop->defer(static function () use ($source, $reactor): void {
        $reactor->rejectClearCount = 1;
        $source->cancel(CancellationReason::HOST_CANCELLED);
    });

    $scheduler->drive();
    expect($task->result(...))->toThrow(CancelledException::class);
    expect($calls)->toBe(1)
        ->and($scheduler->activeTaskCount())->toBe(0);
    $scheduler->assertRetired();
    expect($loop->diagnostics()->timersActive)->toBe(0)
        ->and($calls)->toBe(1);
});

it('preserves a committed future grant when deadline retirement fails and fences later admissions', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $scheduler = new FiberScheduler($loop, new CoroutinePolicy());
    $source = new CancellationSource(RequestDeadline::afterSeconds(30.0, hrtime(true)));
    $deferred = $scheduler->deferred();
    $task = $scheduler->spawn(static fn(): mixed => $deferred->future()->awaitCommitted(), $source);
    $loop->defer(static function () use ($deferred, $reactor): void {
        $reactor->rejectClearCount = 2;
        $deferred->resolve('committed');
    });

    $scheduler->drive();
    expect($task->result())->toBe('committed')
        ->and($scheduler->activeTaskCount())->toBe(0);
    $scheduler->assertRetired();
    expect($loop->diagnostics()->timersActive)->toBe(0)
        ->and($source->token()->subscriptionCount())->toBe(0);
});

it('uses one bounded timer wake when an already committed future cannot defer its scheduler drain', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $scheduler = new FiberScheduler($loop, new CoroutinePolicy());
    $deferred = $scheduler->deferred();
    $task = $scheduler->spawn(static fn(): mixed => $deferred->future()->await(), new CancellationSource());

    $loop->run();
    $reactor->rejectNextDefer = true;
    $deferred->resolve('committed');
    expect($loop->diagnostics()->timersActive)->toBe(1);
    $loop->run();
    expect($task->result())->toBe('committed')
        ->and($scheduler->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('retains a committed wake when defer and timer admission fail and allows explicit host retry', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $runtime = new CoroutineRuntime($loop);
    $holder = new \ArrayObject(['deferred' => null]);
    /** @var \ArrayObject<string, \Infocyph\Runwire\Coroutine\Deferred|null> $holder */
    $task = $runtime->attachRequest(
        \Infocyph\Runwire\RequestContext::standalone('wake-recovery'),
        static function (CoroutineScope $scope) use ($holder): mixed {
            $deferred = $scope->deferred();
            $holder['deferred'] = $deferred;

            return $deferred->future()->await();
        },
    );
    $loop->run();
    $deferred = $holder['deferred'];
    \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Coroutine\Deferred::class, $deferred);
    $reactor->rejectNextDefer = true;
    $reactor->rejectNextAfter = true;
    $deferred->resolve('retained');
    expect($runtime->diagnostics()->readyQueueDepth)->toBe(1)
        ->and($runtime->activeTaskCount())->toBe(1);

    $runtime->recoverPendingWork();
    $runtime->recoverPendingWork();
    $loop->run();
    expect($task->result())->toBe('retained')
        ->and($runtime->activeTaskCount())->toBe(0)
        ->and($runtime->diagnostics()->requestScopesActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});
