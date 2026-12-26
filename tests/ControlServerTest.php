<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

require_once __DIR__ . '/Support/ProcessFixture.php';

use Closure;
use Infocyph\Runwire\Control\ControlOptions;
use Infocyph\Runwire\Control\Internal\StatusClient;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Supervisor\Internal\ChildReaper;
use Infocyph\Runwire\Supervisor\Supervisor;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Preserve the production monotonic deadline contract inside test-owned code.
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 */
function runwireControlTestDeadline(float $seconds): int
{
    return MonotonicTime::deadlineAfterSeconds(MonotonicTime::nowNanoseconds(), $seconds);
}

/**
 * A socket pathname can be published before its listener starts accepting.
 * Retry the actual connection, not the filesystem existence check.
 *
 * @return resource
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 * @throws \RuntimeException
 */
function runwireControlTestConnect(string $socket, float $timeoutSeconds = 3.0): mixed
{
    $deadline = runwireControlTestDeadline($timeoutSeconds);
    $errno = 0;
    $error = '';
    // Retry native connection failures during listener startup and report the
    // last socket error if the deadline expires.
    set_error_handler(
        static fn(int $severity, string $message): bool => $severity === E_WARNING
            && str_starts_with($message, 'stream_socket_client(): Unable to connect to unix://'),
        E_WARNING,
    );

    try {
        do {
            $stream = stream_socket_client('unix://' . $socket, $errno, $error, 0.2);
            if (is_resource($stream)) {
                return $stream;
            }
            usleep(10_000);
        } while (MonotonicTime::nowNanoseconds() < $deadline);
    } finally {
        restore_error_handler();
    }

    throw new RuntimeException(sprintf(
        'Unable to connect to control socket: %s (%d).',
        $error !== '' ? $error : 'unknown error',
        $errno,
    ));
}

