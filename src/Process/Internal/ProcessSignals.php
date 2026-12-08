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
    /** @var array<int, int> */
    private array $previousHandlers = [];

    private bool $previousAsync = false;

    private ?int $received = null;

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

    /**
     * Restore the previous process-wide signal state.
     * @throws \Infocyph\Runwire\Exception\ProcessException
     */
    public function close(): void
    {
        if ($this->previousHandlers === []) {
            return;
        }

        $restored = true;
        foreach ($this->previousHandlers as $signal => $handler) {
            if (!pcntl_signal($signal, $handler)) {
                $restored = false;
            }
        }
        pcntl_async_signals($this->previousAsync);
        $this->previousHandlers = [];
        if (!$restored) {
            throw new ProcessException('Unable to restore parent process signal handlers.');
        }
    }
}
