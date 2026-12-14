<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process;

use Closure;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Process\Enum\IoMode;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\Internal\CommandValidator;
use Infocyph\Runwire\Process\Internal\InputSource;
use Infocyph\Runwire\Process\Internal\OutputSink;
use Infocyph\Runwire\Process\Internal\PreparedCommand;
use Infocyph\Runwire\Process\Internal\ProcessExecution;
use Infocyph\Runwire\Process\Internal\ProcessHandle;
use Infocyph\Runwire\Process\Internal\ProcessIo;
use Infocyph\Runwire\Process\Internal\ProcessSignals;
use Throwable;

/**
 * Executes validated child-process commands with bounded I/O and termination handling.
 */
final readonly class ProcessRunner
{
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
        return $this->runCommand($command, $stdoutConsumer, $stderrConsumer, $control, null);
    }

    /**
     * Execute within an active coroutine scope using bounded nonblocking pipe turns.
     * POSIX only; process-wide signal ownership and interactive input are synchronous-only.
     * @throws \Throwable
     */
    public function runInScope(CoroutineScope $scope, Command $command, ?callable $stdoutConsumer = null, ?callable $stderrConsumer = null, ?ProcessControl $control = null): ProcessResult
    {
        if (PHP_OS_FAMILY === 'Windows' || $control?->handleSignals === true || $command->inheritInput) {
            throw new ProcessStartException('Cooperative process execution requires POSIX, noninteractive input and no process-wide signal handlers.');
        }
        // Validate the current scheduler task before acquiring subprocess resources.
        $scope->yieldNow();

        return $this->runCommand($command, $stdoutConsumer, $stderrConsumer, $control, $scope);
    }

    private static function closure(?callable $consumer): ?Closure
    {
        return $consumer === null ? null : Closure::fromCallable($consumer);
    }

    /** Return the platform-specific operating system null device. */
    private static function nullDevice(): string
    {
        return ['/' => '/dev/null', '\\' => 'NUL'][DIRECTORY_SEPARATOR];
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
     * @throws \Throwable
     */
    private function runCommand(Command $command, ?callable $stdoutConsumer, ?callable $stderrConsumer, ?ProcessControl $control, ?CoroutineScope $scope): ProcessResult
    {
        $this->ensureProcessFunctions();
        $prepared = $this->validator->validate($command);
        $this->validateControl($command, $stdoutConsumer, $stderrConsumer, $control);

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

            $execution = new ProcessExecution($this->policy, $command, $handle, $control, $signals);

            return $scope === null
                ? $execution->execute($pipes, $input, $stdout, $stderr)
                : $execution->executeCooperatively($pipes, $input, $stdout, $stderr, $scope);
        } catch (Throwable $exception) {
            $failure = $exception;

            throw $exception;
        } finally {
            $this->finishRun($input, $pipes, $handle, $signals, $failure);
        }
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
        foreach ([0, 1, 2] as $index) {
            if (isset($openedPipes[$index])) {
                $pipes[$index] = $openedPipes[$index];
            }
        }

        foreach ($pipes as $pipe) {
            if (PHP_OS_FAMILY === 'Windows') {
                // PHP 8.5+ can select read-only pipes; perform one native read per readiness event.
                stream_set_chunk_size($pipe, 1);
            } elseif (!stream_set_blocking($pipe, false)) {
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

    /** @throws \Infocyph\Runwire\Exception\ProcessStartException */
    private function validateControl(Command $command, ?callable $stdoutConsumer, ?callable $stderrConsumer, ?ProcessControl $control): void
    {
        $this->validateStreams($command, $stdoutConsumer, $stderrConsumer);

        if ($control?->unlimitedTimeout === true && !$this->policy->allowUnlimitedTimeout) {
            throw new ProcessStartException('Unlimited process timeout is not allowed by policy.');
        }
        if ($control?->unlimitedStreaming === true && !$this->policy->allowUnlimitedStreaming) {
            throw new ProcessStartException('Unlimited process streaming is not allowed by policy.');
        }
        if ($control?->streamLimitBytes !== null && $control->streamLimitBytes > $this->policy->maxOutputBytes - $command->maxOutputBytes) {
            throw new ProcessStartException('Combined capture and stream limits exceed process policy.');
        }

        if ($control?->idleTimeoutNanoseconds !== null
            && $command->stdoutMode !== IoMode::CAPTURE && $command->stdoutMode !== IoMode::STREAM && $command->stdoutMode !== IoMode::CAPTURE_AND_STREAM
            && $command->stderrMode !== IoMode::CAPTURE && $command->stderrMode !== IoMode::STREAM && $command->stderrMode !== IoMode::CAPTURE_AND_STREAM
            && $command->stdin === null) {
            throw new ProcessStartException('Idle timeout requires at least one observable process stream.');
        }
    }

    /** @throws \Infocyph\Runwire\Exception\ProcessStartException */
    private function validateStreams(Command $command, ?callable $stdoutConsumer, ?callable $stderrConsumer): void
    {
        $this->validateConsumer($command->stdoutMode, $stdoutConsumer, 'stdout');
        $this->validateConsumer($command->stderrMode, $stderrConsumer, 'stderr');
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }
        if ($command->stdin !== null) {
            throw new ProcessStartException('Bounded writable subprocess pipes are not supported on Windows; inherit or discard stdin.');
        }
        if (PHP_VERSION_ID < 80500
            && (!in_array($command->stdoutMode, [IoMode::INHERIT, IoMode::NULL], true)
                || !in_array($command->stderrMode, [IoMode::INHERIT, IoMode::NULL], true))) {
            throw new ProcessStartException('Bounded subprocess output pipes on Windows require PHP 8.5 or newer.');
        }
    }
}
