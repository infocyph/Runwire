<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use ArrayObject;
use Fiber;
use Infocyph\Runwire\Coroutine\CoroutinePolicy;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Enum\TaskState;
use Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException;
use Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException;
use Infocyph\Runwire\Coroutine\Exception\FutureCompletedException;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\AdmissionPolicy;
use Infocyph\Runwire\Runtime\ApplicationLifecycle;
use Infocyph\Runwire\Runtime\ApplicationLifecycleHooks;
use Infocyph\Runwire\Runtime\CoroutineRequestHandler;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\Runtime\RequestResetterInterface;
use Infocyph\Runwire\RuntimeContext;
use LogicException;
use RuntimeException;
use WeakReference;

it('schedules tasks FIFO and yields without recursive Fiber resume', function (): void {
    $runtime = new CoroutineRuntime();
    $order = [];

    $result = $runtime->run(function (CoroutineScope $scope) use (&$order): array {
        $left = $scope->spawn(function () use ($scope, &$order): int {
            $order[] = 'left-1';
            $scope->yieldNow();
            $order[] = 'left-2';

            return 10;
        });
        $right = $scope->spawn(function () use (&$order): int {
            $order[] = 'right';

            return 20;
        });

        return [$left->await(), $right->await()];
    });

    expect($result)->toBe([10, 20])
        ->and($order)->toBe(['left-1', 'right', 'left-2']);
});

it('supports multiple future waiters and preserves false and null payloads', function (): void {
    $runtime = new CoroutineRuntime();

    $result = $runtime->run(function (CoroutineScope $scope): array {
        $falseDeferred = $scope->deferred();
        $nullDeferred = $scope->deferred();
        $left = $scope->spawn(fn(): mixed => $falseDeferred->future()->await());
        $right = $scope->spawn(fn(): mixed => $falseDeferred->future()->await());
        $null = $scope->spawn(fn(): mixed => $nullDeferred->future()->await());
        $scope->spawn(function () use ($falseDeferred, $nullDeferred): void {
            $falseDeferred->resolve(false);
            $nullDeferred->resolve(null);
        });

        return [$left->await(), $right->await(), $null->await()];
    });

    expect($result)->toBe([false, false, null]);
});

it('rejects a future exactly once and propagates the original exception', function (): void {
    $runtime = new CoroutineRuntime();

    $result = $runtime->run(function (CoroutineScope $scope): string {
        $deferred = $scope->deferred();
        $task = $scope->spawn(fn(): mixed => $deferred->future()->await());
        $scope->spawn(static function () use ($deferred): void {
            $deferred->reject(new RuntimeException('future-failed'));
        });

        try {
            $task->await();
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toBe('future-failed');
        }

        expect(fn() => $deferred->resolve('late'))->toThrow(FutureCompletedException::class);

        return 'handled';
    });

    expect($result)->toBe('handled');
});

it('cancels a suspended task cooperatively and executes Fiber cleanup', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $cleaned = false;

    $reason = $runtime->run(function (CoroutineScope $scope) use (&$cleaned): CancellationReason {
        $task = $scope->spawn(function () use ($scope, &$cleaned): void {
            try {
                $scope->sleep(30.0);
            } finally {
                $cleaned = true;
            }
        });
        $scope->yieldNow();
        $task->cancel(CancellationReason::WORKER_SHUTDOWN);

        try {
            $task->await();
        } catch (CancelledException $error) {
            return $error->reason;
        }

        throw new LogicException('Expected the task to be cancelled.');
    });

    expect($reason)->toBe(CancellationReason::WORKER_SHUTDOWN)
        ->and($cleaned)->toBeTrue()
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('waits for real stream readability and unregisters the watcher', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Unable to create a local stream pair.');
    }

    [$left, $right] = $pair;
    stream_set_blocking($left, false);
    stream_set_blocking($right, false);
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);

    try {
        $payload = $runtime->run(function (CoroutineScope $scope) use ($left, $right): string {
            $reader = $scope->spawn(function () use ($scope, $left): string {
                $scope->waitReadable($left);

                return (string) fread($left, 1);
            });
            $scope->spawn(function () use ($scope, $right): void {
                $scope->yieldNow();
                fwrite($right, 'x');
            });

            return $reader->await();
        });

        expect($payload)->toBe('x')
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        fclose($left);
        fclose($right);
    }
});