it('serves bounded runtime control over a protected unix socket', function (int $publicationDelayMicroseconds): void {
    $pid = getmypid();
    if ($pid === false) {
        throw new RuntimeException('Unable to identify the control supervisor test process.');
    }
    $socket = sys_get_temp_dir() . '/runwire-control-test-' . $pid . '-' . bin2hex(random_bytes(4)) . '.sock';
    $resultFile = tempnam(sys_get_temp_dir(), 'runwire-control-result-');
    if ($resultFile === false) {
        throw new RuntimeException('Unable to allocate control result file.');
    }
    if (file_exists($socket)) {
        unlink($socket);
    }

    $clientPid = pcntl_fork();
    if ($clientPid === -1) {
        throw new RuntimeException('Unable to fork control client.');
    }

    if ($clientPid === 0) {
        $request = static function (array $payload) use ($socket): array {
            $stream = runwireControlTestConnect($socket);
            stream_set_timeout($stream, 2);
            $wire = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            if (fwrite($stream, $wire) !== strlen($wire)) {
                throw new RuntimeException('Short control request write.');
            }
            $line = fgets($stream);
            fclose($stream);
            if (!is_string($line)) {
                throw new RuntimeException('Missing control response.');
            }
            $decoded = json_decode(trim($line), true, 32, JSON_THROW_ON_ERROR);
            \PHPUnit\Framework\Assert::assertIsArray($decoded);

            return $decoded;
        };

        try {
            $oversized = runwireControlTestConnect($socket);
            fwrite($oversized, str_repeat('x', 600) . "\n");
            stream_set_timeout($oversized, 1);
            $oversizedReply = fgets($oversized);
            fclose($oversized);
            if ($oversizedReply !== false) {
                throw new RuntimeException('Oversized request unexpectedly received a response.');
            }

            $mode = fileperms($socket);
            $mode = is_int($mode) ? ($mode & 0777) : -1;
            $status = $request(['version' => 1, 'action' => 'status']);
            $runtimeId = $status['runtime_id'] ?? null;
            if (!is_string($runtimeId)) {
                throw new RuntimeException('Status did not return a runtime ID.');
            }
            $cliStatus = StatusClient::read($socket);
            if (($cliStatus['runtime_id'] ?? null) !== $runtimeId) {
                throw new RuntimeException('The status client did not observe the running supervisor.');
            }
            $stale = $request([
                'version' => 1,
                'action' => 'reload',
                'runtime_id' => str_repeat('0', strlen($runtimeId)),
            ]);
            $stop = $request([
                'version' => 1,
                'action' => 'stop',
                'runtime_id' => $runtimeId,
                'force' => false,
            ]);

            if ($publicationDelayMicroseconds > 0) {
                usleep($publicationDelayMicroseconds);
            }
            file_put_contents($resultFile, json_encode(
                compact('mode', 'status', 'stale', 'stop'),
                JSON_THROW_ON_ERROR,
            ));
            (Closure::fromCallable('exit'))(0);
        } catch (Throwable $error) {
            file_put_contents($resultFile, json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR));
            (Closure::fromCallable('exit'))(1);
        }
    }

    try {
        $loop = new SelectLoop();
        $supervisor = (new Supervisor($loop))
            ->control(new ControlOptions($socket, permissions: 0600, maxRequestBytes: 512));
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
            shutdownTimeoutSeconds: 0.3,
        ));
        // Distinguish client-side request failures from a supervisor that
        // accepted a stop request but failed to shut down. An early client
        // error would otherwise leave the parent running until SIGALRM.
        $clientFailureWatcher = $loop->repeat(0.05, static function () use ($resultFile): void {
            $contents = file_get_contents($resultFile);
            if (!is_string($contents) || $contents === '') {
                return;
            }
            $result = json_decode($contents, true, 32);
            $message = is_array($result) ? ($result['error'] ?? null) : null;
            if (is_string($message)) {
                throw new RuntimeException('Control client request failed: ' . $message);
            }
        });

        // A failing control client must never leave the supervisor
        // running until the entire CI quality task times out.
        // Keep this watchdog scoped to the parent process and restore the
        // caller's signal configuration after the test.
        $priorAlarmHandler = pcntl_signal_get_handler(SIGALRM);
        $priorAsyncSignals = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function (): never {
            throw new RuntimeException('Control supervisor did not terminate within 20 seconds.');
        });
        pcntl_alarm(20);

        try {
            $supervisor->run();
        } finally {
            $loop->cancel($clientFailureWatcher);
            pcntl_alarm(0);
            \Infocyph\Runwire\Tests\Support\restoreSignalHandler(SIGALRM, $priorAlarmHandler);
            pcntl_async_signals($priorAsyncSignals);
        }

        if (!ChildReaper::waitForUntil($clientPid, runwireControlTestDeadline(3.0))) {
            throw new RuntimeException('Control client did not exit before the result deadline.');
        }
        $raw = file_get_contents($resultFile);
        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException('Control client did not write a result.');
        }
        $result = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        \PHPUnit\Framework\Assert::assertIsArray($result);
        \PHPUnit\Framework\Assert::assertIsArray($result['status']);
        \PHPUnit\Framework\Assert::assertIsArray($result['stale']);
        \PHPUnit\Framework\Assert::assertIsArray($result['stale']['error']);
        \PHPUnit\Framework\Assert::assertIsArray($result['stop']);
        \PHPUnit\Framework\Assert::assertIsArray($result['stop']['data']);

        expect($result)->not->toHaveKey('error')
            ->and($result['mode'])->toBe(0600)
            ->and($result['status']['ok'])->toBeTrue()
            ->and($result['status']['runtime_id'])->toHaveLength(32)
            ->and($result['stale']['ok'])->toBeFalse()
            ->and($result['stale']['error']['code'])->toBe('runtime_mismatch')
            ->and($result['stop']['data']['accepted'])->toBeTrue()
            ->and(file_exists($socket))->toBeFalse()
            ->and($supervisor->status()->workers)->toBe([]);
    } finally {
        if (!ChildReaper::waitForUntil($clientPid, runwireControlTestDeadline(0.0))) {
            posix_kill($clientPid, SIGKILL);
            if (!ChildReaper::waitForUntil($clientPid, runwireControlTestDeadline(1.0))) {
                throw new RuntimeException('Control client did not exit after cleanup.');
            }
        }
        if (file_exists($socket)) {
            unlink($socket);
        }
        if (file_exists($resultFile)) {
            unlink($resultFile);
        }
    }
})->with(['immediate publication' => 0, 'delayed publication' => 50_000]);

