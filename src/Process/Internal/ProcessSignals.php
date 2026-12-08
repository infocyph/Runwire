<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Internal;

use Infocyph\Runwire\Exception\ProcessException;
use Infocyph\Runwire\Exception\ProcessStartException;
use Throwable;

/**
 * Owns opt-in parent interruption handlers for one synchronous process run.
 *
 * @internal
 */
final class ProcessSignals
{
    private bool $previousAsync = false;

    /** @var array<int, int> */
    private array $previousHandlers = [];

    private ?int $received = null;

    /**
     * Restore the previous process-wide signal state.
     * @throws \Throwable
     */
    public function close(): void
    {
        if ($this->previousHandlers === []) {
            return;
        }

        $failure = null;
        foreach ($this->previousHandlers as $signal => $handler) {
            try {
                if (!pcntl_signal($signal, $handler)) {
                    $failure ??= new ProcessException('Unable to restore parent process signal handler.');
                }
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }

        try {
            pcntl_async_signals($this->previousAsync);
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        $this->previousHandlers = [];
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Install handlers only when the process has no custom signal owner.
     * @throws \Throwable
     */
    public function open(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_signal_get_handler') || !function_exists('pcntl_async_signals')) {
            throw new ProcessStartException('Parent signal handling requires PCNTL signal support.');
        }

        $handlers = [];
        foreach ([SIGINT, SIGTERM] as $signal) {
            $handler = pcntl_signal_get_handler($signal);
            if ($handler !== SIG_DFL && $handler !== SIG_IGN) {
                throw new ProcessStartException('Parent signal handling conflicts with an existing signal owner.');
            }
            $handlers[$signal] = $handler;
        }

        $this->previousHandlers = $handlers;
        $this->previousAsync = pcntl_async_signals();

        try {
            pcntl_async_signals(true);
            foreach (array_keys($this->previousHandlers) as $signal) {
                if (!pcntl_signal($signal, function (int $received): void {
                    $this->received ??= $received;
                }, false)) {
                    throw new ProcessStartException('Unable to install parent process signal handler.');
                }
            }
        } catch (Throwable $failure) {
            try {
                $this->close();
            } catch (Throwable) {
                // The original installation failure remains the primary failure.
            }

            throw $failure;
        }
    }

    /** Return the first observed parent interruption signal. */
    public function received(): ?int
    {
        return $this->received;
    }
}
