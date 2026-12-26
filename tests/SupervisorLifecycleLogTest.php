<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Internal\StreamWriter;
use Infocyph\Runwire\Supervisor\Enum\SupervisorEventType;
use Infocyph\Runwire\Supervisor\Internal\LifecycleEmitter;
use Infocyph\Runwire\Supervisor\Internal\LifecycleLog;
use Infocyph\Runwire\Supervisor\RestartPolicy;
use Infocyph\Runwire\Supervisor\Supervisor;
use Infocyph\Runwire\Supervisor\SupervisorEvent;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;

it('writes correlated supervisor events around a worker restart and shutdown', function (): void {
    [$sink, $reader] = lifecycleLogPair();
    $loop = new SelectLoop();
    $supervisor = new Supervisor($loop);
    expect($supervisor->lifecycleLogDroppedEvents())->toBeNull();
    $supervisor->logTo($sink);
    $seen = 0;
    $supervisor->onEvent(static function (SupervisorEvent $event) use ($loop, $supervisor, &$seen): void {
        if ($event->type !== SupervisorEventType::WORKER_READY || $event->pid === null) {
            return;
        }
        if (++$seen === 1) {
            $pid = $event->pid;
            $loop->defer(static function () use ($pid): void {
                posix_kill($pid, SIGKILL);
            });

            return;
        }
        $loop->defer(static function () use ($supervisor): void {
            $supervisor->stop();
        });
    });
    $supervisor->group(WorkerGroup::callbacks(
        'logging',
        1,
        static function (WorkerContext $context): void {
            while (!$context->stopping()) {
                usleep(1_000);
            }
        },
        restartPolicy: new RestartPolicy(maxRestarts: 2, initialBackoffSeconds: 0.001, maxBackoffSeconds: 0.01),
    ));
    $timeout = $loop->delay(3, static function () use ($supervisor): void {
        $supervisor->stop(true);
    });

    try {
        $supervisor->run();
        $lines = stream_get_contents($reader);
        Assert::assertIsString($lines);
        $events = [];
        $runtimeId = $supervisor->status()->runtimeId;
        foreach (explode("\n", trim($lines)) as $line) {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            Assert::assertIsArray($record);
            expect($record['runtime_id'])->toBe($runtimeId);
            Assert::assertIsString($record['event']);
            $events[] = $record['event'];
        }
        expect($seen)->toBe(2)
            ->and($supervisor->lifecycleLogDroppedEvents())->toBe(0)
            ->and($events[0])->toBe('supervisor_starting')
            ->and($events)->toContain('worker_ready', 'worker_restart_scheduled', 'supervisor_stopping')
            ->and(end($events))->toBe('supervisor_stopped')
            ->and($lines)->toContain('"group":"logging"', '"slot":0', '"exit_reason":');
    } finally {
        $loop->cancel($timeout);
        fclose($sink);
        fclose($reader);
    }
});

it('bounds the log buffer under backpressure and resumes writing when the collector reads', function (): void {
    [$sink, $reader] = lifecycleLogPair();
    $loop = new SelectLoop();
    $logger = new LifecycleLog($sink, $loop, 'stalled-collector');
    $emitter = new LifecycleEmitter();

    try {
        $block = str_repeat('x', 65_536);
        do {
            $written = StreamWriter::write($sink, $block);
            Assert::assertIsInt($written);
        } while ($written > 0);

        $logger->start($emitter);
        $emitter->emit(new SupervisorEvent(SupervisorEventType::REQUEST_DEADLINE_EXCEEDED, 0.0, requestId: 'private-request'));
        for ($index = 0; $index < 300; ++$index) {
            $emitter->emit(new SupervisorEvent(SupervisorEventType::WORKER_READY, (float) $index, slot: $index));
        }

        $loop->delay(0.1, $loop->stop(...));
        $loop->run();

        expect($logger->dropped())->toBe(44);
        stream_get_contents($reader);

        $loop->delay(0.1, $loop->stop(...));
        $loop->run();
        $delivered = stream_get_contents($reader);
        Assert::assertIsString($delivered);
        expect($delivered)->toStartWith('{"version":1,"runtime_id":"stalled-collector","event":"worker_ready"')
            ->toContain('"slot":0')
            ->not->toContain('private-request');
    } finally {
        $logger->finish();
        fclose($sink);
        fclose($reader);
    }
});

it('rejects a regular file as a lifecycle log sink', function (): void {
    $file = tmpfile();
    Assert::assertIsResource($file);

    try {
        expect(fn() => (new Supervisor())->logTo($file))->toThrow(InvalidArgumentException::class);
    } finally {
        fclose($file);
    }
});

it('accounts for a disconnected collector without surfacing a transport error', function (): void {
    [$sink, $reader] = lifecycleLogPair();
    fclose($reader);
    $loop = new SelectLoop();
    $logger = new LifecycleLog($sink, $loop, 'disconnected-collector');
    $emitter = new LifecycleEmitter();

    try {
        $logger->start($emitter);
        $emitter->emit(new SupervisorEvent(SupervisorEventType::WORKER_EXITED, 1.0));
        $loop->delay(0.1, $loop->stop(...));
        $loop->run();
        expect($logger->dropped())->toBe(1);

        $emitter->emit(new SupervisorEvent(SupervisorEventType::WORKER_RESTART_SCHEDULED, 2.0));
        expect($logger->dropped())->toBe(2);
    } finally {
        $logger->finish();
        fclose($sink);
    }
});

/** @return array{resource, resource} */
function lifecycleLogPair(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    Assert::assertIsArray($pair);
    [$sink, $reader] = $pair;
    stream_set_blocking($sink, false);
    stream_set_blocking($reader, false);

    return [$sink, $reader];
}
