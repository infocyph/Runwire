<?php

declare(strict_types=1);

use Infocyph\Runwire\Exception\SupervisorException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Supervisor\Enum\RestartBudgetMode;
use Infocyph\Runwire\Supervisor\Enum\SupervisorEventType;
use Infocyph\Runwire\Supervisor\Enum\WorkerExitReason;
use Infocyph\Runwire\Supervisor\Internal\SignalBridge;
use Infocyph\Runwire\Supervisor\RestartPolicy;
use Infocyph\Runwire\Supervisor\Supervisor;
use Infocyph\Runwire\Supervisor\SupervisorEvent;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerGroup;

it('reserves independent crash restart budgets for four worker slots', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $attempts = [];
    $ready = [];
    $supervisor->onEvent(static function (SupervisorEvent $event) use (&$attempts, &$ready): void {
        if ($event->slot === null) {
            return;
        }
        if ($event->type === SupervisorEventType::WORKER_RESTART_SCHEDULED) {
            $attempts[$event->slot] = ($attempts[$event->slot] ?? 0) + 1;
        }
        if ($event->type === SupervisorEventType::WORKER_READY) {
            $ready[$event->slot] = true;
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'slot-budget',
        count: 4,
        factory: static function (WorkerContext $context) use (&$attempts): void {
            if (($attempts[$context->slot] ?? 0) === 0) {
                throw new RuntimeException('intentional first failure');
            }
            $context->ready();
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        restartPolicy: new RestartPolicy(
            maxRestarts: 1,
            initialBackoffSeconds: 0.0,
            maxBackoffSeconds: 0.0,
            budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE,
        ),
        automaticReady: false,
        shutdownTimeoutSeconds: 0.2,
    ));

    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    $poll = $loop->repeat(0.005, static function () use ($supervisor, &$ready): void {
        if (count($ready) === 4) {
            $supervisor->stop();
        }
    });
    try {
        $supervisor->run();
        ksort($attempts);
        expect($attempts)->toBe([1, 1, 1, 1])
            ->and($ready)->toHaveCount(4)
            ->and($supervisor->status()->workerCount)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
        $loop->cancel($poll);
    }
});

it('resets only the consecutive budget after a current worker cleanly self-recycles', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $spawns = 0;
    $restarts = [];
    $readyAfterRecycle = false;
    $supervisor->onEvent(static function (SupervisorEvent $event) use (&$spawns, &$restarts, &$readyAfterRecycle): void {
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            ++$spawns;
        }
        if ($event->type === SupervisorEventType::WORKER_RESTART_SCHEDULED) {
            $restarts[] = $event->restartCount;
        }
        if ($event->type === SupervisorEventType::WORKER_READY && $spawns === 4) {
            $readyAfterRecycle = true;
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'reset-budget',
        count: 1,
        factory: static function (WorkerContext $context) use (&$spawns): void {
            if ($spawns === 0 || $spawns === 2) {
                throw new RuntimeException('intentional crash');
            }
            $context->ready();
            if ($spawns === 1) {
                $context->requestRecycle();

                return;
            }
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        restartPolicy: new RestartPolicy(
            maxRestarts: 1,
            initialBackoffSeconds: 0.0,
            maxBackoffSeconds: 0.0,
            budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE,
        ),
        automaticReady: false,
        shutdownTimeoutSeconds: 0.2,
    ));

    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    $poll = $loop->repeat(0.005, static function () use ($supervisor, &$readyAfterRecycle): void {
        if ($readyAfterRecycle) {
            $supervisor->stop();
        }
    });
    try {
        $supervisor->run();
        expect($spawns)->toBe(4)
            ->and($restarts)->toBe([1, 2])
            ->and($readyAfterRecycle)->toBeTrue()
            ->and($supervisor->status()->workerCount)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
        $loop->cancel($poll);
    }
});

it('reports typed fatal slot exhaustion without resetting the budget on readiness', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $restarts = [];
    $supervisor->onEvent(static function (SupervisorEvent $event) use (&$restarts): void {
        if ($event->type === SupervisorEventType::WORKER_RESTART_SCHEDULED) {
            $restarts[] = $event->restartCount;
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'fatal-budget',
        count: 1,
        factory: static function (WorkerContext $context): void {
            $context->ready();

            throw new RuntimeException('intentional crash after ready');
        },
        restartPolicy: new RestartPolicy(
            maxRestarts: 1,
            initialBackoffSeconds: 0.0,
            maxBackoffSeconds: 0.0,
            budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE,
        ),
        automaticReady: false,
        shutdownTimeoutSeconds: 0.2,
    ));
    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    try {
        try {
            $supervisor->run();

            throw new LogicException('Expected fatal restart exhaustion.');
        } catch (SupervisorException $failure) {
            expect($failure->reason)->toBe(WorkerExitReason::RESTART_BUDGET_EXHAUSTED)
                ->and($failure->group)->toBe('fatal-budget')
                ->and($failure->slot)->toBe(0)
                ->and($failure->getMessage())->toBe('Restart budget exhausted for worker group "fatal-budget".');
        }
        expect($restarts)->toBe([1])
            ->and($supervisor->status()->workerCount)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
    }
});

it('preserves the existing supervisor exception constructor contract', function (): void {
    $cause = new RuntimeException('cause');
    $failure = new SupervisorException('legacy', 42, $cause);

    expect($failure->getMessage())->toBe('legacy')
        ->and($failure->getCode())->toBe(42)
        ->and($failure->getPrevious())->toBe($cause)
        ->and($failure->reason)->toBeNull()
        ->and($failure->group)->toBeNull()
        ->and($failure->slot)->toBeNull();
});

it('does not spawn workers when a starting observer stops the supervisor', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $spawned = 0;
    $supervisor->onEvent(static function (SupervisorEvent $event) use ($supervisor, &$spawned): void {
        if ($event->type === SupervisorEventType::SUPERVISOR_STARTING) {
            $supervisor->stop();
        }
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            ++$spawned;
        }
    });
    $supervisor->group(WorkerGroup::callbacks('stop-starting', 2, static function (): void {}));

    $supervisor->run();

    expect($spawned)->toBe(0)
        ->and($supervisor->status()->running)->toBeFalse()
        ->and($supervisor->status()->workerCount)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('preserves parent callback failure and restores signal ownership after draining children', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $failure = new RuntimeException('parent callback failed');
    $originalAsync = pcntl_async_signals();
    $originalTerm = pcntl_signal_get_handler(SIGTERM);
    $pids = [];
    $supervisor->onEvent(static function (SupervisorEvent $event) use ($loop, $failure, &$pids): void {
        if ($event->type === SupervisorEventType::WORKER_READY && $event->pid !== null) {
            $pids[] = $event->pid;
            $loop->defer(static function () use ($failure): void {
                throw $failure;
            });
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        'callback-failure',
        1,
        static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        shutdownTimeoutSeconds: 0.1,
    ));
    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    try {
        try {
            $supervisor->run();

            throw new LogicException('Expected original parent callback failure.');
        } catch (RuntimeException $caught) {
            expect($caught)->toBe($failure);
        }
        expect($pids)->toHaveCount(1)
            ->and(pcntl_async_signals())->toBe($originalAsync)
            ->and(pcntl_signal_get_handler(SIGTERM))->toBe($originalTerm)
            ->and($supervisor->status()->workerCount)->toBe(0)
            ->and($supervisor->status()->running)->toBeFalse();
        foreach ($pids as $pid) {
            expect(pcntl_waitpid($pid, $status, WNOHANG))->toBe(-1)
                ->and(pcntl_get_last_error())->toBe(PCNTL_ECHILD);
        }
    } finally {
        $loop->cancel($watchdog);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('cancels a reserved restart when a parent timer requests shutdown during backoff', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $spawns = 0;
    $pendingObserved = false;
    $supervisor->onEvent(static function (SupervisorEvent $event) use ($loop, $supervisor, &$spawns, &$pendingObserved): void {
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            ++$spawns;
        }
        if ($event->type === SupervisorEventType::WORKER_RESTART_SCHEDULED) {
            $loop->delay(0.01, static function () use ($supervisor, &$pendingObserved): void {
                $pendingObserved = $supervisor->status()->pendingRestartCount === 1;
                $supervisor->stop();
            });
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        'cancel-backoff',
        1,
        static function (): void {
            throw new RuntimeException('intentional startup failure');
        },
        restartPolicy: new RestartPolicy(
            maxRestarts: 2,
            initialBackoffSeconds: 0.5,
            maxBackoffSeconds: 0.5,
            budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE,
        ),
        shutdownTimeoutSeconds: 0.1,
    ));
    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    try {
        $supervisor->run();
        expect($pendingObserved)->toBeTrue()
            ->and($spawns)->toBe(1)
            ->and($supervisor->status()->pendingRestartCount)->toBe(0)
            ->and($supervisor->status()->workerCount)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
    }
    expect($loop->diagnostics()->timersActive)->toBe(0);
});

it('does not replace a cleanly recycled worker when its exit observer stops supervision', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $spawns = 0;
    $supervisor->onEvent(static function (SupervisorEvent $event) use ($supervisor, &$spawns): void {
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            ++$spawns;
        }
        if ($event->type === SupervisorEventType::WORKER_EXITED) {
            $supervisor->stop();
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        'stop-recycle',
        1,
        static function (WorkerContext $context): void {
            $context->requestRecycle();
        },
        restartPolicy: new RestartPolicy(maxRestarts: 0, budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE),
        shutdownTimeoutSeconds: 0.1,
    ));
    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    try {
        $supervisor->run();
        expect($spawns)->toBe(1)
            ->and($supervisor->status()->workerCount)->toBe(0)
            ->and($supervisor->status()->pendingRestartCount)->toBe(0)
            ->and($supervisor->status()->exitReasonCounts[WorkerExitReason::PLANNED_RECYCLE->value])->toBe(1);
    } finally {
        $loop->cancel($watchdog);
    }
    expect($loop->diagnostics()->timersActive)->toBe(0);
});

it('rejects worker timing that cannot be represented before creating a child', function (): void {
    $factory = static function (): void {};

    expect(fn () => WorkerGroup::callbacks('invalid-ready', 1, $factory, readyTimeoutSeconds: PHP_FLOAT_MAX))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => WorkerGroup::callbacks('invalid-shutdown', 1, $factory, shutdownTimeoutSeconds: PHP_FLOAT_MAX))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => WorkerGroup::callbacks(
            'invalid-restart',
            1,
            $factory,
            restartPolicy: new RestartPolicy(initialBackoffSeconds: PHP_FLOAT_MAX, maxBackoffSeconds: PHP_FLOAT_MAX),
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WorkerGroup::callbacks(
            'invalid-window',
            1,
            $factory,
            restartPolicy: new RestartPolicy(windowSeconds: PHP_FLOAT_MAX),
        ))->toThrow(InvalidArgumentException::class);
});

it('keeps the legacy restart budget shared across a worker group', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $scheduled = [];
    $supervisor->onEvent(static function (SupervisorEvent $event) use (&$scheduled): void {
        if ($event->type === SupervisorEventType::WORKER_RESTART_SCHEDULED) {
            $scheduled[] = $event->slot;
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        'group-budget',
        2,
        static function (): void {
            throw new RuntimeException('intentional startup failure');
        },
        restartPolicy: new RestartPolicy(maxRestarts: 1, initialBackoffSeconds: 0.5, maxBackoffSeconds: 0.5),
        shutdownTimeoutSeconds: 0.1,
    ));
    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    try {
        expect(fn () => $supervisor->run())->toThrow(SupervisorException::class, 'Restart budget exhausted')
            ->and($scheduled)->toHaveCount(1)
            ->and($supervisor->status()->pendingRestartCount)->toBe(0)
            ->and($supervisor->status()->workerCount)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
    }
});

it('keeps the current worker alive when its manual replacement exhausts a zero restart budget', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $spawns = 0;
    $originalPid = null;
    $replacementRejected = false;
    $supervisor->onEvent(static function (SupervisorEvent $event) use (
        $loop,
        $supervisor,
        &$spawns,
        &$originalPid,
        &$replacementRejected,
    ): void {
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            ++$spawns;
        }
        if ($event->type === SupervisorEventType::WORKER_READY && $spawns === 1) {
            $originalPid = $event->pid;
            $loop->defer(static function () use ($supervisor): void {
                if (!$supervisor->recycle('replacement-budget', 0)) {
                    throw new LogicException('Expected manual recycle to start.');
                }
            });
        }
        if ($event->type === SupervisorEventType::WORKER_EXITED && $spawns === 2 && $event->pid !== $originalPid) {
            $loop->defer(static function () use ($supervisor, &$replacementRejected, &$originalPid): void {
                $status = $supervisor->status();
                $replacementRejected = $status->workerCount === 1
                    && $status->workers[0]->pid === $originalPid
                    && $status->restartReasonCounts[WorkerExitReason::RESTART_BUDGET_EXHAUSTED->value] === 1;
                $supervisor->stop();
            });
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        'replacement-budget',
        1,
        static function (WorkerContext $context) use (&$spawns): void {
            if ($spawns !== 0) {
                throw new RuntimeException('intentional replacement startup failure');
            }

            $context->ready();
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        restartPolicy: new RestartPolicy(maxRestarts: 0, budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE),
        automaticReady: false,
        shutdownTimeoutSeconds: 0.1,
    ));
    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    try {
        $supervisor->run();
        expect($replacementRejected)->toBeTrue()
            ->and($spawns)->toBe(2)
            ->and($supervisor->status()->workerCount)->toBe(0)
            ->and($supervisor->status()->pendingRestartCount)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
    }
});

it('reconciles a pending replacement when its original worker exits during backoff', function (bool $originalSelfRecycles): void {
    $marker = tempnam(sys_get_temp_dir(), 'runwire-replacement-backoff-');
    \PHPUnit\Framework\Assert::assertIsString($marker);
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $predecessors = [];
    $restarts = [];
    $originalPid = null;
    $originalReapedBeforeRetry = false;
    $ready = null;
    $supervisor->onEvent(static function (SupervisorEvent $event) use (
        $loop,
        $supervisor,
        $marker,
        $originalSelfRecycles,
        &$predecessors,
        &$restarts,
        &$originalPid,
        &$originalReapedBeforeRetry,
        &$ready,
    ): void {
        $spawned = count($predecessors);
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            $predecessors[] = $event->replacesPid;
        }
        if ($event->type === SupervisorEventType::WORKER_RESTART_SCHEDULED) {
            $restarts[] = $event->restartCount;
            if ($spawned === 2) {
                file_put_contents($marker, 'retire-original');
            }
        }
        if ($event->type === SupervisorEventType::WORKER_EXITED && $event->pid === $originalPid) {
            $originalReapedBeforeRetry = $spawned === 2;
        }
        if ($event->type !== SupervisorEventType::WORKER_READY) {
            return;
        }
        if ($spawned === 1) {
            $originalPid = $event->pid;
            $loop->defer(static function () use ($supervisor): void {
                if (!$supervisor->recycle('replacement-backoff', 0)) {
                    throw new LogicException('Expected manual recycle to start.');
                }
            });
        } elseif ($spawned === 3 && !$originalSelfRecycles) {
            file_put_contents($marker, 'self-recycle');
        } else {
            $ready = $supervisor->status();
            $supervisor->stop();
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        'replacement-backoff',
        1,
        static function (WorkerContext $context) use ($marker, $originalSelfRecycles, &$predecessors): void {
            $spawned = count($predecessors);
            if ($spawned === 1 || (!$originalSelfRecycles && $spawned === 3)) {
                return;
            }
            $context->ready();
            $stage = match ($spawned) {
                0 => 'retire-original',
                2 => $originalSelfRecycles ? null : 'self-recycle',
                default => null,
            };
            while (!$context->stopping()) {
                if ($stage !== null && file_get_contents($marker) === $stage) {
                    if ($originalSelfRecycles || $spawned === 2) {
                        $context->requestRecycle();
                    }

                    return;
                }
                usleep(1_000);
            }
        },
        restartPolicy: new RestartPolicy(
            maxRestarts: 1,
            initialBackoffSeconds: 0.5,
            maxBackoffSeconds: 0.5,
            budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE,
        ),
        automaticReady: false,
        shutdownTimeoutSeconds: 0.1,
    ));
    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    try {
        $supervisor->run();
        expect($originalReapedBeforeRetry)->toBeTrue()
            ->and($ready?->workerCount)->toBe(1)
            ->and($ready?->pendingRestartCount)->toBe(0)
            ->and($restarts)->toBe($originalSelfRecycles ? [1] : [1, 2])
            ->and($predecessors)->toBe($originalSelfRecycles
                ? [null, $originalPid, null]
                : [null, $originalPid, null, null, null]);
    } finally {
        $loop->cancel($watchdog);
        unlink($marker);
    }
})->with(['clean incumbent recycle' => [true], 'unplanned incumbent exit' => [false]]);

it('treats unplanned normal completion as failure rather than silently recycling', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $supervisor->group(WorkerGroup::callbacks(
        'unplanned-return',
        1,
        static function (): void {},
        restartPolicy: new RestartPolicy(maxRestarts: 0, budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE),
        shutdownTimeoutSeconds: 0.1,
    ));
    $watchdog = $loop->delay(5.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    try {
        expect(fn () => $supervisor->run())->toThrow(SupervisorException::class, 'Restart budget exhausted')
            ->and($supervisor->status()->exitReasonCounts[WorkerExitReason::PLANNED_RECYCLE->value])->toBe(0)
            ->and($supervisor->status()->workerCount)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
    }
});

it('restores the exact original two-argument signal callback without wrapping it', function (): void {
    $loop = new SelectLoop();
    $outer = new SignalBridge($loop);
    $bridge = new SignalBridge($loop);
    $original = pcntl_signal_get_handler(SIGTERM);
    $originalAsync = pcntl_async_signals();
    $received = [];
    $handler = static function (int $signal, array $info) use (&$received): void {
        $received[] = [$signal, $info];
    };
    try {
        $outer->open(static function (): void {});
        expect(pcntl_signal(SIGTERM, $handler))->toBeTrue();
        try {
            $bridge->open(static function (): void {});
        } finally {
            $bridge->close();
        }
        expect(pcntl_signal_get_handler(SIGTERM))->toBe($handler)
            ->and(pcntl_async_signals())->toBeTrue()
            ->and($received)->toBe([])
            ->and($loop->diagnostics()->readWatchers)->toBe(1);
    } finally {
        $outer->close();
    }
    expect(pcntl_signal_get_handler(SIGTERM))->toBe($original)
        ->and(pcntl_async_signals())->toBe($originalAsync)
        ->and($loop->diagnostics()->readWatchers)->toBe(0);
});

it('enforces bounded crash-loop backoff on actual fork and reap cycles without retaining children or timers', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $spawns = [];
    $exits = [];
    $scheduled = [];
    $supervisor->onEvent(static function (SupervisorEvent $event) use (&$spawns, &$exits, &$scheduled): void {
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            $spawns[] = $event;
        } elseif ($event->type === SupervisorEventType::WORKER_EXITED) {
            $exits[] = $event;
        } elseif ($event->type === SupervisorEventType::WORKER_RESTART_SCHEDULED) {
            $scheduled[] = $event;
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'real-backoff',
        count: 1,
        factory: static function (): void {
            throw new RuntimeException('intentional crash-loop fixture');
        },
        restartPolicy: new RestartPolicy(
            maxRestarts: 4,
            initialBackoffSeconds: 0.02,
            maxBackoffSeconds: 0.08,
            budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE,
        ),
        automaticReady: false,
        shutdownTimeoutSeconds: 0.1,
    ));
    $watchdog = $loop->delay(5.0, static fn() => $supervisor->stop(true));
    try {
        expect($supervisor->run(...))->toThrow(SupervisorException::class, 'Restart budget exhausted');
        expect($spawns)->toHaveCount(5)
            ->and($exits)->toHaveCount(5)
            ->and($scheduled)->toHaveCount(4);
        foreach ([0.02, 0.04, 0.08, 0.08] as $index => $delay) {
            expect($scheduled[$index]->restartDelaySeconds)->toBe($delay)
                ->and($scheduled[$index]->restartCount)->toBe($index + 1)
                ->and($spawns[$index + 1]->atMonotonic - $exits[$index]->atMonotonic)
                ->toBeGreaterThanOrEqual($delay * 0.9);
        }
        foreach ($spawns as $index => $event) {
            expect($exits[$index]->pid)->toBe($event->pid)
                ->and($exits[$index]->exitReason)->toBe(WorkerExitReason::STARTUP_FAILURE);
        }
        expect($supervisor->status()->workerCount)->toBe(0)
            ->and($supervisor->status()->pendingRestartCount)->toBe(0);
    } finally {
        $loop->cancel($watchdog);
    }
    expect($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0);
});
