<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use LogicException;
use OverflowException;
use ReflectionProperty;
use RuntimeException;
use Throwable;

it('runs blocking worker jobs outside the event loop and returns correct values', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 2, 2);
    $seen = [];
    $ticks = 0;
    $loop->delay(0.015, function () use (&$ticks): void {
        ++$ticks;
    });
    $executor->submit('sleep', ['milliseconds' => 100], function ($value, $error) use (&$seen, $executor): void {
        expect($error)->toBeNull();
        $seen[] = $value;
        if (count($seen) === 2) {
            $executor->close();
        }
    });
    $executor->submit('sleep', ['milliseconds' => 100], function ($value, $error) use (&$seen, $executor): void {
        expect($error)->toBeNull();
        $seen[] = $value;
        if (count($seen) === 2) {
            $executor->close();
        }
    });
    $loop->run();
    expect($seen)->toBe([100, 100])
        ->and($ticks)->toBe(1)
        ->and($executor->diagnostics()['active'])->toBe(0);
});

it('rejects executor overflow, cancels active and queued jobs exactly once, and drains', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $results = [];
    $running = $executor->submit('sleep', ['milliseconds' => 500], function ($value, $error) use (&$results): void {
        $results[] = [$value, $error];
    });
    $queued = $executor->submit('sleep', ['milliseconds' => 500], function ($value, $error) use (&$results): void {
        $results[] = [$value, $error];
    });
    expect(fn() => $executor->submit('sleep', ['milliseconds' => 10], static function (): void {}))
        ->toThrow(OverflowException::class);
    expect($executor->cancel($queued))->toBeTrue();
    expect($executor->cancel($queued))->toBeFalse();
    $loop->defer(function () use ($executor, $running): void {
        $executor->cancel($running, CancellationReason::WORKER_SHUTDOWN);
        $executor->close();
    });
    $loop->run();
    expect($results)->toHaveCount(2)
        ->and($executor->diagnostics()['cancelled'])->toBe(2);
});

it('does bounded file reads and stat in a subprocess and enforces deadlines', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'runwire-u01-');
    if ($file === false) {
        throw new RuntimeException('Cannot create U01 fixture.');
    }
    file_put_contents($file, 'hello-runwire');
    try {
        $loop = new SelectLoop();
        $executor = new ProcessExecutor($loop, 1, 3);
        $values = [];
        $executor->submit('read', ['path' => $file, 'offset' => 1, 'length' => 5], function ($value, $error) use (&$values): void {
            expect($error)->toBeNull();
            $values['read'] = $value;
        });
        $executor->submit('stat', ['path' => $file], function ($value, $error) use (&$values, $executor): void {
            expect($error)->toBeNull();
            \PHPUnit\Framework\Assert::assertIsArray($value);
            $values['size'] = $value['size'];
            $executor->close();
        });
        $loop->run();
        expect($values)->toBe(['read' => 'ello-', 'size' => 13]);
    } finally {
        unlink($file);
    }

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $error = null;
    $executor->submit(
        'sleep',
        ['milliseconds' => 400],
        function ($value, $failure) use (&$error, $executor): void {
            expect($value)->toBeNull();
            $error = $failure;
            $executor->close();
        },
        deadline: RequestDeadline::afterSeconds(0.03, hrtime(true)),
    );
    $loop->run();
    \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
    expect($error->getMessage())->toContain('deadline');
});

it('bounds deferred callbacks while maintaining timer and socket progress', function (): void {
    $loop = new SelectLoop();
    $events = [];
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false || count($pair) !== 2) {
        throw new \RuntimeException('Socket pair fixture did not return two connected streams.');
    }
    expect($pair)->not->toBeFalse();
    [$reader, $writer] = $pair;
    stream_set_blocking($reader, false);
    stream_set_blocking($writer, false);
    $loop->onReadable($reader, function ($stream, int $id) use ($loop, &$events): void {
        $events[] = 'read';
        fread($stream, 16);
        $loop->cancel($id);
    });
    fwrite($writer, 'ready');
    for ($i = 0; $i < 1024; ++$i) {
        $loop->defer(function () use (&$events): void {
            $events[] = 'defer';
        });
    }
    $loop->delay(0.0, function () use (&$events): void {
        $events[] = 'timer';
    });
    $loop->run();
    fclose($reader);
    fclose($writer);
    expect($events)->toHaveCount(1026)
        ->and(array_search('read', $events, true))->toBeLessThan(1025)
        ->and(array_search('timer', $events, true))->toBeLessThan(1025);
});

