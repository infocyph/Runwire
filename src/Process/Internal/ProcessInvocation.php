<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Closure;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Process\ProcessControl;
use Infocyph\Runwire\Process\ProcessPolicy;
use Infocyph\Runwire\Process\ProcessResult;
use Infocyph\Runwire\Process\TerminalOptions;
use Throwable;

/** @internal Owns one validated subprocess and its complete I/O and cleanup state. */
final class ProcessInvocation
{
    private ?int $retirementDeadline = null;

    /** @param array<int, resource> $pipes */
    private function __construct(
        private readonly ProcessPolicy $policy,
        private readonly InputSource $input,
        private readonly ProcessHandle $handle,
        private readonly ?ProcessSignals $signals,
        private readonly ProcessExecution $execution,
        private readonly ProcessIo $io,
        private array $pipes,
    ) {}

    /**
     * Acquire subprocess resources with rollback on partial launch.
     * @throws \Throwable
     */
    public static function open(PreparedCommand $prepared, ProcessPolicy $policy, ?callable $stdoutConsumer, ?callable $stderrConsumer, ?ProcessControl $control, ?LoopInterface $loop = null): self
    {
        return self::openInternal($prepared, $policy, $stdoutConsumer, $stderrConsumer, $control, $loop, null);
    }

    /**
     * Launch a real controlling terminal using the same bounded invocation and retirement owners.
     * @throws \Throwable
     */
    public static function openTerminal(PreparedCommand $prepared, ProcessPolicy $policy, TerminalOptions $options, ?callable $stdoutConsumer, ?ProcessControl $control, LoopInterface $loop): self
    {
        return self::openInternal($prepared, $policy, $stdoutConsumer, null, $control, $loop, new NativeTerminal($options));
    }

    /** @throws \Throwable */
    public function advance(): ?ProcessResult
    {
        return $this->execution->advanceNonblocking($this->pipes, $this->io);
    }