it('captures pre-cancellation deadlock diagnostics and retires suspended tasks for reuse', function (): void {
    $runtime = new CoroutineRuntime();
    $failure = null;

    try {
        $runtime->run(function (CoroutineScope $scope): mixed {
            $future = $scope->deferred()->future();
            $child = $scope->spawn(static fn(): mixed => $future->await());

            return $child->await();
        });
    } catch (CoroutineDeadlockException $error) {
        $failure = $error;
    }

    \PHPUnit\Framework\Assert::assertInstanceOf(CoroutineDeadlockException::class, $failure);
    $snapshot = $failure->diagnostics();
    \PHPUnit\Framework\Assert::assertNotNull($snapshot);
    expect($failure->liveTasks)->toBe(2)
        ->and($snapshot->activeTasks)->toBe(2)
        ->and($snapshot->suspendedTasks)->toBe(2)
        ->and($snapshot->runnableTasks)->toBe(0)
        ->and($snapshot->readyQueueDepth)->toBe(0)
        ->and($snapshot->loopTimersActive)->toBe(0)
        ->and($snapshot->loopReadWatchers)->toBe(0)
        ->and($snapshot->loopWriteWatchers)->toBe(0)
        ->and($runtime->activeTaskCount())->toBe(0)
        ->and($runtime->run(static fn(): int => 42))->toBe(42)
        ->and($snapshot->activeTasks)->toBe(2)
        ->and((new CoroutineDeadlockException(1))->diagnostics())->toBeNull();
});

it('enforces the configured live task bound including the root task', function (): void {
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(
        maxTasks: 2,
        maxReadyBacklog: 2,
    ));

    expect(function () use ($runtime): void {
        $runtime->run(function (CoroutineScope $scope): void {
            $scope->spawn(function () use ($scope): void {
                $scope->yieldNow();
            });
            $scope->spawn(static function (): void {});
        });
    })->toThrow(CoroutineOverflowException::class);
});


it('reports bounded scheduling pressure before suspension and after retirement', function (): void {
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(
        maxTasks: 3,
        maxReadyBacklog: 3,
        maxResumesPerTick: 1,
    ));

    $runtime->run(function (CoroutineScope $scope) use ($runtime): void {
        $deferred = $scope->deferred();
        $left = $scope->spawn(static fn(): mixed => $deferred->future()->await());
        $right = $scope->spawn(static fn(): mixed => $deferred->future()->await());

        $queued = $runtime->diagnostics();
        expect($queued->activeTasks)->toBe(3)
            ->and($queued->runnableTasks)->toBe(3)
            ->and($queued->readyQueueDepth)->toBe(2)
            ->and($queued->maxTasks)->toBe(3)
            ->and($queued->maxReadyBacklog)->toBe(3)
            ->and($queued->maxResumesPerTick)->toBe(1);
        expect(fn() => $scope->spawn(static function (): void {}))->toThrow(CoroutineOverflowException::class);

        $scope->yieldNow();
        $waiting = $runtime->diagnostics();
        expect($waiting->activeTasks)->toBe(3)
            ->and($waiting->suspendedTasks)->toBe(2)
            ->and($waiting->runnableTasks)->toBe(1)
            ->and($waiting->readyQueueDepth)->toBe(0)
            ->and($waiting->readyQueueMaxDepth)->toBe(3);

        $deferred->resolve('ready');
        expect($left->await())->toBe('ready')
            ->and($right->await())->toBe('ready')
            ->and($queued->readyQueueDepth)->toBe(2);
    });

    $retired = $runtime->diagnostics();
    expect($retired->activeTasks)->toBe(0)
        ->and($retired->runnableTasks)->toBe(0)
        ->and($retired->suspendedTasks)->toBe(0)
        ->and($retired->readyQueueDepth)->toBe(0)
        ->and($retired->readyQueueMaxDepth)->toBe(3)
        ->and($retired->spawnedTotal)->toBe(3)
        ->and($retired->completedTotal)->toBe(3)
        ->and($retired->resumesTotal)->toBeGreaterThanOrEqual(6);
});

