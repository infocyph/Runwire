<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/SocketFixture.php';

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Supervisor\Enum\SupervisorEventType;
use Infocyph\Runwire\Supervisor\Internal\LifecycleEmitter;
use Infocyph\Runwire\Supervisor\Internal\SignalBridge;
use Infocyph\Runwire\Supervisor\RestartPolicy;
use Infocyph\Runwire\Supervisor\Supervisor;
use Infocyph\Runwire\Supervisor\SupervisorEvent;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerGroup;

it('initializes lifecycle event counters without temporary maps and isolates listener failures', function (): void {
    $expected = [];
    foreach (SupervisorEventType::cases() as $type) {
        $expected[$type->value] = 0;
    }
    $emitter = new LifecycleEmitter();
    expect($emitter->failureCounts())->toBe($expected)
        ->and($emitter->listenerFailures())->toBe(0);

    $delivered = 0;
    $emitter->listen(static function (SupervisorEvent $event) use (&$delivered): void {
        if ($event->type === SupervisorEventType::WORKER_READY) {
            ++$delivered;
        }
    });
    $emitter->listen(static function (SupervisorEvent $event): void {
        if ($event->type === SupervisorEventType::WORKER_READY) {
            throw new RuntimeException('Intentional listener failure for counter test.');
        }
    });
    $emitter->emit(new SupervisorEvent(SupervisorEventType::WORKER_READY, 0.0));

    $expected[SupervisorEventType::WORKER_READY->value] = 1;
    expect($emitter->failureCounts())->toBe($expected)
        ->and($emitter->listenerFailures())->toBe(1)
        ->and($delivered)->toBe(1);
});

it('delivers signals arriving during a supervisor signal consumer and restores the mask', function (): void {
    $loop = new SelectLoop();
    $bridge = new SignalBridge($loop);
    $delivered = [];
    $before = [];
    expect(pcntl_sigprocmask(SIG_BLOCK, [SIGUSR1], $before))->toBeTrue();
    /** @var list<int> $before */

    try {
        $bridge->open(static function (array $signals) use ($loop, &$delivered): void {
            $delivered[] = $signals;
            if (count($delivered) === 1) {
                posix_kill(posix_getpid(), SIGCHLD);

                return;
            }
            $loop->stop();
        });
        $watchdog = $loop->delay(1.0, $loop->stop(...));
        try {
            expect(posix_kill(posix_getpid(), SIGHUP))->toBeTrue();
            $loop->run();
        } finally {
            $loop->cancel($watchdog);
        }
        $after = [];
        expect(pcntl_sigprocmask(SIG_BLOCK, [SIGUSR1], $after))->toBeTrue();
        /** @var list<int> $after */
        $expected = array_unique([...$before, SIGUSR1]);
        sort($expected);
        sort($after);
        expect($after)->toBe($expected)
            ->and($delivered)->toBe([[SIGHUP], [SIGCHLD]]);
    } finally {
        $bridge->close();
        pcntl_sigprocmask(SIG_SETMASK, $before);
    }
});

it('recycles one worker after replacement readiness and restores normal restart ownership', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $events = [];
    $readyPids = [];
    $recycleResults = [];
    $statusCapture = new class { public ?\Infocyph\Runwire\Supervisor\SupervisorStatus $status = null; };

    $supervisor->onEvent(static function (SupervisorEvent $event) use (&$events, &$readyPids, &$recycleResults, $statusCapture, $supervisor, $loop): void {
        $events[] = $event->type;
        if ($event->type !== SupervisorEventType::WORKER_READY || $event->pid === null) {
            return;
        }
        $readyPids[] = $event->pid;
        $readyCount = count($readyPids);
        if ($readyCount === 1) {
            $loop->defer(static function () use (&$recycleResults, $statusCapture, $supervisor): void {
                $statusCapture->status = $supervisor->status();
                $recycleResults[] = $supervisor->recycle('workers', 0);
                $recycleResults[] = $supervisor->recycle('workers', 0);
            });
            return;
        }
        if ($readyCount === 2) {
            $pid = $event->pid;
            $loop->defer(static function () use ($pid): void { posix_kill($pid, SIGKILL); });
            return;
        }
        if ($readyCount === 3) {
            $loop->defer(static function () use ($supervisor): void { $supervisor->stop(); });
        }
    });

    $supervisor->group(WorkerGroup::callbacks(
        name: 'workers',
        count: 1,
        factory: static function (WorkerContext $context): void {
            $stop = $context->stopStream();
            while (!$context->stopping()) {
                $read = [$stop];
                $write = [];
                $except = [];
                stream_select($read, $write, $except, 1, 0);
                $context->consumeStopWake();
            }
        },
        restartPolicy: new RestartPolicy(maxRestarts: 3, windowSeconds: 2.0, initialBackoffSeconds: 0.001, maxBackoffSeconds: 0.01),
        shutdownTimeoutSeconds: 0.2,
    ));
    $loop->delay(1.0, static function () use ($supervisor): void { $supervisor->stop(true); });
    $supervisor->run();
    \PHPUnit\Framework\Assert::assertNotNull($statusCapture->status);

    expect($recycleResults)->toBe([true, false])
        ->and(count(array_unique($readyPids)))->toBeGreaterThanOrEqual(3)
        ->and($events)->toContain(SupervisorEventType::WORKER_RECYCLE_STARTED)
        ->toContain(SupervisorEventType::WORKER_STOP_REQUESTED)
        ->toContain(SupervisorEventType::WORKER_RESTART_SCHEDULED)
        ->and($statusCapture->status->masterPid)->toBe(posix_getpid())
        ->and($statusCapture->status->workerCount)->toBe(1)
        ->and($statusCapture->status->currentWorkerCount)->toBe(1)
        ->and($statusCapture->status->readyWorkerCount)->toBe(1)
        ->and($supervisor->status()->workers)->toBe([]);
});

