<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Process\Enum\IoMode;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\Internal\CommandValidator;
use Infocyph\Runwire\Process\Internal\DetachedProcessReaper;
use Infocyph\Runwire\Process\Internal\ProcessHandle;
use Infocyph\Runwire\Process\Internal\ProcessInvocation;
use Infocyph\Runwire\Process\Internal\ProcessLauncher;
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
     * Observe process-local native runner ownership, including pending launches and detached children.
     * All ProcessRunner instances in the current process share this budget.
     * @return array{active:int,reserved:int,detached:int,limit:int}
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function ownershipSnapshot(): array
    {
        return ProcessHandle::ownershipSnapshot();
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
        $this->validateAsync($command, $control);
        // Validate the current scheduler task before acquiring subprocess resources.
        $scope->yieldNow();

        return $this->runCommand($command, $stdoutConsumer, $stderrConsumer, $control, $scope);
    }

    /**
     * Start an independently loop-owned native subprocess.
     * Drive the loop and cancel/drain or close handles before abandoning it.
     * @throws \Throwable
     */
    public function startAsync(LoopInterface $loop, Command $command, ?callable $stdoutConsumer = null, ?callable $stderrConsumer = null, ?ProcessControl $control = null): AsyncProcess
    {
        $this->validateAsync($command, $control);
        $invocation = $this->prepare($command, $stdoutConsumer, $stderrConsumer, $control, $loop);
        $handle = $invocation instanceof ProcessResult
            ? new AsyncProcess($loop, null, $invocation)
            : new AsyncProcess($loop, $invocation);
        $handle->start();

        return $handle;
    }

    /**
     * Launch an opt-in native controlling terminal with merged stdout/stderr and bounded input.
     * Configure the command with a captured or streamed stdout and NULL stderr (merged, not discarded).
     * @throws \Throwable
     */
    public function startTerminal(LoopInterface $loop, Command $command, TerminalOptions $options, ?callable $stdoutConsumer = null, ?ProcessControl $control = null): AsyncProcess
    {
        $this->validateAsync($command, $control);
        if (!TerminalOptions::supported() || $command->stderrMode !== IoMode::NULL
            || !in_array($command->stdoutMode, [IoMode::CAPTURE, IoMode::STREAM, IoMode::CAPTURE_AND_STREAM], true)) {
            throw new ProcessStartException('Native terminal requires the optional capability and explicit merged output.');
        }
        ProcessLauncher::ensureProcessFunctions();
        $prepared = $this->validator->validate($command);
        $this->validateControl($command, $stdoutConsumer, null, $control);
        $handle = $control?->isCancelled() === true
            ? new AsyncProcess($loop, null, self::cancelledResult())
            : new AsyncProcess($loop, ProcessInvocation::openTerminal($prepared, $this->policy, $options, $stdoutConsumer, $control, $loop));
        $handle->start();

        return $handle;
    }

    private static function cancelledResult(): ProcessResult
    {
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

    /** @throws \Throwable */
    private function prepare(Command $command, ?callable $stdoutConsumer, ?callable $stderrConsumer, ?ProcessControl $control, ?LoopInterface $loop): ProcessInvocation|ProcessResult
    {
        ProcessLauncher::ensureProcessFunctions();
        $prepared = $this->validator->validate($command);
        $this->validateControl($command, $stdoutConsumer, $stderrConsumer, $control);

        return $control?->isCancelled() === true
            ? self::cancelledResult()
            : ProcessInvocation::open($prepared, $this->policy, $stdoutConsumer, $stderrConsumer, $control, $loop);
    }

    /** @throws \Throwable */
    private function runCommand(Command $command, ?callable $stdoutConsumer, ?callable $stderrConsumer, ?ProcessControl $control, ?CoroutineScope $scope): ProcessResult
    {
        $invocation = $this->prepare($command, $stdoutConsumer, $stderrConsumer, $control, $scope?->loop());
        if ($invocation instanceof ProcessResult) {
            return $invocation;
        }
        $failure = null;

        try {
            return $invocation->execute($scope);
        } catch (Throwable $exception) {
            $failure = $exception;
            if ($scope !== null) {
                try {
                    $invocation->retireInScope($scope);
                } catch (Throwable) {
                    // Preserve the primary failure; the invocation still owns cleanup.
                }
            }

            throw $exception;
        } finally {
            $invocation->close($failure, $scope === null);
            if ($failure !== null && $scope !== null) {
                DetachedProcessReaper::schedule($scope->loop());
            }
        }
    }

    /** @throws \Infocyph\Runwire\Exception\ProcessStartException */
    private function validateAsync(Command $command, ?ProcessControl $control): void
    {
        if (PHP_OS_FAMILY === 'Windows' || $control?->handleSignals === true || $command->inheritInput) {
            throw new ProcessStartException('Cooperative process execution requires POSIX, noninteractive input and no process-wide signal handlers.');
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
