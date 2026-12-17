<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Process\Enum\IoMode;
use Throwable;

/** @internal Owns validated subprocess launch and native descriptor configuration. */
final class ProcessLauncher
{
    /**
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    public static function ensureProcessFunctions(): void
    {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function)) {
                throw new ProcessStartException(sprintf('Required process function "%s" is unavailable or disabled.', $function));
            }
        }
    }

    /**
     * @param array<int, resource> $pipes
     * @param-out array<int, resource> $pipes
     * @param-out ProcessHandle $handle
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     * @throws \Throwable
     */
    public static function start(PreparedCommand $prepared, ?ProcessHandle &$handle, array &$pipes): void
    {
        $command = $prepared->command;
        $descriptors = [
            0 => $command->inheritInput ? self::inheritedStream('STDIN') : ($command->stdin === null ? ['file', self::nullDevice(), 'r'] : ['pipe', 'r']),
            1 => self::outputDescriptor($command->stdoutMode, 'STDOUT'),
            2 => self::outputDescriptor($command->stderrMode, 'STDERR'),
        ];
        $pipes = [];
        $openedPipes = [];
        ProcessHandle::reserveSpawn();

        try {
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
            foreach ([0, 1, 2] as $index) {
                if (isset($openedPipes[$index])) {
                    $pipes[$index] = $openedPipes[$index];
                }
            }
            $handle = self::adopt($process, !$command->inheritInput);
        } finally {
            ProcessHandle::releaseSpawnReservation();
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
     * Start through the trusted controlling-terminal helper, retaining the same process ownership budget.
     * @param array<int, resource> $pipes
     * @param-out array<int, resource> $pipes
     * @param-out ProcessHandle $handle
     * @throws \Throwable
     */
    public static function startTerminal(PreparedCommand $prepared, NativeTerminal $terminal, ?ProcessHandle &$handle, array &$pipes): void
    {
        $helper = $terminal->helper();
        ProcessHandle::reserveSpawn();
        $pipes = [];

        try {
            [$input, $output, $slave] = $terminal->allocate();
            $pipes = [0 => $input, 1 => $output];

            try {
                $status = [];
                $process = proc_open(
                    [$helper, ...$prepared->argv],
                    [0 => $slave, 1 => $slave, 2 => $slave, 3 => ['pipe', 'w']],
                    $status,
                    $prepared->cwd,
                    $prepared->environment,
                    ['bypass_shell' => true],
                );
                if (!is_resource($process)) {
                    throw new ProcessStartException('Unable to start native terminal helper.');
                }
                if (isset($status[3])) {
                    $pipes[3] = $status[3];
                }
                $handle = self::adopt($process, false);
                $handle->enableTerminalGroup();
                if (!isset($status[3])) {
                    throw new ProcessStartException('Native terminal helper status pipe is missing.');
                }
            } finally {
                fclose($slave);
            }
        } finally {
            ProcessHandle::releaseSpawnReservation();
        }
        foreach ($pipes as $pipe) {
            if (!stream_set_blocking($pipe, false)) {
                throw new ProcessStartException('Unable to configure native terminal streams as nonblocking.');
            }
        }
    }

    /**
     * Transfer raw process ownership or retain it for bounded detached reaping.
     * @param resource $process
     * @throws \Throwable
     */
    private static function adopt(mixed $process, bool $isolateGroup): ProcessHandle
    {
        try {
            return new ProcessHandle($process, isolateGroup: $isolateGroup);
        } catch (Throwable $error) {
            try {
                ProcessHandle::retainFailedLaunch($process);
            } catch (Throwable) {
                // The original acquisition failure remains primary.
            }

            throw $error;
        }
    }

    /**
     * @return resource
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private static function inheritedStream(string $name): mixed
    {
        $stream = defined($name) ? constant($name) : null;
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new ProcessStartException(sprintf('Inherited process stream %s is unavailable.', $name));
        }

        return $stream;
    }

    /** Return the platform-specific operating system null device. */
    private static function nullDevice(): string
    {
        return ['/' => '/dev/null', '\\' => 'NUL'][DIRECTORY_SEPARATOR];
    }

    /**
     * @return resource|array{0: string, 1: string, 2?: string}
     * @throws \Infocyph\Runwire\Exception\ProcessStartException
     */
    private static function outputDescriptor(IoMode $mode, string $inherit): mixed
    {
        return match ($mode) {
            IoMode::CAPTURE, IoMode::STREAM, IoMode::CAPTURE_AND_STREAM => ['pipe', 'w'],
            IoMode::INHERIT => self::inheritedStream($inherit),
            IoMode::NULL => ['file', self::nullDevice(), 'w'],
        };
    }
}