it('isolates lifecycle observer failures and reports their count in status', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $observed = [];
    $stopScheduled = false;
    $supervisor->onEvent(static function (SupervisorEvent $event) use (
        &$observed,
        &$stopScheduled,
        $loop,
        $supervisor,
    ): void {
        $observed[] = $event->type;
        if ($event->type === SupervisorEventType::WORKER_READY && !$stopScheduled) {
            $stopScheduled = true;
            $loop->delay(0.02, static function () use ($supervisor): void {
                $supervisor->stop();
            });
        }
    });
    $supervisor->onEvent(static function (): void { throw new RuntimeException('observer failure'); });
    $supervisor->group(WorkerGroup::callbacks(
        'events', 1,
        static function (WorkerContext $context): void { while (!$context->stopping()) { usleep(1_000); } },
        shutdownTimeoutSeconds: 0.1,
    ));
    // A timeout detects genuine readiness failures without racing worker startup.
    $loop->delay(1.0, static function () use ($supervisor): void { $supervisor->stop(true); });
    $supervisor->run();
    $status = $supervisor->status();

    expect($observed)->toContain(SupervisorEventType::SUPERVISOR_STARTING)
        ->toContain(SupervisorEventType::WORKER_SPAWNED)
        ->toContain(SupervisorEventType::WORKER_READY)
        ->toContain(SupervisorEventType::SUPERVISOR_STOPPED)
        ->and($status->lifecycleListenerFailures)->toBeGreaterThanOrEqual(1)
        ->and($status->workerCount)->toBe(0)
        ->and($status->uptimeSeconds)->toBeGreaterThan(0);
});

it('validates recycle targets without affecting running workers', function (): void {
    $supervisor = new Supervisor(new SelectLoop());
    $supervisor->group(WorkerGroup::callbacks('known', 1, static function (): void {}));
    expect(fn () => $supervisor->recycle('missing', 0))->toThrow(LogicException::class)
        ->and(fn () => $supervisor->recycle('known', 1))->toThrow(LogicException::class)
        ->and($supervisor->recycle('known', 0))->toBeFalse();
});