it('does not start a nested event loop on the same coroutine runtime', function (): void {
    $runtime = new CoroutineRuntime();

    $result = $runtime->run(function (CoroutineScope $scope) use ($runtime): string {
        expect(fn() : mixed => $runtime->run(static fn(): null => null))
            ->toThrow(LogicException::class);
        $task = $scope->spawn(static fn(): string => 'still-running');

        return $task->await();
    });

    expect($result)->toBe('still-running');
});

it('exposes terminal task state without retaining it in the scheduler registry', function (): void {
    $runtime = new CoroutineRuntime();
    $task = null;

    $runtime->run(function (CoroutineScope $scope) use (&$task): void {
        $task = $scope->spawn(static fn(): int => 42);
        expect($task->await())->toBe(42);
    });
    \PHPUnit\Framework\Assert::assertNotNull($task);

    expect($task->state())->toBe(TaskState::COMPLETED)
        ->and($task->result())->toBe(42);
});


it('runs multiple attached request scopes on one externally owned loop', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $events = [];

    $left = $runtime->attachRequest(
        RequestContext::standalone('attached-left'),
        function (CoroutineScope $scope) use (&$events): string {
            $events[] = 'left-start';
            $scope->sleep(0.002);
            $events[] = 'left-end';

            return 'left';
        },
    );
    $right = $runtime->attachRequest(
        RequestContext::standalone('attached-right'),
        function (CoroutineScope $scope) use (&$events): string {
            $events[] = 'right-start';
            $scope->yieldNow();
            $events[] = 'right-end';

            return 'right';
        },
    );
    $loop->defer(static function () use (&$events): void {
        $events[] = 'loop-work';
    });

    expect($runtime->diagnostics()->requestScopesActive)->toBe(2);

    $loop->run();

    expect($left->result())->toBe('left')
        ->and($right->result())->toBe('right')
        ->and($events)->toContain('left-start', 'right-start', 'loop-work', 'right-end', 'left-end')
        ->and($runtime->diagnostics()->requestScopesActive)->toBe(0)
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('propagates request cancellation into an attached scope without nested loop driving', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $context = RequestContext::standalone('attached-cancel');
    $cleaned = false;

    $task = $runtime->attachRequest(
        $context,
        function (CoroutineScope $scope) use (&$cleaned): void {
            try {
                $scope->sleep(30.0);
            } finally {
                $cleaned = true;
            }
        },
    );
    $loop->delay(0.002, static function () use ($context): void {
        $context->cancel(CancellationReason::TRANSPORT_CANCELLED);
    });

    $loop->run();

    expect($task->state())->toBe(TaskState::CANCELLED)
        ->and($cleaned)->toBeTrue()
        ->and($runtime->diagnostics()->requestScopesActive)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('rejects standalone loop driving while attached request scopes are active', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $task = $runtime->attachRequest(
        RequestContext::standalone('attached-ownership'),
        static function (CoroutineScope $scope): void {
            $scope->sleep(0.002);
        },
    );

    expect(fn () : mixed => $runtime->run(static fn(): null => null))
        ->toThrow(LogicException::class, 'cannot drive a loop with attached request scopes');

    $loop->run();

    expect($task->state())->toBe(TaskState::COMPLETED);
});

it('attaches coroutine request handlers to an externally owned native loop', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime();
    $events = [];
    $handler = new CoroutineRequestHandler(
        $runtime,
        static function (HttpRequest $request, $writer, CoroutineScope $scope) use (&$events): void {
            $events[] = 'request-start';
            $scope->sleep(0.002);
            $events[] = 'request-end';
            $writer->end($request->target);
        },
    );
    $handler->attachLoop($loop);
    $request = new HttpRequest(
        method: 'GET',
        target: '/attached-handler',
        version: ProtocolVersion::HTTP_1_1,
        headers: new Headers(),
        body: new BufferedRequestBody(''),
    );
    $body = '';
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (string $chunk) use (&$body): void {
            $body .= $chunk;
        },
        static function (): void {},
        1_024,
    );

    $handler($request, $writer);
    $loop->defer(static function () use (&$events): void {
        $events[] = 'loop-work';
    });

    expect($writer->isEnded())->toBeFalse();

    $loop->run();

    expect($writer->isEnded())->toBeTrue()
        ->and($body)->toBe('/attached-handler')
        ->and($events)->toContain('request-start', 'loop-work', 'request-end');
});

