<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

require_once __DIR__ . '/Support/ProcessFixture.php';

use ArrayObject;
use Infocyph\Runwire\Exception\SupervisorException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Supervisor\RestartPolicy;
use Infocyph\Runwire\Supervisor\Supervisor;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use LogicException;
use RuntimeException;

it('starts multiple workers and reaps them during graceful shutdown', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $workerPids = [];
    $supervisor->onEvent(static function (\Infocyph\Runwire\Supervisor\SupervisorEvent $event) use (&$workerPids): void {
        if ($event->type === \Infocyph\Runwire\Supervisor\Enum\SupervisorEventType::WORKER_READY && $event->pid !== null) {
            $workerPids[] = $event->pid;
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'workers',
        count: 2,
        factory: static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        shutdownTimeoutSeconds: 0.1,
    ));

    $safety = $loop->delay(2.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    $loop->repeat(0.005, static function (int $timer) use ($loop, $safety, $supervisor, &$workerPids): void {
        if (count($workerPids) < 2) {
            return;
        }

        $loop->cancel($timer);
        $loop->cancel($safety);
        $supervisor->stop();
    });

    $supervisor->run();

    expect($supervisor->status()->workers)->toBe([]);

    expect($workerPids)->toHaveCount(2);
    foreach ($workerPids as $pid) {
        $status = 0;
        // Only this supervisor's children; other QA cases may still own PIDs.
        expect(pcntl_waitpid($pid, $status, WNOHANG))->toBe(-1)
            ->and(pcntl_get_last_error())->toBe(PCNTL_ECHILD);
    }
});

it('restarts a crashed worker within the configured restart budget', function (): void {
    $counter = tempnam(sys_get_temp_dir(), 'runwire-restart-');
    if ($counter === false) {
        throw new RuntimeException('Unable to allocate restart counter.');
    }

    file_put_contents($counter, '0');

    try {
        $loop = new SelectLoop();
        $supervisor = new Supervisor($loop);
        $supervisor->group(WorkerGroup::callbacks(
            name: 'restart',
            count: 1,
            factory: static function (WorkerContext $context) use ($counter): void {
                $stream = fopen($counter, 'c+');
                if ($stream === false) {
                    throw new RuntimeException('Unable to open restart counter.');
                }

                flock($stream, LOCK_EX);
                $raw = stream_get_contents($stream);
                $attempt = ((int) $raw) + 1;
                ftruncate($stream, 0);
                rewind($stream);
                fwrite($stream, (string) $attempt);
                fflush($stream);
                flock($stream, LOCK_UN);
                fclose($stream);

                if ($attempt === 1) {
                    throw new RuntimeException('intentional crash');
                }

                while (!$context->stopping()) {
                    usleep(1_000);
                }
            },
            restartPolicy: new RestartPolicy(
                maxRestarts: 3,
                windowSeconds: 1.0,
                initialBackoffSeconds: 0.001,
                maxBackoffSeconds: 0.01,
            ),
            shutdownTimeoutSeconds: 0.1,
        ));

        $safety = $loop->delay(0.5, static function () use ($supervisor): void {
            $supervisor->stop(true);
        });
        $loop->repeat(0.005, static function (int $timer) use ($counter, $loop, $safety, $supervisor): void {
            if ((int) file_get_contents($counter) < 2) {
                return;
            }

            $loop->cancel($timer);
            $loop->cancel($safety);
            $supervisor->stop();
        });

        $supervisor->run();

        expect((int) file_get_contents($counter))->toBeGreaterThanOrEqual(2);
    } finally {
        if (file_exists($counter)) {
            unlink($counter);
        }
    }
});

it('fails the supervisor when a worker exhausts its restart budget', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $supervisor->group(WorkerGroup::callbacks(
        name: 'failing',
        count: 1,
        factory: static function (): void {
            throw new RuntimeException('always fails');
        },
        restartPolicy: new RestartPolicy(
            maxRestarts: 1,
            windowSeconds: 1.0,
            initialBackoffSeconds: 0.0,
            maxBackoffSeconds: 0.0,
        ),
        shutdownTimeoutSeconds: 0.1,
    ));

    $supervisor->run();
})->throws(SupervisorException::class, 'Restart budget exhausted');