it('keeps live HTTP1 TCP and UDP responsive across crash recycle and rolling reload', function (): void {
    $http = stream_socket_server('tcp://127.0.0.1:0', $httpCode, $httpError);
    $tcp = stream_socket_server('tcp://127.0.0.1:0', $tcpCode, $tcpError);
    $udp = stream_socket_server('udp://127.0.0.1:0', $udpCode, $udpError, STREAM_SERVER_BIND);
    if (!is_resource($http) || !is_resource($tcp) || !is_resource($udp)) {
        throw new RuntimeException('Unable to bind native network lifecycle fixtures.');
    }

    $httpAddress = stream_socket_get_name($http, false);
    $tcpAddress = stream_socket_get_name($tcp, false);
    $udpAddress = stream_socket_get_name($udp, false);
    if (!is_string($httpAddress) || !is_string($tcpAddress) || !is_string($udpAddress)) {
        throw new RuntimeException('Native network lifecycle fixture addresses are incomplete.');
    }

    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $readyPids = [];
    $replies = [];
    $events = [];
    $supervisor->group(WorkerGroup::callbacks(
        name: 'live-network',
        count: 1,
        factory: static function (WorkerContext $context) use ($http, $tcp, $udp): void {
            stream_set_blocking($http, false);
            stream_set_blocking($tcp, false);
            stream_set_blocking($udp, false);
            $stop = $context->stopStream();
            $context->ready();
            while (!$context->stopping()) {
                $ready = [$http, $tcp, $udp, $stop];
                $write = [];
                $except = [];
                if (stream_select($ready, $write, $except, 0, 50_000) === false) {
                    throw new RuntimeException('Native lifecycle fixture poll failed.');
                }
                foreach ($ready as $socket) {
                    if ($socket === $stop) {
                        $context->consumeStopWake();
                    } elseif ($socket === $udp) {
                        $remote = null;
                        $message = stream_socket_recvfrom($udp, 1_024, 0, $remote);
                        if ($message === 'ping') {
                            \Infocyph\Runwire\Tests\Support\sendDatagramReply($udp, 'pong', $remote);
                        }
                    } else {
                        $connection = stream_socket_accept($socket, 0);
                        if (!is_resource($connection)) {
                            continue;
                        }
                        stream_set_timeout($connection, 1);
                        $incoming = fread($connection, 2_048);
                        if ($socket === $http && is_string($incoming) && str_starts_with($incoming, 'GET /live HTTP/1.1')) {
                            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
                        } elseif ($socket === $tcp && $incoming === 'ping') {
                            fwrite($connection, 'pong');
                        }
                        fclose($connection);
                    }
                }
            }
        },
        restartPolicy: new RestartPolicy(
            maxRestarts: 4,
            windowSeconds: 3.0,
            initialBackoffSeconds: 0.001,
            maxBackoffSeconds: 0.02,
        ),
        shutdownTimeoutSeconds: 0.2,
    ));

    $exchange = static function (string $address, string $payload, int $length): string {
        $stream = stream_socket_client('tcp://' . $address, $code, $error, 1.0);
        if (!is_resource($stream)) {
            throw new RuntimeException('Real TCP listener unavailable: ' . $error);
        }

        try {
            stream_set_timeout($stream, 1);
            if (fwrite($stream, $payload) !== strlen($payload)) {
                throw new RuntimeException('Incomplete native lifecycle fixture write.');
            }

            $response = '';
            while (strlen($response) < $length && !feof($stream)) {
                $chunk = fread($stream, 2_048);
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                $response .= $chunk;
            }

            return $response;
        } finally {
            fclose($stream);
        }
    };

    $supervisor->onEvent(static function (SupervisorEvent $event) use (
        $supervisor,
        $httpAddress,
        $tcpAddress,
        $udpAddress,
        $exchange,
        $loop,
        &$readyPids,
        &$replies,
        &$events,
    ): void {
        $events[] = $event->type;
        if ($event->type === SupervisorEventType::RELOAD_COMPLETED && count($readyPids) === 4) {
            $supervisor->stop();

            return;
        }
        if ($event->type !== SupervisorEventType::WORKER_READY || $event->pid === null) {
            return;
        }

        $readyPids[] = $event->pid;
        $reply = $exchange($httpAddress, "GET /live HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n", 59);
        if (!str_contains($reply, "200 OK") || !str_ends_with($reply, "\r\n\r\nok")) {
            throw new RuntimeException('Real HTTP/1 listener failed during native worker lifecycle.');
        }
        if ($exchange($tcpAddress, 'ping', 4) !== 'pong') {
            throw new RuntimeException('Real TCP listener failed during native worker lifecycle.');
        }

        $udpClient = stream_socket_client('udp://' . $udpAddress, $code, $error, 1.0);
        if (!is_resource($udpClient)) {
            throw new RuntimeException('Real UDP client could not connect: ' . $error);
        }
        try {
            stream_set_timeout($udpClient, 1);
            fwrite($udpClient, 'ping');
            if (fread($udpClient, 4) !== 'pong') {
                throw new RuntimeException('Real UDP listener failed during native worker lifecycle.');
            }
        } finally {
            fclose($udpClient);
        }
        $replies[] = true;

        if (count($readyPids) === 1) {
            posix_kill($event->pid, SIGKILL);
        } elseif (count($readyPids) === 2) {
            if (!$supervisor->recycle('live-network', 0)) {
                throw new RuntimeException('Manual native worker recycle was rejected.');
            }
        } elseif (count($readyPids) === 3) {
            // A ready replacement may predate the retired generation's
            // recycle-completed signal. Request reload after the event loop
            // has processed the prior transition instead of losing the trigger.
            $loop->delay(0.05, static function () use ($supervisor): void {
                $supervisor->reload();
            });
        }
    });

    $loop->delay(4.0, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });

    try {
        $supervisor->run();
        expect($replies)->toBe([true, true, true, true])
            ->and(count(array_unique($readyPids)))->toBe(4)
            ->and($events)->toContain(SupervisorEventType::WORKER_RESTART_SCHEDULED)
            ->toContain(SupervisorEventType::WORKER_RECYCLE_STARTED)
            ->toContain(SupervisorEventType::RELOAD_STARTED)
            ->toContain(SupervisorEventType::RELOAD_COMPLETED)
            ->and($supervisor->status()->workers)->toBe([]);

        foreach ($readyPids as $pid) {
            $status = 0;
            // Confirm every owned worker was reaped, not all unrelated QA PIDs.
            expect(pcntl_waitpid($pid, $status, WNOHANG))->toBe(-1)
                ->and(pcntl_get_last_error())->toBe(PCNTL_ECHILD);
        }
    } finally {
        fclose($http);
        fclose($tcp);
        fclose($udp);
    }
});