it('retains attached coroutine handler failure for lifecycle finalization', function (): void {
    $loop = new SelectLoop();
    $handler = new CoroutineRequestHandler(
        new CoroutineRuntime(),
        static function (HttpRequest $request, $writer, CoroutineScope $scope): void {
            unset($request, $writer);
            $scope->yieldNow();

            throw new RuntimeException('attached handler failed');
        },
    );
    $handler->attachLoop($loop);
    $request = new HttpRequest(
        method: 'GET',
        target: '/attached-failure',
        version: ProtocolVersion::HTTP_1_1,
        headers: new Headers(),
        body: new BufferedRequestBody(''),
    );
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function (): void {},
        1_024,
    );

    $handler($request, $writer);
    $loop->run();

    expect($request->context->cancellation->reason())->toBeNull()
        ->and($request->context->ownedWorkFailure())->toBeInstanceOf(RuntimeException::class)
        ->and($request->context->ownedWorkFailure()?->getMessage())->toBe('attached handler failed');
});


it('preserves configured coroutine policy when binding a request handler to the native loop', function (): void {
    $loop = new SelectLoop();
    $handler = new CoroutineRequestHandler(
        new CoroutineRuntime(policy: new CoroutinePolicy(maxTasks: 1, maxReadyBacklog: 1)),
        static function (HttpRequest $request, $writer, CoroutineScope $scope): void {
            unset($request, $writer);
            $scope->spawn(static function (): void {});
        },
    );
    $handler->attachLoop($loop);
    $request = new HttpRequest(
        method: 'GET',
        target: '/attached-policy',
        version: ProtocolVersion::HTTP_1_1,
        headers: new Headers(),
        body: new BufferedRequestBody(''),
    );
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function (): void {},
        1_024,
    );

    $handler($request, $writer);
    $loop->run();

    expect($request->context->cancellation->reason())->toBeNull()
        ->and($request->context->ownedWorkFailure())->toBeInstanceOf(CoroutineOverflowException::class);
});


it('keeps request state and admission until attached coroutine root and children settle', function (): void {
    $loop = new SelectLoop();
    $events = [];
    $state = new ArrayObject(['resets' => 0]);
    $handler = new CoroutineRequestHandler(
        new CoroutineRuntime(),
        static function (HttpRequest $request, $writer, CoroutineScope $scope) use (&$events): void {
            $request->context->setAttribute('tenant', 'A');
            $scope->spawn(function () use ($scope, $request, &$events): void {
                $scope->sleep(0.005);
                $events[] = [
                    'child-after-wait',
                    'completed' => $request->context->completed(),
                    'tenant' => $request->context->attribute('tenant'),
                ];
            });
            $writer->end('ok');
            $events[] = [
                'after-end',
                'completed' => $request->context->completed(),
                'tenant' => $request->context->attribute('tenant'),
            ];
        },
    );
    $handler->attachLoop($loop);
    $lifecycle = new ApplicationLifecycle(
        $handler,
        RuntimeContext::standalone(),
        hooks: new ApplicationLifecycleHooks(resetters: [
            new class($state) implements RequestResetterInterface {
                /** @param ArrayObject<string,int> $state */
                public function __construct(private readonly ArrayObject $state) {}

                #[\Override]
                public function reset(RequestContext $context): void
                {
                    expect($context->attribute('tenant'))->toBe('A');
                    $this->state['resets'] = $this->state['resets'] + 1;
                }
            },
        ]),
        admission: new AdmissionPolicy(maxActiveRequests: 1),
    );
    $request = new HttpRequest(
        method: 'GET',
        target: '/attached-lifetime',
        version: ProtocolVersion::HTTP_1_1,
        headers: new Headers(),
        body: new BufferedRequestBody(''),
    );
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function (): void {},
        1_024,
    );

    $lifecycle->handle($request, $writer);

    expect($request->context->completed())->toBeFalse()
        ->and($state['resets'])->toBe(0);

    $rejected = [];
    $lifecycle->handle(
        new HttpRequest(
            method: 'GET',
            target: '/blocked',
            version: ProtocolVersion::HTTP_1_1,
            headers: new Headers(),
            body: new BufferedRequestBody(''),
        ),
        new CallbackResponseWriter(
            static function (int $status) use (&$rejected): void {
                $rejected[] = $status;
            },
            static function (): void {},
            static function (): void {},
            1_024,
        ),
    );

    expect($rejected)->toBe([503]);

    $loop->delay(0.1, static function () use ($loop): void {
        $loop->stop();
    });
    $loop->run();

    expect($events)->toBe([
        ['after-end', 'completed' => false, 'tenant' => 'A'],
        ['child-after-wait', 'completed' => false, 'tenant' => 'A'],
    ])->and($request->context->completed())->toBeTrue()
        ->and($request->context->attribute('tenant'))->toBeNull()
        ->and($state['resets'])->toBe(1);
});

