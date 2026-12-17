<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\ProcessException;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Process\Command;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\ProcessControl;
use Infocyph\Runwire\Process\ProcessPolicy;
use Infocyph\Runwire\Process\ProcessResult;

/**
 * Owns one execution's supervision clock and termination transitions.
 *
 * @internal
 */
final class ProcessExecution
{
    private const int POLL_MICROS = 50_000;

    private readonly int $startedAt;

    private readonly ProcessTermination $termination;

    private bool $cancellationRequested = false;

    private ?int $nextHeartbeatAt;

    private int $nextWaitMicros = 0;

    private ?int $postExitDeadline = null;

    /** @throws \Throwable */
    public function __construct(
        private readonly ProcessPolicy $policy,
        private readonly Command $command,
        private readonly ProcessHandle $process,
        private readonly ?ProcessControl $control,
        private readonly ?ProcessSignals $signals,
    ) {
        $this->startedAt = MonotonicTime::nowNanoseconds();
        $deadline = $control?->unlimitedTimeout === true ? null : MonotonicTime::deadlineAfterSeconds($this->startedAt, $command->timeoutSeconds);
        $this->termination = new ProcessTermination($policy, $deadline);
        $this->nextHeartbeatAt = $control?->heartbeatIntervalNanoseconds === null ? null : $this->startedAt;
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    public function advanceNonblocking(array &$pipes, ProcessIo $io): ?ProcessResult
    {
        return $this->advance($pipes, $io, false);
    }

    /** Create the I/O budget for this invocation. */
    public function createIo(InputSource $input, OutputSink $stdout, OutputSink $stderr): ProcessIo
    {
        return new ProcessIo(
            $input,
            $stdout,
            $stderr,
            $this->command->maxOutputBytes,
            $this->control?->unlimitedStreaming === true ? PHP_INT_MAX : $this->control?->streamLimitBytes,
            $this->control?->idleTimeoutNanoseconds === null ? null : $this->startedAt,
        );
    }

    /** Return elapsed monotonic execution time without altering supervision state. */
    public function elapsedSeconds(): float
    {
        return (MonotonicTime::nowNanoseconds() - $this->startedAt) / MonotonicTime::NANOSECONDS_PER_SECOND;
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    public function execute(array &$pipes, InputSource $input, OutputSink $stdout, OutputSink $stderr): ProcessResult
    {
        return $this->executeIo($pipes, $this->createIo($input, $stdout, $stderr), null);
    }

    /**
     * Drive the same bounded execution state without blocking the coroutine loop.
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    public function executeCooperatively(array &$pipes, InputSource $input, OutputSink $stdout, OutputSink $stderr, CoroutineScope $scope): ProcessResult
    {
        return $this->executeIo($pipes, $this->createIo($input, $stdout, $stderr), $scope);
    }

    /**
     * Drive a prepared invocation with the blocking or coroutine driver.
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    public function executeIo(array &$pipes, ProcessIo $io, ?CoroutineScope $scope): ProcessResult
    {
        while (($result = $this->advance($pipes, $io, $scope === null)) === null) {
            if ($scope !== null) {
                $io->waitInScope($scope, $pipes, $this->nextWaitMicros);
            }
        }

        return $result;
    }

    /** Return the next status/deadline fallback interval. */
    public function nextWaitMicros(): int
    {
        return $this->nextWaitMicros;
    }

    /** Request cancellation without closing live pipes inside caller callbacks. */
    public function requestCancellation(): void
    {
        $this->cancellationRequested = true;
    }

    /**
     * Advance one bounded supervision and I/O turn.
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    private function advance(array &$pipes, ProcessIo $io, bool $blocking): ?ProcessResult
    {
        $now = MonotonicTime::nowNanoseconds();
        $status = $this->process->status();
        $running = $status['running'];
        $now = $this->observeControls($running, $now);
        $io->checkTerminalStartup($pipes, $this->termination->reason() === TerminationReason::EXITED);
        if ($running && $this->process->isTerminal()) {
            $this->process->trackTerminalDescendants($now);
        }
        $treeActive = !$running && $this->process->hasLiveDescendants();
        $this->observeTerminalDescendants($treeActive, $now);
        $this->termination->observe($this->process, $this->command, $running || $treeActive, $now);
        $idleDeadline = $this->observeIdle($io->lastActivityAt, $running, $now);
        $this->closeFinishedPipes($pipes, $io, $running, $treeActive, $now);
        if ($this->finished($running || $treeActive, $pipes, $this->postExitDeadline, $now)) {
            if (isset($pipes[3])) {
                throw new ProcessStartException('Native terminal startup did not complete.');
            }

            return $this->result($status, $io);
        }

        $overflowed = $io->pump($pipes, $blocking ? $this->waitMicros($now, $running, $treeActive, $idleDeadline) : 0);
        $this->termination->observeOutputLimit($this->process, $this->command, $overflowed, $running);
        if (!$blocking) {
            $this->nextWaitMicros = $this->waitMicros(
                MonotonicTime::nowNanoseconds(),
                $running,
                $treeActive,
                $this->idleDeadline($io->lastActivityAt),
            );
        }

        return null;
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    private function closeFinishedPipes(array &$pipes, ProcessIo $io, bool $running, bool $treeActive, int $now): void
    {
        if (isset($pipes[0]) && (!$running || $this->termination->reason() !== TerminationReason::EXITED)) {
            $io->closeInput($pipes);
        }
        if ($running) {
            return;
        }

        $this->postExitDeadline ??= MonotonicTime::deadlineAfterSeconds($now, $this->policy->postExitDrainSeconds);
        if ($treeActive && $now >= $this->postExitDeadline) {
            ProcessIo::closePipes($pipes);
        }
    }

    /**
     * @param array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int} $status
     */
    private function exitCode(array $status, ?int $closeCode): ?int
    {
        if (PHP_OS_FAMILY !== 'Windows' && $status['signaled']) {
            return null;
        }
        $statusCode = $status['exitcode'];
        if ($statusCode >= 0 || (PHP_OS_FAMILY === 'Windows' && $statusCode !== -1)) {
            return $statusCode;
        }

        if ($closeCode === null || $closeCode === -1) {
            return null;
        }

        return $closeCode >= 0 || PHP_OS_FAMILY === 'Windows' ? $closeCode : null;
    }

    /** @param array<int, resource> $pipes */
    private function finished(bool $running, array $pipes, ?int $postExitDeadline, int $now): bool
    {
        if ($running) {
            return false;
        }
        $hasOutputPipes = isset($pipes[1]) || isset($pipes[2]);

        return !$hasOutputPipes || ($postExitDeadline !== null && $now >= $postExitDeadline);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    private function idleDeadline(?int $activity): ?int
    {
        $timeout = $this->control?->idleTimeoutNanoseconds;

        return $activity === null || $timeout === null ? null : MonotonicTime::addNanoseconds($activity, $timeout);
    }

    /** @throws \Throwable */
    private function observeControls(bool $running, int $now): int
    {
        if ($this->signals?->received() !== null) {
            $this->termination->request($this->process, $this->command, TerminationReason::INTERRUPTED, $now, $running);
        }
        $control = $this->control;
        if (!$running || $this->termination->reason() !== TerminationReason::EXITED) {
            return $now;
        }

        if ($this->cancellationRequested || $control?->isCancelled($now) === true) {
            $this->termination->request($this->process, $this->command, TerminationReason::CANCELLED, MonotonicTime::nowNanoseconds(), true);

            return MonotonicTime::nowNanoseconds();
        }

        return $control === null ? $now : $this->renewHeartbeat($control, MonotonicTime::nowNanoseconds());
    }

    /** @throws \Throwable */
    private function observeIdle(?int $activity, bool $running, int $now): ?int
    {
        $deadline = $this->idleDeadline($activity);
        if ($running && $deadline !== null && $now >= $deadline) {
            $this->termination->request($this->process, $this->command, TerminationReason::IDLE_TIMEOUT, $now, true);
        }

        return $deadline;
    }

    /**
     * On normal terminal leader exit, retire identified live jobs rather than orphaning them.
     * @throws \Throwable
     */
    private function observeTerminalDescendants(bool $treeActive, int $now): void
    {
        if (!$treeActive || !$this->process->isTerminal() || $this->termination->reason() !== TerminationReason::EXITED) {
            return;
        }
        if (($this->postExitDeadline !== null && $now >= $this->postExitDeadline) || !$this->process->abort()) {
            throw new ProcessException('Unable to retire owned native terminal jobs within the drain budget.');
        }
    }

    private function pollMicros(int $now, ?int ...$deadlines): int
    {
        $micros = self::POLL_MICROS;
        foreach ($deadlines as $deadline) {
            if ($deadline === null || $deadline <= 0) {
                continue;
            }
            $until = max(0, $deadline - $now);
            $micros = min($micros, (int) ceil($until / 1_000));
        }

        return max(0, $micros);
    }

    /** @throws \Throwable */
    private function renewHeartbeat(ProcessControl $control, int $now): int
    {
        $interval = $control->heartbeatIntervalNanoseconds;
        $heartbeat = $control->heartbeat;
        if ($this->nextHeartbeatAt === null || $now < $this->nextHeartbeatAt || $heartbeat === null || $interval === null) {
            return $now;
        }
        $renewed = $heartbeat();
        $now = MonotonicTime::nowNanoseconds();
        if (!$renewed) {
            $this->termination->request($this->process, $this->command, TerminationReason::HEARTBEAT_LOST, $now, true);

            return MonotonicTime::nowNanoseconds();
        }
        $this->nextHeartbeatAt = MonotonicTime::addNanoseconds($now, $interval);

        return $now;
    }

    /**
     * @param array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int} $status
     * @throws \Throwable
     */
    private function result(array $status, ProcessIo $io): ProcessResult
    {
        $closeCode = $this->process->close();
        $signal = $status['signaled'] ? $status['termsig'] : null;

        return new ProcessResult(
            exitCode: $this->exitCode($status, $closeCode),
            stdout: $io->stdout->capture(),
            stderr: $io->stderr->capture(),
            stdoutBytes: $io->stdout->bytes(),
            stderrBytes: $io->stderr->bytes(),
            stdoutTruncated: $io->stdout->truncated(),
            stderrTruncated: $io->stderr->truncated(),
            terminationReason: $this->termination->reason(),
            terminationSignal: $signal === 0 ? null : $signal,
            durationSeconds: $this->elapsedSeconds(),
            interruptionSignal: $this->termination->reason() === TerminationReason::INTERRUPTED ? $this->signals?->received() : null,
        );
    }

    private function waitMicros(int $now, bool $running, bool $treeActive, ?int $idleDeadline): int
    {
        $drain = $this->postExitDeadline;
        if ($treeActive && $drain !== null && $now >= $drain) {
            $drain = null;
        }
        $deadlines = $this->termination->deadlines($drain, $treeActive);
        if (!$running || $this->termination->reason() !== TerminationReason::EXITED) {
            return $this->pollMicros($now, ...$deadlines);
        }
        $token = $this->control?->token?->deadline()->monotonicNanoseconds;

        return $this->pollMicros($now, $token !== null && $token > $now ? $token : null, $this->nextHeartbeatAt, $idleDeadline, ...$deadlines);
    }
}
