<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Closure;
use Infocyph\Runwire\Exception\SupervisorException;
use Infocyph\Runwire\Loop\LoopInterface;

/**
 * Bridges asynchronous POSIX signals into event-loop wakeups for the supervisor.
 */
final class SignalBridge
{
    /** @var Closure(list<int>): void|null */
    private ?Closure $consumer = null;

    /** @var array<int, bool> */
    private array $pending = [];

    private ?bool $previousAsyncSignals = null;

    /**
     * Original handlers are opaque native values; never invoke or wrap them.
     * A native callback may be represented by a function name.
     *
     * @var array<int, int|string|callable>
     */
    private array $previousHandlers = [];

    /** @var resource|null */
    private mixed $read = null;

    private ?int $watcherId = null;

    /** @var resource|null */
    private mixed $write = null;

    /**
     * Create a signal bridge attached to the supervisor event loop.
     */
    public function __construct(private readonly LoopInterface $loop) {}

    /**
     * Restore prior signal handlers and release wake-channel resources.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->consumer = null;
        $this->pending = [];
        $failure = ShutdownCoordinator::cleanup(
            null,
            $this->restoreHandlers(...),
            function (): void {
                if ($this->watcherId !== null) {
                    $this->loop->cancel($this->watcherId);
                    $this->watcherId = null;
                }
            },
            $this->closeStreams(...),
        );
        if ($failure !== null) {
            ShutdownCoordinator::cleanup($failure, function (): void {
                if ($this->watcherId !== null) {
                    $this->loop->cancel($this->watcherId);
                    $this->watcherId = null;
                }
            });

            throw $failure;
        }
    }

    /**
     * Reset inherited supervisor signal state inside a forked child process.
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    public function normalizeChild(): void
    {
        pcntl_alarm(0);
        pcntl_async_signals(false);

        foreach ([SIGTERM, SIGINT, SIGHUP, SIGCHLD] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }

        if (function_exists('pcntl_sigprocmask') && !pcntl_sigprocmask(SIG_SETMASK, [])) {
            throw new SupervisorException('Unable to reset child signal mask.');
        }

        $this->closeStreams();
    }

    /**
     * Install signal handlers and start delivering pending signal batches.
     *
     * @param callable(list<int>): void $consumer
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    public function open(callable $consumer): void
    {
        $this->consumer = Closure::fromCallable($consumer);
        $this->openWakeChannel();
        $this->installHandlers();
    }

    private function closeStreams(): void
    {
        $read = $this->read;
        $write = $this->write;
        $this->read = null;
        $this->write = null;

        if (is_resource($read)) {
            fclose($read);
        }
        if (is_resource($write)) {
            fclose($write);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function dispatch(): void
    {
        if ($this->consumer === null || $this->pending === []) {
            return;
        }

        // An asynchronous signal may arrive between taking the snapshot and
        // clearing the pending map. Block the owned signals for that transfer.
        $previousMask = [];
        if (!pcntl_sigprocmask(SIG_BLOCK, [SIGTERM, SIGINT, SIGHUP, SIGCHLD], $previousMask)) {
            throw new SupervisorException('Unable to block supervisor signals for dispatch.');
        }
        /** @var list<int> $previousMask */

        try {
            $signals = array_map(intval(...), array_keys($this->pending));
            $this->pending = [];
        } finally {
            if (!pcntl_sigprocmask(SIG_SETMASK, $previousMask)) {
                throw new SupervisorException('Unable to restore supervisor signal mask.');
            }
        }
        ($this->consumer)($signals);
    }

    /**
     * @param resource|closed-resource $stream
     */
    private function drain(mixed $stream): void
    {
        while (is_resource($stream)) {
            $chunk = fread($stream, 8_192);
            if (!is_string($chunk) || $chunk === '' || strlen($chunk) < 8_192) {
                return;
            }
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function installHandlers(): void
    {
        $this->previousAsyncSignals = pcntl_async_signals();
        pcntl_async_signals(true);

        $handler = function (int $signal): void {
            $this->pending[$signal] = true;
            $this->wake();
        };

        foreach ([SIGTERM, SIGINT, SIGHUP, SIGCHLD] as $signal) {
            $this->previousHandlers[$signal] = pcntl_signal_get_handler($signal);
            if (!pcntl_signal($signal, $handler)) {
                throw new SupervisorException(sprintf(
                    'Unable to install supervisor signal handler for signal %d.',
                    $signal,
                ));
            }
        }
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function openWakeChannel(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new SupervisorException('Unable to create supervisor wake channel.');
        }

        [$this->read, $this->write] = $pair;
        if (!stream_set_blocking($this->read, false) || !stream_set_blocking($this->write, false)) {
            $this->closeStreams();

            throw new SupervisorException('Unable to configure supervisor wake channel.');
        }

        $this->watcherId = $this->loop->onReadable(
            $this->read,
            function ($stream): void {
                $this->drain($stream);
                $this->dispatch();
            },
        );
    }

    /**
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function restoreHandlers(): void
    {
        $failure = null;
        foreach ($this->previousHandlers as $signal => $handler) {
            if (is_string($handler) && !is_callable($handler)) {
                $failure ??= new SupervisorException(sprintf('Unable to restore signal handler for signal %d.', $signal));

                continue;
            }

            // Restore the opaque handler accepted by PCNTL, without invoking it.
            /**
             * @phpstan-var int|callable $previous
             * @psalm-var int|callable():void|callable(int):void|callable(int, array<array-key, mixed>):void $previous
             */
            $previous = $handler;
            if (!pcntl_signal($signal, $previous)) {
                $failure ??= new SupervisorException(sprintf('Unable to restore signal handler for signal %d.', $signal));
            }
        }

        $this->previousHandlers = [];
        if ($this->previousAsyncSignals !== null) {
            pcntl_async_signals($this->previousAsyncSignals);
            $this->previousAsyncSignals = null;
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function wake(): void
    {
        if (is_resource($this->write)) {
            fwrite($this->write, "\0");
        }
    }
}