it('terminates failed subprocesses and delivers exactly one failure for every queued job', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1, '/bin/false');
    $results = [];
    for ($i = 0; $i < 2; ++$i) {
        $executor->submit('stat', ['path' => '/tmp'], function ($value, $error) use (&$results): void {
            $results[] = $error;
            expect($value)->toBeNull();
        });
    }
    $executor->onDrained(function () use ($executor): void {
        $executor->close();
    });
    $loop->run();
    expect($results)->toHaveCount(2)
        ->and($results[0])->toBeInstanceOf(RuntimeException::class)
        ->and($results[1])->toBeInstanceOf(RuntimeException::class)
        ->and($executor->diagnostics()['workers'])->toBe(0)
        ->and($executor->diagnostics()['failed'])->toBe(2);
});

it('unsubscribes a cancelled job and does not call its completion twice', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $source = new CancellationSource();
    $seen = [];
    $id = $executor->submit(
        'sleep',
        ['milliseconds' => 300],
        function ($value, $error) use (&$seen): void {
            $seen[] = $error;
            expect($value)->toBeNull();
        },
        token: $source->token(),
    );
    expect($source->token()->subscriptionCount())->toBe(1);
    expect($source->cancel(CancellationReason::HOST_CANCELLED))->toBeTrue();
    expect($executor->cancel($id))->toBeFalse();
    $executor->close();
    $loop->run();
    expect($seen)->toHaveCount(1)
        ->and($seen[0])->toBeInstanceOf(CancelledException::class)
        ->and($source->token()->subscriptionCount())->toBe(0);
    $source->dispose();
});

it('honors the earliest inherited token deadline instead of extending the operation', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $source = new CancellationSource(RequestDeadline::afterSeconds(0.04, hrtime(true)));
    $errors = [];
    $executor->submit(
        'sleep',
        ['milliseconds' => 300],
        function ($value, $error) use (&$errors): void {
            expect($value)->toBeNull();
            $errors[] = $error;
        },
        token: $source->token(),
        deadline: RequestDeadline::afterSeconds(1.0, hrtime(true)),
    );
    $executor->onDrained(function () use ($executor): void {
        $executor->close();
    });
    $loop->run();
    expect($errors)->toHaveCount(1);
    $deadlineError = $errors[0] ?? null;
    \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $deadlineError);
    expect($deadlineError->reason)->toBe(CancellationReason::DEADLINE_EXCEEDED)
        ->and($executor->diagnostics()['active'])->toBe(0);
    $source->dispose();
});

it('cancels a queued filesystem read at the inherited token deadline before its worker starts', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'runwire-scoped-file-');
    if (!is_string($file)) {
        throw new RuntimeException('Unable to allocate the off-loop file test fixture.');
    }
    file_put_contents($file, 'deadline-protected');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $source = new CancellationSource(RequestDeadline::afterSeconds(0.025, hrtime(true)));
    $completed = [];

    try {
        $executor->submit('sleep', ['milliseconds' => 100], static function (): void {});
        $executor->submit(
            'read',
            ['path' => $file, 'offset' => 0, 'length' => 8],
            static function ($value, ?Throwable $error) use (&$completed, $executor): void {
                $completed[] = [$value, $error];
                $executor->close();
            },
            token: $source->token(),
            deadline: RequestDeadline::afterSeconds(1.0, hrtime(true)),
        );
        $loop->run();

        expect($completed)->toHaveCount(1);
        $completion = $completed[0] ?? throw new RuntimeException('Missing inherited-deadline callback.');
        $deadlineError = $completion[1];
        \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $deadlineError);
        expect($completion[0])->toBeNull();
        expect($deadlineError->reason)->toBe(CancellationReason::DEADLINE_EXCEEDED)
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($executor->diagnostics()['active'])->toBe(0)
            ->and($executor->diagnostics()['queued'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
    } finally {
        $executor->close();
        $source->dispose();
        unlink($file);
    }
});