it('performs a rolling generation reload after replacement readiness', function (): void {
    $generations = tempnam(sys_get_temp_dir(), 'runwire-reload-');
    if ($generations === false) {
        throw new RuntimeException('Unable to allocate generation log.');
    }

    file_put_contents($generations, '');

    try {
        $loop = new SelectLoop();
        $supervisor = new Supervisor($loop);
        $supervisor->group(WorkerGroup::callbacks(
            name: 'reload',
            count: 1,
            factory: static function (WorkerContext $context) use ($generations): void {
                file_put_contents(
                    $generations,
                    $context->generation . PHP_EOL,
                    FILE_APPEND | LOCK_EX,
                );
                $context->ready();

                while (!$context->stopping()) {
                    usleep(1_000);
                }
            },
            automaticReady: false,
            readyTimeoutSeconds: 0.1,
            shutdownTimeoutSeconds: 0.1,
        ));

        $loop->delay(0.02, static function () use ($supervisor): void {
            $supervisor->reload();
        });
        $loop->delay(0.08, static function () use ($supervisor): void {
            $supervisor->stop();
        });

        $supervisor->run();

        $observed = file($generations, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        expect($observed)->toContain('1')->toContain('2');
    } finally {
        if (file_exists($generations)) {
            unlink($generations);
        }
    }
});

it('preserves an unrelated child exit status while reaping supervisor-owned workers', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $supervisor->group(WorkerGroup::callbacks(
        name: 'owned',
        count: 1,
        factory: static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        shutdownTimeoutSeconds: 0.2,
    ));
    $foreign = pcntl_fork();
    if ($foreign < 0) {
        throw new RuntimeException('Unable to fork unrelated child fixture.');
    }
    if ($foreign === 0) {
        pcntl_exec(PHP_BINARY, ['-r', 'exit(37);']);
        throw new RuntimeException('Unable to replace unrelated child fixture.');
    }
    $stop = $loop->delay(0.25, static function () use ($supervisor): void {
        $supervisor->stop();
    });

    try {
        $supervisor->run();
        $waited = pcntl_waitpid($foreign, $status);
        expect($waited)->toBe($foreign);
        $exitStatus = \Infocyph\Runwire\Tests\Support\waitStatus($status);
        expect(pcntl_wifexited($exitStatus))->toBeTrue()
            ->and(pcntl_wexitstatus($exitStatus))->toBe(37)
            ->and($supervisor->status()->workerCount)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $loop->cancel($stop);
        if (pcntl_waitpid($foreign, $cleanupStatus, WNOHANG) === 0) {
            posix_kill($foreign, SIGKILL);
            pcntl_waitpid($foreign, $cleanupStatus);
        }
    }
});

it('fails closed and drains remaining workers if one registered child was externally reaped', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $pids = [];
    $externallyReaped = false;
    $supervisor->onEvent(static function (\Infocyph\Runwire\Supervisor\SupervisorEvent $event) use (&$pids, &$externallyReaped): void {
        if ($event->type !== \Infocyph\Runwire\Supervisor\Enum\SupervisorEventType::WORKER_READY || $event->pid === null) {
            return;
        }
        $pids[] = $event->pid;
        if (count($pids) === 2) {
            posix_kill($pids[0], SIGKILL);
            $externallyReaped = pcntl_waitpid($pids[0], $status) === $pids[0];
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'owned',
        count: 2,
        factory: static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        shutdownTimeoutSeconds: 0.2,
    ));
    $watchdog = $loop->delay(2.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });

    try {
        expect(fn() => $supervisor->run())->toThrow(SupervisorException::class, 'Kernel child state diverged');
        expect($externallyReaped)->toBeTrue()
            ->and($pids)->toHaveCount(2)
            ->and($supervisor->status()->workerCount)->toBe(0);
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

it('exposes explicit supervisor and owned worker memory without changing ordinary status', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    if (PHP_OS_FAMILY !== 'Linux') {
        expect($supervisor->sampleProcessMemory())->toBeNull();

        return;
    }
    $supervisor->group(WorkerGroup::callbacks(
        name: 'memory-observation',
        count: 1,
        factory: static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        shutdownTimeoutSeconds: 0.1,
    ));
    $observed = false;
    $safety = $loop->delay(3.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });
    $loop->repeat(0.01, static function (int $timer) use ($loop, $supervisor, $safety, &$observed): void {
        $status = $supervisor->status();
        if ($status->readyWorkerCount !== 1) {
            return;
        }
        $sample = $supervisor->sampleProcessMemory();
        if ($sample === null) {
            return;
        }
        expect($sample['workers'])->toHaveCount(1)
            ->and($sample['total']['processCount'])->toBeGreaterThanOrEqual(2)
            ->and($sample['total']['pssBytes'])->toBeNull();
        $worker = $status->workers[0];
        $memory = $sample['workers'][$worker->pid] ?? null;
        \PHPUnit\Framework\Assert::assertIsArray($memory);
        expect($memory['rssBytes'])->toBeGreaterThan(0)
            ->and($sample['total']['rssBytes'])->toBeGreaterThanOrEqual($memory['rssBytes']);
        $observed = true;
        $loop->cancel($timer);
        $loop->cancel($safety);
        $supervisor->stop();
    });
    $supervisor->run();
    expect($observed)->toBeTrue();
});