it('records attached coroutine failure after response output before final cleanup', function (): void {
    $loop = new SelectLoop();
    $failure = new RuntimeException('late attached failure');
    $state = new ArrayObject(['resets' => 0]);
    $handler = new CoroutineRequestHandler(
        new CoroutineRuntime(),
        static function (HttpRequest $request, $writer, CoroutineScope $scope) use ($failure): void {
            $request->context->setAttribute('tenant', 'A');
            $writer->end('committed');
            $scope->yieldNow();

            throw $failure;
        },
    );
    $handler->attachLoop($loop);
    $lifecycle = new ApplicationLifecycle(
        $handler,
        RuntimeContext::standalone(),
        hooks: new ApplicationLifecycleHooks(resetters: [
            new class($state) implements RequestResetterInterface {
                /** @param ArrayObject<string,int> $state */
                public function __construct(private readonly ArrayObject $state) {}

                #[\Override]
                public function reset(RequestContext $context): void
                {
                    expect($context->attribute('tenant'))->toBe('A');
                    $this->state['resets'] = $this->state['resets'] + 1;
                }
            },
        ]),
    );
    $request = new HttpRequest(
        method: 'GET',
        target: '/late-failure',
        version: ProtocolVersion::HTTP_1_1,
        headers: new Headers(),
        body: new BufferedRequestBody(''),
    );

    $lifecycle->handle(
        $request,
        new CallbackResponseWriter(
            static function (): void {},
            static function (): void {},
            static function (): void {},
            1_024,
        ),
    );

    $loop->run();

    expect($request->context->completed())->toBeTrue()
        ->and($state['resets'])->toBe(1)
        ->and($request->context->ownedWorkFailure())->toBeNull();
});

it('delivers terminal future notifications to every waiter despite a throwing observer', function (): void {
    $runtime = new CoroutineRuntime();
    $results = $runtime->run(function (CoroutineScope $scope): array {
        $resolved = $scope->deferred();
        $rejected = $scope->deferred();
        $order = [];
        $resolvedFuture = $resolved->future();
        $failedFuture = $rejected->future();

        $resolvedFuture->subscribe(static function () use (&$order): void {
            $order[] = 'resolve-first';
            throw new RuntimeException('observer failed after resolution');
        });
        $resolvedFuture->subscribe(static function () use (&$order): void {
            $order[] = 'resolve-second';
        });
        $failedFuture->subscribe(static function () use (&$order): void {
            $order[] = 'reject-first';
            throw new RuntimeException('observer failed after rejection');
        });
        $failedFuture->subscribe(static function () use (&$order): void {
            $order[] = 'reject-second';
        });

        $resolved->resolve('settled');
        $original = new RuntimeException('expected-rejection');
        $rejected->reject($original);
        expect($resolvedFuture->result())->toBe('settled');
        expect(fn() => $resolved->reject(new RuntimeException('late-error')))->toThrow(FutureCompletedException::class);
        expect(fn() : mixed => $failedFuture->result())->toThrow(RuntimeException::class, 'expected-rejection');
        expect(fn() => $rejected->resolve('late-success'))->toThrow(FutureCompletedException::class);

        return $order;
    });

    expect($results)->toBe(['resolve-first', 'resolve-second', 'reject-first', 'reject-second']);
});