it('retries a control client when the socket exists before listen readiness', function (): void {
    $socket = sys_get_temp_dir() . '/runwire-control-not-ready-' . bin2hex(random_bytes(6)) . '.sock';
    $errno = 0;
    $error = '';
    $bound = stream_socket_server('unix://' . $socket, $errno, $error, STREAM_SERVER_BIND);
    \PHPUnit\Framework\Assert::assertIsResource($bound);
    expect(file_exists($socket))->toBeTrue();

    $serverPid = pcntl_fork();
    if ($serverPid === -1) {
        fclose($bound);
        unlink($socket);

        throw new RuntimeException('Unable to fork delayed control listener.');
    }
    if ($serverPid === 0) {
        fclose($bound);
        usleep(100_000);
        unlink($socket);
        $listener = stream_socket_server('unix://' . $socket, $errno, $error);
        if (!is_resource($listener)) {
            (Closure::fromCallable('exit'))(1);
        }
        $accepted = stream_socket_accept($listener, 2.0);
        $connected = false;
        if (is_resource($accepted)) {
            $connected = true;
            fwrite($accepted, "ready\n");
            fclose($accepted);
        }
        fclose($listener);
        (Closure::fromCallable('exit'))($connected ? 0 : 1);
    }

    fclose($bound);
    $client = null;

    try {
        $client = runwireControlTestConnect($socket, 2.0);
        stream_set_timeout($client, 2);
        expect(fgets($client))->toBe("ready\n");
    } finally {
        if (is_resource($client)) {
            fclose($client);
        }
        if (!ChildReaper::waitForUntil($serverPid, runwireControlTestDeadline(3.0))) {
            posix_kill($serverPid, SIGKILL);
            ChildReaper::waitForUntil($serverPid, runwireControlTestDeadline(1.0));
        }
        if (file_exists($socket)) {
            unlink($socket);
        }
    }
});

it('rejects unsafe control options', function (): void {
    runwireOwnedControlServerTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedControlServerTestCase01(): void
{
    expect(fn() => new ControlOptions('relative.sock'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new ControlOptions('/tmp/runwire.sock', permissions: 0666))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new ControlOptions('/tmp/runwire.sock', maxRequestBytes: 128))->toThrow(InvalidArgumentException::class);
}

it('rolls back a control socket when the reactor rejects its accept watcher', function (): void {
    $path = sys_get_temp_dir() . '/runwire-control-rollback-' . bin2hex(random_bytes(6)) . '.sock';
    $reactor = new Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $control = new \Infocyph\Runwire\Control\ControlServer(new ControlOptions($path));
    $supervisor = new Supervisor($loop);

    try {
        $reactor->rejectNextAdd = true;
        expect(fn() => $control->open($loop, $supervisor))->toThrow(RuntimeException::class, 'failed to register')
            ->and(file_exists($path))->toBeFalse()
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
        $control->open($loop, $supervisor);
        expect(file_exists($path))->toBeTrue()
            ->and($loop->diagnostics()->readWatchers)->toBe(1);
    } finally {
        $control->close();
    }
    expect(file_exists($path))->toBeFalse()
        ->and($loop->diagnostics()->readWatchers)->toBe(0);
});

it('revokes control authority and removes the owned Unix path even on reactor cancellation rejection', function (): void {
    $path = sys_get_temp_dir() . '/runwire-control-retire-' . bin2hex(random_bytes(6)) . '.sock';
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $server = new \Infocyph\Runwire\Control\ControlServer(new ControlOptions($path));
    $server->open($loop, new Supervisor($loop));

    try {
        $reactor->rejectDeleteIn = 1;
        expect($server->close(...))->toThrow(RuntimeException::class);
        clearstatcache(true, $path);
        expect(file_exists($path))->toBeFalse()
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
        $server->close();
    } finally {
        $server->close();
    }
});