it('exports optional periodic supervisor memory observations and isolates exporter failure through shutdown', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $samples = new ArrayObject();
    $probe = new \Infocyph\Runwire\Runtime\ProcessTreeMemoryProbe(static fn(): ?string => null);
    $supervisor->group(WorkerGroup::callbacks(
        name: 'memory-export',
        count: 1,
        factory: static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        shutdownTimeoutSeconds: 0.1,
    ));
    $safety = $loop->delay(2.0, static fn() => $supervisor->stop(true));
    $supervisor->observeProcessMemory(static function (?array $sample) use ($samples, $supervisor, $loop, $safety): void {
        $samples->append($sample);
        if ($samples->count() === 1) {
            throw new RuntimeException('Intentional exporter failure.');
        }
        $loop->cancel($safety);
        $supervisor->stop();
    }, 0.01, $probe);
    expect(fn() => $supervisor->observeProcessMemory(static function (): void {}))->toThrow(LogicException::class);
    $supervisor->run();
    expect($samples->getArrayCopy())->toBe([null, null])
        ->and($supervisor->processMemoryObserverFailures())->toBe(1)
        ->and($supervisor->status()->workers)->toBe([])
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('reaps every owned child if the supervisor shutdown fallback timer is rejected', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $supervisor = new Supervisor($loop);
    $pids = [];
    $supervisor->onEvent(static function (\Infocyph\Runwire\Supervisor\SupervisorEvent $event) use (&$pids): void {
        if ($event->type === \Infocyph\Runwire\Supervisor\Enum\SupervisorEventType::WORKER_SPAWNED && $event->pid !== null) {
            $pids[] = $event->pid;
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'shutdown-fault',
        count: 2,
        factory: static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        shutdownTimeoutSeconds: 0.1,
    ));
    $loop->defer(static function () use ($reactor, $supervisor): void {
        $reactor->rejectRepeatIn = 1;
        $supervisor->stop();
    });

    expect(fn() => $supervisor->run())->toThrow(RuntimeException::class, 'Injected host repeat rejection.');
    expect($pids)->toHaveCount(2)
        ->and($supervisor->status()->workers)->toBe([])
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0);
    foreach ($pids as $pid) {
        expect(pcntl_waitpid($pid, $status, WNOHANG))->toBe(-1)
            ->and(pcntl_get_last_error())->toBe(PCNTL_ECHILD);
    }
});

it('preserves classified warmup exit and redacted diagnostics when fatal cleanup also fails', function (): void {
    $log = tempnam(sys_get_temp_dir(), 'runwire-fatal-');
    if ($log === false) {
        throw new RuntimeException('Unable to allocate worker failure log.');
    }
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $exits = [];
    $supervisor->onEvent(static function (\Infocyph\Runwire\Supervisor\SupervisorEvent $event) use (&$exits): void {
        if ($event->type === \Infocyph\Runwire\Supervisor\Enum\SupervisorEventType::WORKER_EXITED) {
            $exits[] = $event->exitCode;
        }
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'warmup-fault',
        count: 1,
        factory: static function (WorkerContext $context) use ($log): never {
            ini_set('error_log', $log);
            $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
            $executor = new \Infocyph\Runwire\Executor\ProcessExecutor(new \Infocyph\Runwire\Loop\SwooleLoop($reactor), 1, 1);
            $context->ownExecutor($executor);
            $executor->submit('sleep', ['milliseconds' => 1], static function (): void {}, deadline: \Infocyph\Runwire\RequestDeadline::afterSeconds(60.0, hrtime(true)));
            $reactor->rejectClearCount = 2;

            throw new \Infocyph\Runwire\Exception\ApplicationStartupException(
                \Infocyph\Runwire\Runtime\Enum\ApplicationStartupPhase::WARMUP,
                new RuntimeException('private-fixture-secret'),
            );
        },
        automaticReady: false,
        restartPolicy: new RestartPolicy(maxRestarts: 0),
        shutdownTimeoutSeconds: 0.1,
    ));
    try {
        expect(fn() => $supervisor->run())->toThrow(SupervisorException::class, 'Restart budget exhausted');
        $content = file_get_contents($log);
        \PHPUnit\Framework\Assert::assertIsString($content);
        expect($exits)->toBe([78])
            ->and($content)->toContain('Runwire worker fatal:')
            ->and($content)->toContain('Runwire worker cleanup:')
            ->and($content)->not->toContain('private-fixture-secret');
    } finally {
        unlink($log);
    }
});

