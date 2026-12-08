<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process;

use Closure;
use Infocyph\Runwire\Exception\ProcessException;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Process\Enum\IoMode;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\Internal\CommandValidator;
use Infocyph\Runwire\Process\Internal\InputSource;
use Infocyph\Runwire\Process\Internal\OutputSink;
use Infocyph\Runwire\Process\Internal\PreparedCommand;
use Infocyph\Runwire\Process\Internal\ProcessHandle;
use Infocyph\Runwire\Process\Internal\ProcessSignals;
use Infocyph\Runwire\Process\Internal\ProcessTermination;
use Throwable;

/**
 * Executes validated child-process commands with bounded I/O and termination handling.
 */
final readonly class ProcessRunner
{
    private const int IO_CHUNK_BYTES = 65_536;

    private const int POLL_MICROS = 50_000;

    private ProcessPolicy $policy;

    private CommandValidator $validator;

    /**
     * Creates a process runner using the supplied execution policy.
     */
    public function __construct(?ProcessPolicy $policy = null)
    {
        $this->policy = $policy ?? new ProcessPolicy();
        $this->validator = new CommandValidator($this->policy);
    }

    /**
     * Executes a command and returns its captured execution result.
     * @throws \Throwable
     */
    public function run(Command $command, ?callable $stdoutConsumer = null, ?callable $stderrConsumer = null, ?ProcessControl $control = null): ProcessResult
    {
        $this->ensureProcessFunctions();
        $prepared = $this->validator->validate($command);
        $this->validateConsumer($command->stdoutMode, $stdoutConsumer, 'stdout');
        $this->validateConsumer($command->stderrMode, $stderrConsumer, 'stderr');
        if (PHP_OS_FAMILY === 'Windows'
            && ($command->stdin !== null
                || !in_array($command->stdoutMode, [IoMode::INHERIT, IoMode::NULL], true)
                || !in_array($command->stderrMode, [IoMode::INHERIT, IoMode::NULL], true))) {
            throw new ProcessStartException('Bounded subprocess pipes are not supported on Windows; select inherited or null standard streams.');
        }

        if ($control?->unlimitedTimeout === true && !$this->policy->allowUnlimitedTimeout) {
            throw new ProcessStartException('Unlimited process timeout is not allowed by policy.');
        }
        if ($control?->unlimitedStreaming === true && !$this->policy->allowUnlimitedStreaming) {
            throw new ProcessStartException('Unlimited process streaming is not allowed by policy.');
        }
        if ($control?->streamLimitBytes !== null && $control->streamLimitBytes > $this->policy->maxOutputBytes - $command->maxOutputBytes) {
            throw new ProcessStartException('Combined capture and stream limits exceed process policy.');
        }

        if ($control?->isCancelled() === true) {
            return new ProcessResult(
                exitCode: null,
                stdout: '',
                stderr: '',
                stdoutBytes: 0,
                stderrBytes: 0,
                stdoutTruncated: false,
                stderrTruncated: false,
                terminationReason: TerminationReason::CANCELLED,
                terminationSignal: null,
                durationSeconds: 0.0,
            );
        }

        if ($control?->idleTimeoutNanoseconds !== null
            && $command->stdoutMode !== IoMode::CAPTURE && $command->stdoutMode !== IoMode::STREAM && $command->stdoutMode !== IoMode::CAPTURE_AND_STREAM
            && $command->stderrMode !== IoMode::CAPTURE && $command->stderrMode !== IoMode::STREAM && $command->stderrMode !== IoMode::CAPTURE_AND_STREAM
            && $command->stdin === null) {
            throw new ProcessStartException('Idle timeout requires at least one observable process stream.');
        }

        $input = new InputSource($command->stdin, $this->policy->maxStdinBytes);
        $handle = null;
        $pipes = [];
        $signals = null;
        $failure = null;

        try {
            if ($control?->handleSignals === true) {
                $signals = new ProcessSignals();
                $signals->open();
            }
            $stdout = new OutputSink($command->stdoutMode, self::closure($stdoutConsumer));
            $stderr = new OutputSink($command->stderrMode, self::closure($stderrConsumer));
            $this->start($prepared, $handle, $pipes);

            return $this->execute($prepared, $handle, $pipes, $input, $stdout, $stderr, $control, $signals);
        } catch (Throwable $exception) {
            $failure = $exception;

            throw $exception;
        } finally {
            $this->finishRun($input, $pipes, $handle, $signals, $failure);
        }
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Throwable
     */
    private function finishRun(InputSource $input, array &$pipes, ?ProcessHandle $handle, ?ProcessSignals $signals, ?Throwable $primary): void
    {
        $failure = $primary;
        if ($primary !== null && $handle !== null) {
            try {
                $handle->abort();
                $handle->awaitStopped($this->policy->postKillWaitSeconds);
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
            $this->closePipes($pipes);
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

    private static function closure(?callable $consumer): ?Closure
    {
        return $consumer === null ? null : Closure::fromCallable($consumer);
    }

    /** The producer may release an input handle between event-loop iterations. */
    private static function isOpenResource(mixed $resource): bool
    {
        return is_resource($resource);
    }

    /** Return the platform-specific operating system null device. */
    private static function nullDevice(): string
    {
        return ['/' => '/dev/null', '\\' => 'NUL'][DIRECTORY_SEPARATOR];
    }

    /** @param array<int, resource> $pipes */
    private function closePipe(array &$pipes, int $index): void
    {
        $pipe = $pipes[$index] ?? null;
        unset($pipes[$index]);
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }

    /** @param array<int, resource> $pipes */
    private function closePipes(array &$pipes): void
    {
        foreach (array_keys($pipes) as $index) {
            $this->closePipe($pipes, $index);
        }
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function consumeOutput(array &$pipes, int $index, OutputSink $sink, int $limit, int &$accepted, ?int &$lastActivityAt, ?int $streamLimit, int &$streamAccepted): bool
    {
        $chunk = fread($pipes[$index], self::IO_CHUNK_BYTES);
        if ($chunk === false) {
            throw new ProcessException('Unable to read child-process output.');
        }
        if ($chunk === '' && feof($pipes[$index])) {
            $this->closePipe($pipes, $index);

            return false;
        }
        if ($chunk === '') {
            return false;
        }
        if ($lastActivityAt !== null) {
            $lastActivityAt = MonotonicTime::nowNanoseconds();
        }
        $length = strlen($chunk);
        if ($streamLimit !== null && ($sink->mode === IoMode::STREAM || $sink->mode === IoMode::CAPTURE_AND_STREAM)) {
            $streamAllowed = min($length, $streamLimit - $streamAccepted);
            $streamAccepted += $streamAllowed;
            if ($sink->mode === IoMode::STREAM) {
                $sink->consume($chunk, $streamAllowed);

                return $streamAllowed < $length;
            }

            $allowed = min($length, $limit - $accepted);
            $accepted += $allowed;
            $sink->consume($chunk, $allowed, $streamAllowed);

            return $allowed < $length || $streamAllowed < $length;
        }
        $allowed = min($length, $limit - $accepted);
        $accepted += $allowed;
        $sink->consume($chunk, $allowed);

        return $allowed < $length;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function ensureProcessFunctions(): void
    {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function)) {
                throw new ProcessStartException(sprintf('Required process function "%s" is unavailable or disabled.', $function));
            }
        }
    }

    /**
     * @param array<int, resource> $pipes
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Infocyph\Runwire\Exception\ProcessException
     * @throws \Throwable
     */
    private function execute(PreparedCommand $prepared, ProcessHandle $process, array &$pipes, InputSource $input, OutputSink $stdout, OutputSink $stderr, ?ProcessControl $control, ?ProcessSignals $signals): ProcessResult
    {
        $command = $prepared->command;
        $startedAt = MonotonicTime::nowNanoseconds();
        $deadline = $control?->unlimitedTimeout === true ? null : MonotonicTime::deadlineAfterSeconds($startedAt, $command->timeoutSeconds);
        $termination = new ProcessTermination($this->policy, $deadline);
        $postExitDeadline = null;
        $idleTimeout = $control?->idleTimeoutNanoseconds;
        $lastActivityAt = $idleTimeout === null ? null : $startedAt;
        $heartbeatInterval = $control?->heartbeatIntervalNanoseconds;
        $nextHeartbeatAt = $heartbeatInterval === null ? null : $startedAt;
        $tokenDeadline = $control?->token?->deadline()->monotonicNanoseconds;
        $outputAccepted = 0;
        $streamAccepted = 0;
        $streamLimit = $control?->unlimitedStreaming === true ? PHP_INT_MAX : $control?->streamLimitBytes;
        $stdinBuffer = '';
        /** @var array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int}|null $terminalStatus */
        $terminalStatus = null;

        while (true) {
            $now = MonotonicTime::nowNanoseconds();
            $status = $process->status();
            $running = $status['running'];
            if (!$running) {
                $terminalStatus ??= $status;
            }

            if ($signals?->received() !== null) {
                $termination->request($process, $command, TerminationReason::INTERRUPTED, $now, $running);
            }
            if ($running && $control !== null && $termination->reason() === TerminationReason::EXITED) {
                if ($control->isCancelled($now)) {
                    $termination->request($process, $command, TerminationReason::CANCELLED, MonotonicTime::nowNanoseconds(), true);
                } elseif ($nextHeartbeatAt !== null && $now >= $nextHeartbeatAt && $control->heartbeat !== null && $heartbeatInterval !== null) {
                    $renewed = ($control->heartbeat)();
                    $now = MonotonicTime::nowNanoseconds();
                    if (!$renewed) {
                        $termination->request($process, $command, TerminationReason::HEARTBEAT_LOST, $now, true);
                    } else {
                        $nextHeartbeatAt = MonotonicTime::addNanoseconds($now, $heartbeatInterval);
                    }
                }
                $now = MonotonicTime::nowNanoseconds();
                $tokenDeadline = $control->token?->deadline()->monotonicNanoseconds;
            }
            $treeActive = !$running && $process->hasLiveDescendants();
            $termination->observe($process, $command, $running || $treeActive, $now);
            $idleDeadline = $lastActivityAt === null || $idleTimeout === null
                ? null
                : MonotonicTime::addNanoseconds($lastActivityAt, $idleTimeout);
            if ($running && $idleDeadline !== null && $now >= $idleDeadline) {
                $termination->request($process, $command, TerminationReason::IDLE_TIMEOUT, $now, true);
            }
            if (!$running) {
                $postExitDeadline ??= MonotonicTime::addNanoseconds(
                    $now,
                    MonotonicTime::secondsToNanoseconds($this->policy->postExitDrainSeconds),
                );
                $this->closePipe($pipes, 0);
            }

            if ($treeActive && $postExitDeadline !== null && $now >= $postExitDeadline) {
                $this->closePipes($pipes);
            }
            if ($this->finished($running || $treeActive, $pipes, $postExitDeadline, $now)) {
                break;
            }

            $this->primeInput($input, $stdinBuffer, $pipes);
            [$read, $write, $inputResourceId] = $this->selectSets($pipes, $input, $stdinBuffer);
            $supervising = $running && $termination->reason() === TerminationReason::EXITED;
            $this->waitForIo(
                $read,
                $write,
                $this->pollMicros(
                    $now,
                    $supervising && $tokenDeadline !== null && $tokenDeadline > $now ? $tokenDeadline : null,
                    $supervising ? $nextHeartbeatAt : null,
                    $supervising ? $idleDeadline : null,
                    ...$termination->deadlines($treeActive && $postExitDeadline !== null && $now >= $postExitDeadline ? null : $postExitDeadline, $treeActive),
                ),
            );
            $this->readInputResource($read, $inputResourceId, $input, $stdinBuffer);
            $this->writeInput($write, $pipes, $stdinBuffer, $input, $lastActivityAt);
            $overflowed = $this->readOutputs($read, $pipes, $stdout, $stderr, $command->maxOutputBytes, $outputAccepted, $lastActivityAt, $streamLimit, $streamAccepted);
            $termination->observeOutputLimit(
                $process,
                $command,
                $overflowed,
                $running,
            );
        }

        $closeCode = $process->close();
        $exitCode = $this->exitCode($terminalStatus, $closeCode);
        $signal = $terminalStatus !== null && $terminalStatus['signaled']
            ? $terminalStatus['termsig']
            : null;

        return new ProcessResult(
            exitCode: $exitCode,
            stdout: $stdout->capture(),
            stderr: $stderr->capture(),
            stdoutBytes: $stdout->bytes(),
            stderrBytes: $stderr->bytes(),
            stdoutTruncated: $stdout->truncated(),
            stderrTruncated: $stderr->truncated(),
            terminationReason: $termination->reason(),
            terminationSignal: $signal === 0 ? null : $signal,
            durationSeconds: (MonotonicTime::nowNanoseconds() - $startedAt) / MonotonicTime::NANOSECONDS_PER_SECOND,
            interruptionSignal: $termination->reason() === TerminationReason::INTERRUPTED ? $signals?->received() : null,
        );
    }

    /**
     * @param array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int}|null $status
     */
    private function exitCode(?array $status, mixed $closeCode): ?int
    {
        $statusCode = $status === null ? -1 : $status['exitcode'];
        if ($statusCode >= 0) {
            return $statusCode;
        }

        return is_int($closeCode) && $closeCode >= 0 ? $closeCode : null;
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
     * @return resource|array{0: string, 1: string, 2?: string}
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function outputDescriptor(IoMode $mode, string $inherit): mixed
    {
        return match ($mode) {
            IoMode::CAPTURE, IoMode::STREAM, IoMode::CAPTURE_AND_STREAM => ['pipe', 'w'],
            IoMode::INHERIT => $this->inheritedStream($inherit),
            IoMode::NULL => ['file', self::nullDevice(), 'w'],
        };
    }

    /**
     * @return resource
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function inheritedStream(string $name): mixed
    {
        $stream = defined($name) ? constant($name) : null;
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new ProcessStartException(sprintf('Inherited process stream %s is unavailable.', $name));
        }

        return $stream;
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

    /**
     * @param array<int, resource> $pipes
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function primeInput(InputSource $input, string &$buffer, array &$pipes): void
    {
        if (!isset($pipes[0]) || $buffer !== '' || $input->isResource()) {
            return;
        }
        $chunk = $input->pull(self::IO_CHUNK_BYTES);
        if ($chunk === null) {
            $this->closePipe($pipes, 0);

            return;
        }
        $buffer = $chunk;
    }

    /**
     * @param array<array-key, resource> $read
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function readInputResource(array $read, ?int $inputResourceId, InputSource $input, string &$buffer): void
    {
        if ($inputResourceId === null || $buffer !== '') {
            return;
        }
        foreach ($read as $resource) {
            if (get_resource_id($resource) !== $inputResourceId) {
                continue;
            }
            $buffer = $input->pull(self::IO_CHUNK_BYTES) ?? '';

            return;
        }
    }

    /**
     * @param array<array-key, resource> $read
     * @param array<int, resource> $pipes
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function readOutputs(array $read, array &$pipes, OutputSink $stdout, OutputSink $stderr, int $limit, int &$accepted, ?int &$lastActivityAt, ?int $streamLimit, int &$streamAccepted): bool
    {
        $overflowed = false;
        foreach ([1 => $stdout, 2 => $stderr] as $index => $sink) {
            if (!isset($pipes[$index]) || !in_array($pipes[$index], $read, true)) {
                continue;
            }
            $exceeded = $this->consumeOutput($pipes, $index, $sink, $limit, $accepted, $lastActivityAt, $streamLimit, $streamAccepted);
            $overflowed = $overflowed || $exceeded;
        }

        return $overflowed;
    }

    /**
     * @param array<int, resource|closed-resource> $pipes
     * @return array{0: list<resource>, 1: list<resource>, 2: ?int}
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function selectSets(array $pipes, InputSource $input, string $stdinBuffer): array
    {
        $read = [];
        foreach ([1, 2] as $index) {
            if (isset($pipes[$index]) && is_resource($pipes[$index])) {
                $read[] = $pipes[$index];
            }
        }
        $inputResourceId = null;
        if (isset($pipes[0]) && $stdinBuffer === '' && $input->isResource()) {
            $resource = $input->resource();
            if (self::isOpenResource($resource)) {
                $read[] = $resource;
                $inputResourceId = get_resource_id($resource);
            }
        }
        $write = [];
        if (isset($pipes[0]) && $stdinBuffer !== '' && is_resource($pipes[0])) {
            $write[] = $pipes[0];
        }

        return [$read, $write, $inputResourceId];
    }

    /**
     * @param array<int, resource> $pipes
     * @param-out array<int, resource> $pipes
     * @param-out ProcessHandle $handle
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     * @throws \Throwable
     */
    private function start(PreparedCommand $prepared, ?ProcessHandle &$handle, array &$pipes): void
    {
        ProcessHandle::prepareSpawn();
        $command = $prepared->command;
        $descriptors = [
            0 => $command->inheritInput ? $this->inheritedStream('STDIN') : ($command->stdin === null ? ['file', self::nullDevice(), 'r'] : ['pipe', 'r']),
            1 => $this->outputDescriptor($command->stdoutMode, 'STDOUT'),
            2 => $this->outputDescriptor($command->stderrMode, 'STDERR'),
        ];
        $pipes = [];
        $openedPipes = [];
        $process = proc_open(
            $prepared->argv,
            $descriptors,
            $openedPipes,
            $prepared->cwd,
            $prepared->environment,
            ['bypass_shell' => true],
        );

        if (!is_resource($process)) {
            throw new ProcessStartException('Unable to start child process.');
        }

        $handle = new ProcessHandle($process, isolateGroup: !$command->inheritInput);
        foreach ($openedPipes as $index => $pipe) {
            if (is_int($index)) {
                $pipes[$index] = $pipe;
            }
        }

        foreach ($pipes as $pipe) {
            if (!stream_set_blocking($pipe, false)) {
                throw new ProcessStartException('Unable to configure a child-process pipe as non-blocking.');
            }
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private function validateConsumer(IoMode $mode, ?callable $consumer, string $stream): void
    {
        if (($mode === IoMode::STREAM || $mode === IoMode::CAPTURE_AND_STREAM) && $consumer === null) {
            throw new ProcessStartException(sprintf('%s streaming mode requires a consumer callback.', $stream));
        }
    }

    /**
     * stream_select may change numeric keys in the by-reference arrays.
     *
     * @param array<array-key, resource> $read
     * @param array<array-key, resource> $write
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function waitForIo(array &$read, array &$write, int $micros): void
    {
        if ($read === [] && $write === []) {
            if ($micros > 0) {
                usleep($micros);
            }

            return;
        }
        $except = null;
        $seconds = intdiv($micros, 1_000_000);
        $remainingMicros = $micros % 1_000_000;
        $interrupted = false;
        set_error_handler(static function (int $severity, string $message) use (&$interrupted): bool {
            if ($severity !== E_WARNING) {
                return false;
            }
            if (!str_contains($message, 'Interrupted system call')) {
                throw new ProcessException('Unable to select child-process streams.');
            }
            $interrupted = true;

            return true;
        }, E_WARNING);
        try {
            $result = stream_select($read, $write, $except, $seconds, $remainingMicros);
        } finally {
            restore_error_handler();
        }
        if ($result === false) {
            if (!$interrupted) {
                throw new ProcessException('Unable to select child-process streams.');
            }
            $read = [];
            $write = [];
        }
    }

    /**
     * @param array<array-key, resource> $write
     * @param array<int, resource> $pipes
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    private function writeInput(array $write, array &$pipes, string &$buffer, InputSource $input, ?int &$lastActivityAt): void
    {
        if (!isset($pipes[0]) || !in_array($pipes[0], $write, true)) {
            if ($buffer === '' && $input->eof()) {
                $this->closePipe($pipes, 0);
            }

            return;
        }
        $closed = false;
        $retry = false;
        set_error_handler(static function (int $severity, string $message) use (&$closed, &$retry): bool {
            if ($severity !== E_WARNING && $severity !== E_NOTICE) {
                return false;
            }
            if (str_contains($message, 'Broken pipe')) {
                $closed = true;
            } elseif (str_contains($message, 'Interrupted system call') || str_contains($message, 'Resource temporarily unavailable')) {
                $retry = true;
            } else {
                throw new ProcessException('Unable to write child-process input.');
            }

            return true;
        }, E_WARNING | E_NOTICE);
        try {
            $written = fwrite($pipes[0], $buffer);
        } finally {
            restore_error_handler();
        }
        if ($closed) {
            $this->closePipe($pipes, 0);
            $buffer = '';

            return;
        }
        if ($written === false) {
            if ($retry) {
                return;
            }

            throw new ProcessException('Unable to write child-process input.');
        }
        if ($written > 0) {
            if ($lastActivityAt !== null) {
                $lastActivityAt = MonotonicTime::nowNanoseconds();
            }
            $buffer = substr($buffer, $written);
        }
        if ($buffer === '' && $input->eof()) {
            $this->closePipe($pipes, 0);
        }
    }
}