it('keeps a saturated executor queue bounded while accepted off-loop filesystem work completes', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'runwire-quota-');
    if (!is_string($file)) {
        throw new RuntimeException('Cannot allocate the bounded executor file fixture.');
    }
    file_put_contents($file, 'queued-file');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $values = [];

    try {
        $executor->submit('sleep', ['milliseconds' => 30], static function ($value, ?Throwable $error) use (&$values): void {
            expect($error)->toBeNull();
            $values[] = $value;
        });
        $executor->submit('read', ['path' => $file, 'offset' => 0, 'length' => 11],
            static function ($value, ?Throwable $error) use (&$values): void {
                expect($error)->toBeNull();
                $values[] = $value;
            },
        );
        expect(fn() => $executor->submit('stat', ['path' => $file], static function (): void {}))
            ->toThrow(OverflowException::class);

        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        expect($values)->toBe([30, 'queued-file'])
            ->and($executor->diagnostics()['submitted'])->toBe(2)
            ->and($executor->diagnostics()['completed'])->toBe(2)
            ->and($executor->diagnostics()['queued'])->toBe(0)
            ->and($executor->diagnostics()['active'])->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $executor->close();
        unlink($file);
    }
});

it('compacts cancelled queue tombstones under repeated bounded admission', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $resultCount = 0;
    $pending = new ReflectionProperty($executor, 'pending');

    try {
        $first = $executor->submit('sleep', ['milliseconds' => 100],
            static function () use (&$resultCount): void {
                ++$resultCount;
            },
        );

        for ($i = 0; $i < 512; ++$i) {
            $queued = $executor->submit('stat', ['path' => sys_get_temp_dir()],
                static function () use (&$resultCount): void {
                    ++$resultCount;
                },
            );
            expect($executor->cancel($queued))->toBeTrue();
        }

        $queue = $pending->getValue($executor);
        \PHPUnit\Framework\Assert::assertInstanceOf(\Countable::class, $queue);
        expect($queue->count())->toBeLessThanOrEqual(36)
            ->and($executor->diagnostics()['queued'])->toBe(1)
            ->and($executor->diagnostics()['submitted'])->toBe(513)
            ->and($resultCount)->toBe(512);

        expect($executor->cancel($first))->toBeTrue();
        $executor->close();
        $loop->run();

        expect($resultCount)->toBe(513)
            ->and($executor->diagnostics()['queued'])->toBe(0)
            ->and($executor->diagnostics()['active'])->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $executor->close();
    }
});

it('decodes executor results by the top-level operation, never nested JSON argument text', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $results = [];

    try {
        $executor->submit('sleep', ['milliseconds' => 1, 'op' => 'read'], function ($value, $error) use (&$results): void {
            $results[] = [$value, $error];
        });
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        expect($results)->toBe([[1, null]])
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('binds every subprocess file operation to a validated path and rejects wrappers', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'runwire-worker-path-');
    \PHPUnit\Framework\Assert::assertIsString($file);
    file_put_contents($file, 'guarded-file');
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $results = [];

    try {
        $executor->submit('read', ['path' => 'php://memory', 'offset' => 0, 'length' => 8],
            static function ($value, ?Throwable $error) use (&$results): void {
                $results['wrapper-read'] = [$value, $error];
            });
        $executor->submit('stat', ['path' => 'http://127.0.0.1/secret'],
            static function ($value, ?Throwable $error) use (&$results): void {
                $results['wrapper-stat'] = [$value, $error];
            });
        $executor->submit('read', ['path' => $file, 'offset' => 0, 'length' => 7],
            static function ($value, ?Throwable $error) use (&$results): void {
                $results['safe-read'] = [$value, $error];
            });
        $executor->onDrained(static function () use ($executor): void {
            $executor->close();
        });
        $loop->run();

        $wrapperRead = $results['wrapper-read'] ?? throw new RuntimeException('Missing wrapper read completion.');
        $wrapperStat = $results['wrapper-stat'] ?? throw new RuntimeException('Missing wrapper stat completion.');
        $safeRead = $results['safe-read'] ?? throw new RuntimeException('Missing guarded read completion.');
        expect($wrapperRead[1])->toBeInstanceOf(RuntimeException::class)
            ->and($wrapperStat[1])->toBeInstanceOf(RuntimeException::class)
            ->and($safeRead)->toBe(['guarded', null]);
    } finally {
        $executor->close();
        unlink($file);
    }
});