it('provides opt-in autoscale memory estimates from observed owned worker subtrees and explicit reserve', function (): void {
    if (PHP_OS_FAMILY !== 'Linux') {
        expect((new Supervisor())->sampleAutoscaleMemory('absent', 1))->toBe([
            'memoryHeadroomBytes' => null, 'workerMemoryBytes' => null,
        ]);

        return;
    }
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $supervisor->group(WorkerGroup::callbacks(
        'memory-cost', 1,
        static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        shutdownTimeoutSeconds: 0.1,
    ));
    $files = [
        '/proc/self/cgroup' => '0::/',
        '/proc/self/mountinfo' => '29 23 0:26 / /sys/fs/cgroup rw - cgroup2 cgroup rw',
        '/sys/fs/cgroup/memory.max' => '10000000000',
        '/sys/fs/cgroup/memory.high' => '9000000000',
        '/sys/fs/cgroup/memory.current' => '1000000000',
    ];
    $cgroup = new \Infocyph\Runwire\Runtime\CgroupMemoryPressureProbe(static fn(string $path): ?string => $files[$path] ?? null);
    expect($supervisor->sampleAutoscaleMemory('memory-cost', 1, cgroup: $cgroup))->toBe([
        'memoryHeadroomBytes' => null, 'workerMemoryBytes' => null,
    ]);
    $observed = false;
    $safety = $loop->delay(3.0, static fn() => $supervisor->stop(true));
    $loop->repeat(0.02, static function (int $timer) use ($loop, $supervisor, $cgroup, $safety, &$observed): void {
        $sample = $supervisor->sampleAutoscaleMemory('memory-cost', 1_000_000, 100_000_000, cgroup: $cgroup);
        if ($sample['workerMemoryBytes'] === null) {
            return;
        }
        expect($sample['memoryHeadroomBytes'])->toBe(7_900_000_000)
            ->and($sample['workerMemoryBytes'])->toBeGreaterThanOrEqual(1_000_000)
            ->and($supervisor->sampleAutoscaleMemory('absent', 1, cgroup: $cgroup))->toBe([
                'memoryHeadroomBytes' => null, 'workerMemoryBytes' => null,
            ]);
        $observed = true;
        $loop->cancel($timer);
        $loop->cancel($safety);
        $supervisor->stop();
    });
    $supervisor->run();
    expect($observed)->toBeTrue();
});

it('keeps a responsive native reactor alive and cancels watchdog timers on shutdown', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $supervisor->group(WorkerGroup::callbacks(
        'reactor-heartbeat', 1, static function (): void {},
        shutdownTimeoutSeconds: 0.1,
        role: \Infocyph\Runwire\Supervisor\Enum\WorkerRole::TASK,
    ));
    $supervisor->watchdog('reactor-heartbeat', 0.05, 0.5);
    $loop->delay(0.8, static fn() => $supervisor->stop());
    $supervisor->run();
    expect($supervisor->watchdogTimeouts())->toBe(0)
        ->and($supervisor->status()->workers)->toBe([])
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('expires a stalled worker reactor through the normal crash restart budget', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $supervisor->group(WorkerGroup::callbacks(
        'stalled-heartbeat', 1,
        static function (WorkerContext $context): void {
            $reactor = new SelectLoop();
            $context->attachLoop($reactor);
            $reactor->defer(static function (): void {
                usleep(3_000_000);
            });
            $reactor->run();
        },
        restartPolicy: new RestartPolicy(maxRestarts: 0),
        shutdownTimeoutSeconds: 0.1,
    ));
    $supervisor->watchdog('stalled-heartbeat', 0.05, 0.5);
    $safety = $loop->delay(4.0, static fn() => $supervisor->stop(true));
    try {
        expect(fn() => $supervisor->run())->toThrow(SupervisorException::class, 'Restart budget exhausted');
        expect($supervisor->watchdogTimeouts())->toBe(1)
            ->and($supervisor->status()->workers)->toBe([]);
    } finally {
        $loop->cancel($safety);
    }
    expect($loop->diagnostics()->timersActive)->toBe(0);
});
