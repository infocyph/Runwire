<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use LogicException;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/** Reject retirement timer registration while delegating other real loop work. */
final readonly class ExecutorRetirementTest implements LoopInterface
{
    public function __construct(private SelectLoop $loop) {}

    #[\Override]
    public function cancel(int $id): bool
    {
        return $this->loop->cancel($id);
    }

    /**
     * @throws \OverflowException
     */
    #[\Override]
    public function defer(callable $callback): int
    {
        return $this->loop->defer($callback);
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function delay(float $seconds, callable $callback): int
    {
        throw new RuntimeException('Retirement timer registration rejected.');
    }

    #[\Override]
    public function now(): float
    {
        return $this->loop->now();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function onReadable(mixed $stream, callable $callback): int
    {
        return $this->loop->onReadable($stream, $callback);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function onWritable(mixed $stream, callable $callback): int
    {
        return $this->loop->onWritable($stream, $callback);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    #[\Override]
    public function repeat(float $interval, callable $callback): int
    {
        return $this->loop->repeat($interval, $callback);
    }

    /**
     * @throws \Throwable
     */
    #[\Override]
    public function run(): void
    {
        $this->loop->run();
    }

    #[\Override]
    public function stop(): void
    {
        $this->loop->stop();
    }
}

it('retains executor retirement ownership on failed timer registration and closes explicitly', function (): void {
    $native = new SelectLoop();
    $loop = new ExecutorRetirementTest($native);
    $executor = new ProcessExecutor($loop, 1, 2);
    $retiring = new ReflectionProperty(ProcessExecutor::class, 'retiringProcesses');
    $seen = [];
    $drained = false;
    try {
        $completion = static function (mixed $value, ?Throwable $error) use (&$seen): void {
            expect($value)->toBeNull();
            $seen[] = $error;
        };
        $job = $executor->submit('sleep', ['milliseconds' => 500], $completion);
        $executor->submit('sleep', ['milliseconds' => 1], $completion);
        $executor->onDrained(static function () use (&$drained): void {
            $drained = true;
        });
        $loop->defer(static function () use ($executor, $job, $retiring): void {
            expect($executor->cancel($job))->toBeTrue()
                ->and($retiring->getValue($executor))->toHaveCount(1)
                ->and(fn() => $executor->submit('sleep', ['milliseconds' => 1], static function (): void {}))->toThrow(LogicException::class);
        });
        $loop->run();
        expect($seen)->toHaveCount(2)
            ->and($seen[0])->toBeInstanceOf(RuntimeException::class)
            ->and($seen[1])->toBeInstanceOf(RuntimeException::class)
            ->and($retiring->getValue($executor))->toHaveCount(1)
            ->and($executor->resourceSnapshot()['jobs'])->toBe(0)
            ->and($executor->resourceSnapshot()['retainedPacketBytes'])->toBe(0)
            ->and($drained)->toBeFalse();
        $executor->close();
        $loop->run();
        expect($drained)->toBeTrue()
            ->and($retiring->getValue($executor))->toBe([])
            ->and($native->diagnostics()->timersActive)->toBe(0)
            ->and($native->diagnostics()->readWatchers)->toBe(0)
            ->and($native->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $executor->close();
    }
});