it('does not execute unsigned or incorrectly signed subprocess requests', function (): void {
    $fixture = tempnam(sys_get_temp_dir(), 'runwire-ipc-protected-');
    \PHPUnit\Framework\Assert::assertIsString($fixture);
    file_put_contents($fixture, 'protected');
    $key = str_repeat('a', 64);
    $worker = dirname(__DIR__) . '/runtime/executor-worker.php';
    expect(is_file($worker))->toBeTrue();

    try {
        foreach (['unsigned', 'incorrect-signature'] as $case) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', $worker],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                ['RUNWIRE_EXECUTOR_IPC_KEY' => $key],
                ['bypass_shell' => true],
            );
            \PHPUnit\Framework\Assert::assertIsResource($process);
            $payload = json_encode([
                'id' => 1,
                'op' => 'write',
                'args' => ['path' => $fixture, 'data' => base64_encode('corrupt'), 'offset' => 0],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $packet = $case === 'unsigned' ? $payload : str_repeat('0', 64) . ':' . $payload;
            fwrite($pipes[0], $packet . "\n");
            fclose($pipes[0]);
            $result = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $status = proc_close($process);
            expect($result)->toContain('"ok":false')
                ->and($result)->toContain('Unauthenticated executor IPC request')
                ->and($status)->toBe(0, (string) $stderr)
                ->and(file_get_contents($fixture))->toBe('protected');
        }
    } finally {
        if (is_file($fixture)) {
            unlink($fixture);
        }
    }
});

it('rejects replayed authenticated packets without consuming the next dispatch sequence', function (): void {
    $fixture = tempnam(sys_get_temp_dir(), 'runwire-ipc-replay-');
    \PHPUnit\Framework\Assert::assertIsString($fixture);
    $key = bin2hex(random_bytes(32));
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__) . '/runtime/executor-worker.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['RUNWIRE_EXECUTOR_IPC_KEY' => $key],
        ['bypass_shell' => true],
    );
    \PHPUnit\Framework\Assert::assertIsResource($process);

    try {
        $packet = static function (int $sequence, int $id, string $data) use ($key, $fixture): string {
            $payload = json_encode([
                'id' => $id,
                'op' => 'write',
                'args' => ['path' => $fixture, 'data' => base64_encode($data), 'offset' => 0],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            return hash_hmac('sha256', $sequence . ':' . $payload, $key) . ':' . $payload . "\n";
        };
        $first = $packet(1, 9, 'first');
        $second = $packet(2, 2, 'later');
        $third = $packet(3, 3, 'final');
        fwrite($pipes[0], $first . $second . $first . $third);
        fclose($pipes[0]);
        $result = stream_get_contents($pipes[1]);
        \PHPUnit\Framework\Assert::assertIsString($result);
        expect(explode("\n", trim($result)))->toBe([
            '{"id":9,"ok":true,"value":5}',
            '{"id":2,"ok":true,"value":5}',
            '{"id":-1,"ok":false,"error":"Unauthenticated executor IPC request."}',
            '{"id":3,"ok":true,"value":5}',
        ])->and(file_get_contents($fixture))->toBe('final');
    } finally {
        if (is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        unlink($fixture);
    }
});

it('does not allocate a subprocess for a fully canceled queue', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $completions = [];
    try {
        $id = $executor->submit('sleep', ['milliseconds' => 10], static function (mixed $value, ?Throwable $error) use (&$completions): void {
            expect($value)->toBeNull();
            $completions[] = $error;
        });
        expect($executor->cancel($id))->toBeTrue();
        $loop->defer(static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
        expect($completions)->toHaveCount(1)
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($executor->diagnostics()['active'])->toBe(0)
            ->and($executor->diagnostics()['queued'])->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $completions[0]);
    } finally {
        $executor->close();
    }
});