it('resumes every Fiber awaiting a future even when an earlier observer throws', function (): void {
    $runtime = new CoroutineRuntime();
    $values = $runtime->run(static function (CoroutineScope $scope): array {
        $deferred = $scope->deferred();
        $future = $deferred->future();
        $future->subscribe(static function (): void {
            throw new RuntimeException('ignored notification failure');
        });
        $first = $scope->spawn(static fn(): mixed => $future->await());
        $second = $scope->spawn(static fn(): mixed => $future->await());
        $scope->spawn(static function () use ($deferred): void {
            $deferred->resolve(42);
        });

        return [$first->await(), $second->await()];
    });

    expect($values)->toBe([42, 42])
        ->and($runtime->activeTaskCount())->toBe(0);
});


it('inherits the protocol request deadline in attached root and child fibers', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $context = RequestContext::create(
        RuntimeContext::standalone(),
        new RequestExecutionPolicy(maxExecutionSeconds: 0.08),
        'protocol-deadline',
    );
    $childCleanup = false;

    $task = $runtime->attachRequest(
        $context,
        static function (CoroutineScope $scope) use (&$childCleanup): void {
            $scope->spawn(static function () use ($scope, &$childCleanup): void {
                try {
                    $scope->sleep(5.0);
                } finally {
                    $childCleanup = true;
                }
            });
            $scope->yieldNow();
            $scope->sleep(5.0);
        },
    );

    try {
        $loop->run();
        expect($task->state())->toBe(TaskState::CANCELLED)
            ->and($childCleanup)->toBeTrue()
            ->and($runtime->diagnostics()->requestScopesActive)->toBe(0)
            ->and($runtime->activeTaskCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
    } finally {
        $context->complete();
    }
});

it('resumes cooperative wait and writable tasks without manufacturing a scheduler payload', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Local stream pair unavailable.');
    }
    [$left, $right] = $pair;
    stream_set_blocking($left, false);
    stream_set_blocking($right, false);
    $runtime = new CoroutineRuntime();

    try {
        $done = $runtime->run(function (CoroutineScope $scope) use ($left): array {
            $scope->sleep(0.001);
            $scope->waitWritable($left);
            $scope->yieldNow();

            return ['completed', 'writable'];
        });
        expect($done)->toBe(['completed', 'writable']);
    } finally {
        fclose($left);
        fclose($right);
    }
});