    /**
     * Begin exceptional retirement while retaining the native handle until reap or deadline.
     * The caller already owns the primary failure; cleanup errors must not replace it.
     * @throws \Throwable
     */
    public function beginRetirement(): void
    {
        $this->retirementDeadline = MonotonicTime::deadlineAfterSeconds(
            MonotonicTime::nowNanoseconds(),
            $this->policy->postKillWaitSeconds,
        );

        $failure = null;

        try {
            $this->handle->abort();
        } catch (Throwable $error) {
            $failure = $error;
        }

        try {
            ProcessIo::closePipes($this->pipes);
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Request cancellation on the next supervision turn. */
    public function cancel(): void
    {
        $this->execution->requestCancellation();
    }

    /** @throws \Throwable */
    public function close(?Throwable $failure, bool $wait): void
    {
        self::finishRun(
            $this->input,
            $this->pipes,
            $this->handle,
            $this->signals,
            $failure,
            $this->policy,
            $wait,
            $this->retirementDeadline === null,
        );
    }

    /** @throws \Throwable */
    public function execute(?CoroutineScope $scope): ProcessResult
    {
        return $this->execution->executeIo($this->pipes, $this->io, $scope);
    }

    /**
     * @return array{read:list<resource>,write:list<resource>,micros:int}
     * @throws \Throwable
     */
    public function readiness(): array
    {
        return $this->io->readiness($this->pipes, $this->execution->nextWaitMicros());
    }

    /**
     * Resize the owned native PTY, sending the kernel's terminal window-change notification.
     * @throws \Throwable
     */
    public function resizeTerminal(int $rows, int $columns): void
    {
        $this->io->resizeTerminal($this->pipes, $rows, $columns);
    }

    /**
     * Retain native ownership across a cancelled task's bounded cleanup waits.
     * @throws \Throwable
     */
    public function retireInScope(CoroutineScope $scope): void
    {
        $this->beginRetirement();
        while (($delay = $this->retirementDelay()) > 0.0) {
            $scope->sleepForCleanup($delay);
        }
    }

    /**
     * Return zero when reap or deadline is reached; otherwise the bounded next poll delay.
     * @throws \Throwable
     */
    public function retirementDelay(): float
    {
        if ($this->retirementDeadline === null || $this->handle->stopped()) {
            return 0.0;
        }

        return min(0.01, max(0.0, ($this->retirementDeadline - MonotonicTime::nowNanoseconds()) / MonotonicTime::NANOSECONDS_PER_SECOND));
    }

    /**
     * Sample existing portable I/O and descriptor ownership counters without kernel probes.
     * @return array{elapsedSeconds:float,inputProducedBytes:int,stdoutBytes:int,stderrBytes:int,retainedOutputBytes:int,openPipes:int}
     */
    public function sampleResources(): array
    {
        return [
            'elapsedSeconds' => $this->execution->elapsedSeconds(),
            'inputProducedBytes' => $this->input->bytesProduced(),
            'stdoutBytes' => $this->io->stdout->bytes(),
            'stderrBytes' => $this->io->stderr->bytes(),
            'retainedOutputBytes' => strlen($this->io->stdout->capture()) + strlen($this->io->stderr->capture()),
            'openPipes' => count($this->pipes),
        ];
    }

    private static function closure(?callable $consumer): ?Closure
    {
        return $consumer === null ? null : Closure::fromCallable($consumer);
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    private static function finishRun(InputSource $input, array &$pipes, ?ProcessHandle $handle, ?ProcessSignals $signals, ?Throwable $primary, ProcessPolicy $policy, bool $wait, bool $terminate = true): void
    {
        $failure = $primary;
        if ($terminate && $primary !== null && $handle !== null) {
            try {
                $handle->abort();
                if ($wait) {
                    $handle->awaitStopped($policy->postKillWaitSeconds);
                }
            } catch (Throwable) {
                // The original process failure remains primary; remaining cleanup must still run.
            }
        }

        try {
            $input->close();
        } catch (Throwable $cleanupFailure) {
            $failure ??= $cleanupFailure;
        }

        try {
            ProcessIo::closePipes($pipes);
        } catch (Throwable $cleanupFailure) {
            $failure ??= $cleanupFailure;
        }

        try {
            $handle?->close(wait: false);
        } catch (Throwable $cleanupFailure) {
            $failure ??= $cleanupFailure;
        }

        try {
            $signals?->close();
        } catch (Throwable $cleanupFailure) {
            $failure ??= $cleanupFailure;
        }
        if ($primary === null && $failure !== null) {
            throw $failure;
        }
    }

    /**
     * @throws \Throwable
     */
    private static function openInternal(PreparedCommand $prepared, ProcessPolicy $policy, ?callable $stdoutConsumer, ?callable $stderrConsumer, ?ProcessControl $control, ?LoopInterface $loop, ?NativeTerminal $terminal): self
    {
        $command = $prepared->command;
        $input = new InputSource($command->stdin, $policy->maxStdinBytes);
        $handle = null;
        $pipes = [];
        $signals = null;

        try {
            if ($control?->handleSignals === true) {
                $signals = new ProcessSignals();
                $signals->open();
            }
            $stdout = new OutputSink($command->stdoutMode, self::closure($stdoutConsumer));
            $stderr = new OutputSink($command->stderrMode, self::closure($stderrConsumer));
            if ($terminal === null) {
                ProcessLauncher::start($prepared, $handle, $pipes);
            } else {
                ProcessLauncher::startTerminal($prepared, $terminal, $handle, $pipes);
            }
            $execution = new ProcessExecution($policy, $command, $handle, $control, $signals);
            $io = $execution->createIo($input, $stdout, $stderr);
            if ($terminal !== null) {
                $io->attachTerminal($terminal);
            }

            return new self($policy, $input, $handle, $signals, $execution, $io, $pipes);
        } catch (Throwable $error) {
            self::finishRun($input, $pipes, $handle, $signals, $error, $policy, $loop === null);
            if ($loop !== null) {
                DetachedProcessReaper::schedule($loop);
            }

            throw $error;
        }
    }
}