it('rejects removed native transport operations before allocating executor jobs', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    try {
        foreach (['quic_probe', 'quic_session'] as $operation) {
            expect(fn() => $executor->submit($operation, [], static function (): void {}))
                ->toThrow(\InvalidArgumentException::class, 'Unsupported executor operation');
        }
        expect($executor->diagnostics()['submitted'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('rejects invalid UTF-8 executor arguments before admitting a job', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    try {
        $before = $executor->diagnostics();
        expect(fn () => $executor->submit('stat', ['path' => "/tmp/runwire-\xFF"], static function (): void {}))
            ->toThrow(\InvalidArgumentException::class, 'Executor arguments cannot be encoded without data loss.');
        expect($executor->diagnostics())->toBe($before)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
        $completed = false;
        $executor->submit('sleep', ['milliseconds' => 1], static function (mixed $value, ?Throwable $error) use (&$completed): void {
            expect($value)->toBe(1)
                ->and($error)->toBeNull();
            $completed = true;
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($completed)->toBeTrue()
            ->and($executor->diagnostics()['submitted'])->toBe(1)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('bounds aggregate retained executor packets and releases admission on cancellation', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 64);
    $ids = [];
    $cancelled = 0;
    $arguments = ['milliseconds' => 1, 'padding' => str_repeat('x', 1_500_000)];
    $completion = static function (mixed $value, ?Throwable $error) use (&$cancelled): void {
        expect($value)->toBeNull()
            ->and($error)->toBeInstanceOf(CancelledException::class);
        ++$cancelled;
    };

    try {
        for ($i = 0; $i < 11; ++$i) {
            $ids[] = $executor->submit('sleep', $arguments, $completion);
        }
        expect(fn () => $executor->submit('sleep', $arguments, $completion))
            ->toThrow(OverflowException::class, 'Executor retained packet capacity exhausted.');
        expect($executor->diagnostics()['submitted'])->toBe(11);
        expect($executor->cancel($ids[0]))->toBeTrue();
        $ids[] = $executor->submit('sleep', $arguments, $completion);
        foreach (array_slice($ids, 1) as $id) {
            expect($executor->cancel($id))->toBeTrue();
        }
        $loop->run();
        expect($cancelled)->toBe(12)
            ->and($executor->diagnostics()['queued'])->toBe(0)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('counts peak queued work independently of occupied executor workers', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    try {
        $first = $executor->submit('sleep', ['milliseconds' => 100], static function (): void {});
        $loop->defer(static function () use ($executor, $first): void {
            expect($executor->diagnostics()['active'])->toBe(1)
                ->and($executor->diagnostics()['queued'])->toBe(0);
            $second = $executor->submit('sleep', ['milliseconds' => 1], static function (): void {});
            $third = $executor->submit('sleep', ['milliseconds' => 1], static function (): void {});
            expect($executor->diagnostics()['peakQueued'])->toBe(2);
            $executor->cancel($second);
            $executor->cancel($third);
            $executor->cancel($first);
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($executor->diagnostics()['cancelled'])->toBe(3)
            ->and($executor->diagnostics()['queued'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('rolls back executor admission when the cancellation observer limit is exhausted', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 0);
    $source = new CancellationSource();
    try {
        for ($i = 0; $i < 64; ++$i) {
            $source->token()->onCancel(static function (): void {});
        }
        $before = $executor->diagnostics();
        $called = false;
        $completion = static function () use (&$called): void {
            $called = true;
        };
        expect(fn () => $executor->submit('sleep', ['milliseconds' => 1], $completion, token: $source->token()))->toThrow(OverflowException::class);
        expect($executor->diagnostics())->toBe($before)
            ->and($source->token()->subscriptionCount())->toBe(64)
            ->and($called)->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(0);

        $completed = false;
        $executor->submit('sleep', ['milliseconds' => 1], static function (mixed $value, ?Throwable $error) use (&$completed): void {
            expect($error)->toBeNull()
                ->and($value)->toBe(1);
            $completed = true;
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($completed)->toBeTrue()
            ->and($executor->diagnostics()['submitted'])->toBe(1);
    } finally {
        $source->dispose();
        $executor->close();
    }
});

it('does not start a worker for a job expired before dispatch', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $results = [];
    try {
        $executor->submit('sleep', ['milliseconds' => 1], static function (mixed $value, ?Throwable $error) use (&$results): void {
            $results[] = [$value, $error];
        }, deadline: new RequestDeadline(0));
        $loop->run();
        expect($results)->toHaveCount(1)
            ->and($results[0][0])->toBeNull()
            ->and($results[0][1])->toBeInstanceOf(CancelledException::class)
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($executor->diagnostics()['cancelled'])->toBe(1)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $executor->close();
    }
});

it('releases the last canceled queued executor identifier without waiting for compaction threshold', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    try {
        $id = $executor->submit('sleep', ['milliseconds' => 1], static function (): void {});
        expect($executor->cancel($id))->toBeTrue();
        $pending = (new ReflectionProperty(ProcessExecutor::class, 'pending'))->getValue($executor);
        \PHPUnit\Framework\Assert::assertInstanceOf(\SplQueue::class, $pending);
        expect($pending->count())->toBe(0)
            ->and($executor->diagnostics()['queued'])->toBe(0);
        $loop->run();
    } finally {
        $executor->close();
    }
});

it('rejects executor packet transmission after its deadline even before timer dispatch', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $results = [];
    try {
        $executor->submit('sleep', ['milliseconds' => 1], static function (mixed $value, ?Throwable $error) use (&$results): void {
            $results[] = [$value, $error];
        }, deadline: RequestDeadline::afterSeconds(0.1, hrtime(true)));
        $loop->defer(static function () use ($executor): void {
            usleep(150_000);
            $method = new \ReflectionMethod(ProcessExecutor::class, 'writeWorker');
            $method->invoke($executor, 1);
        });
        $loop->run();
        expect($results)->toHaveCount(1)
            ->and($results[0][0])->toBeNull()
            ->and($results[0][1])->toBeInstanceOf(CancelledException::class)
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($executor->diagnostics()['cancelled'])->toBe(1);
    } finally {
        $executor->close();
    }
});

it('does not deliver a stale drain notification after new work is admitted', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $events = [];

    try {
        $executor->onDrained(static function () use ($executor, &$events): void {
            $events[] = 'drained';
            $executor->close();
        });
        $executor->submit('sleep', ['milliseconds' => 1], static function (mixed $value, ?Throwable $error) use (&$events): void {
            expect($error)->toBeNull()->and($value)->toBe(1);
            $events[] = 'completed';
        });
        $loop->run();

        expect($events)->toBe(['completed', 'drained'])
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('holds worker capacity through asynchronous retirement and drains after replacement work', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $events = [];
    $retiring = new ReflectionProperty(ProcessExecutor::class, 'retiringProcesses');
    $generation = new ReflectionProperty(ProcessExecutor::class, 'nextWorkerId');

    try {
        $id = $executor->submit('sleep', ['milliseconds' => 500], static function (mixed $value, ?Throwable $error) use (&$events): void {
            expect($value)->toBeNull()->and($error)->toBeInstanceOf(CancelledException::class);
            $events[] = 'cancelled';
        });
        $loop->defer(static function () use ($executor, $id, $retiring, $generation, &$events): void {
            expect($executor->cancel($id))->toBeTrue();
            expect($retiring->getValue($executor))->toHaveCount(1);
            $executor->submit('sleep', ['milliseconds' => 1], static function (mixed $value, ?Throwable $error) use (&$events): void {
                expect($value)->toBe(1)->and($error)->toBeNull();
                $events[] = 'replacement';
            });
            (new \ReflectionMethod(ProcessExecutor::class, 'pump'))->invoke($executor);
            expect($generation->getValue($executor))->toBe(2);
        });
        $executor->onDrained(static function () use ($executor, $retiring, &$events): void {
            expect($retiring->getValue($executor))->toBe([]);
            $events[] = 'drained';
            $executor->close();
        });
        $loop->run();

        expect($events)->toBe(['cancelled', 'replacement', 'drained'])
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $executor->close();
    }
});

it('clears pending reaping ownership on explicit shutdown without driving the loop again', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $retiring = new ReflectionProperty(ProcessExecutor::class, 'retiringProcesses');

    try {
        $id = $executor->submit('sleep', ['milliseconds' => 500], static function (mixed $value, ?Throwable $error): void {
            expect($value)->toBeNull()->and($error)->toBeInstanceOf(CancelledException::class);
        });
        $loop->defer(static function () use ($executor, $loop, $id, $retiring): void {
            expect($executor->cancel($id))->toBeTrue();
            expect($retiring->getValue($executor))->toHaveCount(1);
            $loop->stop();
        });
        $loop->run();
        $executor->close();

        expect($retiring->getValue($executor))->toBe([])
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($executor->diagnostics()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('closes executor asynchronously, rejects new work and publishes drain after native reap', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $retiring = new ReflectionProperty(ProcessExecutor::class, 'retiringProcesses');
    $events = [];
    try {
        $complete = static function (mixed $value, ?Throwable $error) use (&$events): void {
            expect($value)->toBeNull()->and($error)->toBeInstanceOf(CancelledException::class);
            $events[] = 'cancelled';
        };
        $executor->submit('sleep', ['milliseconds' => 500], $complete);
        $executor->submit('sleep', ['milliseconds' => 500], $complete);
        $loop->defer(static function () use ($executor, $retiring): void {
            $executor->closeAsync();
            $executor->closeAsync();
            expect($retiring->getValue($executor))->toHaveCount(1)
                ->and(fn () => $executor->submit('sleep', ['milliseconds' => 1], static function (): void {}))
                ->toThrow(LogicException::class);
        });
        $executor->onDrained(static function () use ($executor, $retiring, &$events): void {
            expect($retiring->getValue($executor))->toBe([])
                ->and($executor->diagnostics()['workers'])->toBe(0);
            $events[] = 'drained';
        });
        $loop->run();
        expect($events)->toBe(['cancelled', 'cancelled', 'drained'])
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $executor->close();
    }
});

it('allows synchronous executor close to finish pending asynchronous shutdown after a stopped loop', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $retiring = new ReflectionProperty(ProcessExecutor::class, 'retiringProcesses');
    try {
        $executor->submit('sleep', ['milliseconds' => 500], static function (): void {});
        $loop->defer(static function () use ($executor, $loop, $retiring): void {
            $executor->closeAsync();
            expect($retiring->getValue($executor))->toHaveCount(1);
            $loop->stop();
        });
        $loop->run();
        $executor->close();
        expect($retiring->getValue($executor))->toBe([])
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $executor->close();
    }
});

it('reports retained executor packet and worker occupancy without changing diagnostic schema', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    try {
        $job = $executor->submit('sleep', ['milliseconds' => 500], static function (): void {});
        expect($executor->resourceSnapshot()['jobs'])->toBe(1)
            ->and($executor->resourceSnapshot()['retainedPacketBytes'])->toBeGreaterThan(0)
            ->and($executor->resourceSnapshot()['jobLimit'])->toBe(3)
            ->and($executor->resourceSnapshot()['responseBufferBytes'])->toBe(0)
            ->and($executor->resourceSnapshot()['responseBufferLimitBytes'])->toBe(1_600_000);
        $loop->defer(static function () use ($executor, $job): void {
            $executor->cancel($job);
            $snapshot = $executor->resourceSnapshot();
            expect($snapshot['retiring'])->toBe(1)
                ->and($snapshot['jobs'])->toBe(0)
                ->and($snapshot['retainedPacketBytes'])->toBe(0)
                ->and($snapshot['responseBufferBytes'])->toBe(0);
        });
        $executor->onDrained($executor->close(...));
        $loop->run();
        expect($executor->resourceSnapshot()['retiring'])->toBe(0)
            ->and($executor->resourceSnapshot()['workers'])->toBe(0);
    } finally {
        $executor->close();
    }
});

it('retires native executor ownership despite a rejected pipe watcher cancellation', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $executor = new ProcessExecutor($loop, 1, 1);
    $events = [];
    $executor->submit('sleep', ['milliseconds' => 500], static function (mixed $value, ?Throwable $error) use (&$events): void {
        expect($value)->toBeNull()->and($error)->toBeInstanceOf(CancelledException::class);
        $events[] = 'cancelled';
    });
    $executor->onDrained(static function () use (&$events): void {
        $events[] = 'drained';
    });
    $loop->defer(static function () use ($executor, $reactor): void {
        expect($executor->diagnostics()['active'])->toBe(1);
        $reactor->rejectDeleteIn = 1;
        expect(fn() => $executor->close())->toThrow(RuntimeException::class);
        $executor->close();
        expect($executor->resourceSnapshot()['workers'])->toBe(0)
            ->and($executor->resourceSnapshot()['retiring'])->toBe(0)
            ->and($executor->resourceSnapshot()['jobs'])->toBe(0);
    });
    try {
        $loop->run();
        expect($events)->toBe(['cancelled', 'drained'])
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $executor->close();
    }
});