it('maps input in order using at most the configured number of structured workers', function (): void {
    $runtime = new CoroutineRuntime();
    $active = 0;
    $peak = 0;
    $result = $runtime->run(static function (CoroutineScope $scope) use (&$active, &$peak): array {
        return $scope->map([4, 1, 3, 2, 5], static function (int $value) use ($scope, &$active, &$peak): int {
            ++$active;
            $peak = max($peak, $active);
            try {
                $scope->yieldNow();

                return $value * 2;
            } finally {
                --$active;
            }
        }, concurrency: 2);
    });

    expect($result)->toBe([8, 2, 6, 4, 10])
        ->and($peak)->toBe(2)
        ->and($active)->toBe(0)
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('joins map workers after failure and rejects invalid map bounds', function (): void {
    $runtime = new CoroutineRuntime();
    $active = 0;
    $started = 0;

    $runtime->run(static function (CoroutineScope $scope): void {
        expect($scope->map([], static fn(int $value): int => $value))->toBe([])
            ->and(fn() => $scope->map([1], static fn(int $value): int => $value, concurrency: 0))->toThrow(\InvalidArgumentException::class);
    });

    expect(static function () use ($runtime, &$active, &$started): void {
        $runtime->run(static function (CoroutineScope $scope) use (&$active, &$started): array {
            return $scope->map([1, 2, 3, 4], static function (int $value) use ($scope, &$active, &$started): int {
                ++$active;
                ++$started;
                try {
                    $scope->yieldNow();
                    if ($value === 1) {
                        throw new RuntimeException('map worker failed');
                    }
                    $scope->yieldNow();

                    return $value;
                } finally {
                    --$active;
                }
            }, concurrency: 2);
        });
    })->toThrow(RuntimeException::class, 'map worker failed');
    expect($started)->toBeGreaterThanOrEqual(2)
        ->and($active)->toBe(0)
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('returns the first race outcome only after the losing worker is cleaned up', function (): void {
    $runtime = new CoroutineRuntime();
    $cleaned = false;

    $result = $runtime->run(static function (CoroutineScope $scope) use (&$cleaned): mixed {
        return $scope->race([
            static function () use ($scope, &$cleaned): string {
                try {
                    $scope->sleep(5.0);

                    return 'late';
                } finally {
                    $cleaned = true;
                }
            },
            static function () use ($scope): string {
                $scope->yieldNow();

                return 'winner';
            },
        ]);
    });

    expect($result)->toBe('winner')
        ->and($cleaned)->toBeTrue()
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('propagates the first rejected race outcome and cancels the other workers', function (): void {
    $runtime = new CoroutineRuntime();
    $cleaned = false;
    expect(static function () use ($runtime, &$cleaned): void {
        $runtime->run(static function (CoroutineScope $scope) use (&$cleaned): mixed {
            return $scope->race([
                static function () use ($scope, &$cleaned): int {
                    try {
                        $scope->sleep(5.0);

                        return 1;
                    } finally {
                        $cleaned = true;
                    }
                },
                static function (): never {
                    throw new RuntimeException('first race failure');
                },
            ]);
        });
    })->toThrow(RuntimeException::class, 'first race failure');

    expect($cleaned)->toBeTrue()
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('keeps the first settled race value when two already running callbacks finish', function (): void {
    $runtime = new CoroutineRuntime();
    $result = $runtime->run(static function (CoroutineScope $scope): mixed {
        return $scope->race([
            static function () use ($scope): string {
                $scope->yieldNow();

                return 'first';
            },
            static function () use ($scope): string {
                $scope->yieldNow();

                return 'second';
            },
        ]);
    });

    expect($result)->toBe('first')
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('aggregates all unhandled child failures in spawn order rather than completion order', function (): void {
    $runtime = new CoroutineRuntime();
    $failure = null;
    try {
        $runtime->run(static function (CoroutineScope $scope): void {
            $scope->group(static function (CoroutineScope $group): void {
                $group->spawn(static function () use ($group): never {
                    $group->yieldNow();
                    throw new RuntimeException('first spawned');
                });
                $group->spawn(static function (): never {
                    throw new RuntimeException('second spawned');
                });
            }, failureMode: \Infocyph\Runwire\Coroutine\Enum\TaskGroupFailureMode::COLLECT_ALL);
        });
    } catch (\Infocyph\Runwire\Coroutine\Exception\TaskGroupException $error) {
        $failure = $error;
    }
    \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Coroutine\Exception\TaskGroupException::class, $failure);
    expect(array_map(static fn(\Throwable $error): string => $error->getMessage(), $failure->failures()))
        ->toBe(['first spawned', 'second spawned'])
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('does not retain a closed structured scope through a retained completed child task', function (): void {
    $runtime = new CoroutineRuntime();
    $reference = null;
    $child = $runtime->run(static function (CoroutineScope $scope) use (&$reference): \Infocyph\Runwire\Coroutine\Task {
        $reference = WeakReference::create($scope);
        $task = $scope->spawn(static fn(): int => 42);
        $task->await();

        return $task;
    });
    gc_collect_cycles();
    \PHPUnit\Framework\Assert::assertInstanceOf(WeakReference::class, $reference);
    expect($reference->get())->toBeNull()
        ->and($child->result())->toBe(42)
        ->and($runtime->activeTaskCount())->toBe(0);
});

it('releases the attached completion consumer even when a completed task handle is retained', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    /** @var ArrayObject<string, int> $consumer */
    $consumer = new ArrayObject(['calls' => 0]);
    $reference = WeakReference::create($consumer);
    $calls = 0;
    $task = $runtime->attachRequest(
        RequestContext::standalone('retired-completion-consumer'),
        static fn(): int => 42,
        static function (\Infocyph\Runwire\Coroutine\Task $completed) use ($consumer, &$calls): void {
            expect($completed->isComplete())->toBeTrue();
            $consumer['calls'] = 1;
            ++$calls;
        },
    );
    unset($consumer);
    $loop->run();
    gc_collect_cycles();

    expect($reference->get())->toBeNull()
        ->and($task->result())->toBe(42)
        ->and($calls)->toBe(1)
        ->and($runtime->diagnostics()->requestScopesActive)->toBe(0);
});