it('reaps stopping workers when the SIGCHLD notification is deliberately lost', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $ready = false;
    $timedOut = false;

    $supervisor->onEvent(static function (SupervisorEvent $event) use ($supervisor, &$ready): void {
        if ($event->type !== SupervisorEventType::WORKER_READY || $ready) {
            return;
        }

        $ready = true;
        // Simulate a missed SIGCHLD notification after the worker is ready.
        // The supervisor must still reap the child through its shutdown fallback.
        pcntl_signal(SIGCHLD, static function (): void {});
        $supervisor->stop();
    });
    $supervisor->group(WorkerGroup::callbacks(
        name: 'workers',
        count: 1,
        factory: static function (WorkerContext $context): void {
            $context->ready();
            $stop = $context->stopStream();
            while (!$context->stopping()) {
                $read = [$stop];
                $write = [];
                $except = [];
                stream_select($read, $write, $except, 1, 0);
                $context->consumeStopWake();
            }
        },
        automaticReady: false,
        readyTimeoutSeconds: 0.5,
        shutdownTimeoutSeconds: 0.2,
    ));
    $watchdog = $loop->delay(3.0, static function () use (&$timedOut, $loop): void {
        $timedOut = true;
        $loop->stop();
    });

    try {
        $supervisor->run();
    } finally {
        $loop->cancel($watchdog);
    }

    expect($ready)->toBeTrue()
        ->and($timedOut)->toBeFalse()
        ->and($supervisor->status()->workerCount)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('does not fork a replacement after recycle observers reenter or request shutdown', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $results = new ArrayObject();
    $events = new ArrayObject();
    $supervisor->group(WorkerGroup::callbacks(
        'reentrant-recycle', 1,
        static function (WorkerContext $context): void { while (!$context->stopping()) { usleep(1_000); } },
        shutdownTimeoutSeconds: 0.1,
    ));
    $safety = $loop->delay(2.0, static fn() => $supervisor->stop(true));
    $supervisor->onEvent(static function (SupervisorEvent $event) use ($supervisor, $loop, $results, $events, $safety): void {
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            $events->append($event->type);
        }
        if ($event->type === SupervisorEventType::WORKER_READY && $results->count() === 0) {
            $loop->defer(static function () use ($supervisor, $results): void {
                $results->append($supervisor->recycle('reentrant-recycle', 0));
            });
        }
        if ($event->type === SupervisorEventType::WORKER_RECYCLE_STARTED && $results->count() === 0) {
            $results->append('entered');
            $results->append($supervisor->recycle('reentrant-recycle', 0));
            $loop->cancel($safety);
            $supervisor->stop();
        }
    });
    $supervisor->run();

    expect($results->getArrayCopy())->toBe(['entered', false, false])
        ->and($events->count())->toBe(1)
        ->and($supervisor->status()->workers)->toBe([])
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('publishes current slot ownership before spawn observers and does not start observations after stop', function (): void {
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    $snapshots = new ArrayObject();
    $supervisor->group(WorkerGroup::callbacks(
        'spawn-observer', 2,
        static function (WorkerContext $context): void { while (!$context->stopping()) { usleep(1_000); } },
        shutdownTimeoutSeconds: 0.1,
    ));
    $supervisor->observeProcessMemory(static function (): void {
        throw new RuntimeException('Memory observation should not start after stop.');
    }, 0.001);
    $supervisor->onEvent(static function (SupervisorEvent $event) use ($supervisor, $snapshots): void {
        if ($event->type === SupervisorEventType::WORKER_SPAWNED) {
            $snapshots->append($supervisor->status()->currentWorkerCount);
            $supervisor->stop();
        }
    });
    $supervisor->run();
    expect($snapshots->getArrayCopy())->toBe([1])
        ->and($supervisor->processMemoryObserverFailures())->toBe(0)
        ->and($supervisor->status()->workers)->toBe([])
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});
