<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Process\AsyncProcess;
use Infocyph\Runwire\Process\Command;
use Infocyph\Runwire\Process\Enum\IoMode;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\ProcessControl;
use Infocyph\Runwire\Process\ProcessResult;
use Infocyph\Runwire\Process\ProcessRunner;
use Infocyph\Runwire\Process\TerminalOptions;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use RuntimeException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @throws \RuntimeException */
function verifyTerminal(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @throws \Throwable */
function terminalCommand(string $mode): Command
{
    return Command::executable('/usr/bin/python3', ['-u', __DIR__ . '/terminal_peer.py', $mode])
        ->output(IoMode::CAPTURE_AND_STREAM, IoMode::NULL)
        ->timeout(4.0)
        ->terminationGrace(0.05);
}

/** @throws \Throwable */
function assertTerminalRetired(SelectLoop $loop, ProcessRunner $runner): void
{
    $diagnostics = $loop->diagnostics();
    $owners = $runner->ownershipSnapshot();
    verifyTerminal(
        $owners['active'] === 0 && $owners['reserved'] === 0 && $owners['detached'] === 0
        && $diagnostics->readWatchers === 0 && $diagnostics->writeWatchers === 0
        && $diagnostics->timersActive === 0 && $diagnostics->deferredBacklog === 0,
        'Native terminal retained process or reactor ownership.',
    );
}

/** @throws \Throwable */
function completeTerminal(SelectLoop $loop, ProcessRunner $runner, AsyncProcess $process): ProcessResult
{
    $process->onComplete(static function () use ($loop): void {
        $loop->stop();
    });

    try {
        $loop->run();

        return $process->result();
    } finally {
        $process->close();
        assertTerminalRetired($loop, $runner);
    }
}

/**
 * @param resource $input
 * @throws \Throwable
 */
function driveTerminal(string $chunk, string &$seen, int &$stage, ?AsyncProcess $process, mixed $input): void
{
    $seen .= $chunk;
    if ($process === null) {
        throw new RuntimeException('Native terminal handle was not published.');
    }
    if ($stage === 0 && str_contains($seen, 'READY:24:80')) {
        $stage = 1;
        $process->resizeTerminal(40, 100);
    }
    if ($stage === 1 && str_contains($seen, 'RESIZED:40:100')) {
        $stage = 2;
        verifyTerminal(fwrite($input, "hello\n") === 6, 'Unable to feed terminal input.');
    }
    if ($stage === 2 && str_contains($seen, 'INPUT:hello')) {
        $stage = 3;
        verifyTerminal(fwrite($input, "\x03") === 1, 'Unable to feed terminal interrupt.');
    }
}

/** @throws \Throwable */
function testTerminalSession(TerminalOptions $options): void
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    if ($pair === false) {
        throw new RuntimeException('Unable to create terminal fixture input.');
    }
    [$input, $peer] = $pair;
    $loop = new SelectLoop();
    $runner = new ProcessRunner();
    $handle = null;
    $seen = '';
    $stage = 0;

    try {
        $handle = $runner->startTerminal($loop, terminalCommand('interactive')->stdin($input), $options, static function (string $chunk) use (&$seen, &$stage, &$handle, $peer): void {
            driveTerminal($chunk, $seen, $stage, $handle, $peer);
        });
        $result = completeTerminal($loop, $runner, $handle);
        verifyTerminal($stage === 3 && $result->exitCode === 0 && $result->terminationReason === TerminationReason::EXITED
            && str_contains($result->stdout, 'MERGED') && str_contains($result->stdout, 'INTERRUPTED')
            && $result->stderr === '', 'Native PTY session, resize, merged output or job control failed.');
    } finally {
        $handle?->close();
        fclose($input);
        fclose($peer);
    }
}

/** @throws \Throwable */
function testTerminalBounds(TerminalOptions $options): void
{
    $loop = new SelectLoop();
    $runner = new ProcessRunner();
    $process = $runner->startTerminal($loop, terminalCommand('overflow')->output(IoMode::CAPTURE, IoMode::NULL)->maxOutputBytes(64), $options);
    $result = completeTerminal($loop, $runner, $process);
    verifyTerminal($result->terminationReason === TerminationReason::OUTPUT_LIMIT && strlen($result->stdout) === 64, 'Native terminal output ceiling failed.');

    $source = new CancellationSource();
    $seen = '';
    $handle = $runner->startTerminal($loop, terminalCommand('wait'), $options, static function (string $chunk) use ($source, &$seen): void {
        $seen .= $chunk;
        if (str_contains($seen, 'READY')) {
            $source->cancel(CancellationReason::HOST_CANCELLED);
        }
    }, new ProcessControl(token: $source->token()));
    $result = completeTerminal($loop, $runner, $handle);
    verifyTerminal($result->terminationReason === TerminationReason::CANCELLED, 'Native terminal cancellation failed.');

    $handle = $runner->startTerminal($loop, terminalCommand('wait')->output(IoMode::CAPTURE, IoMode::NULL)->timeout(0.2), $options);
    $result = completeTerminal($loop, $runner, $handle);
    verifyTerminal($result->terminationReason === TerminationReason::TIMEOUT, 'Native terminal timeout failed.');
}

/**
 * @return array{iterations:int,elapsed_ns:list<int>,open_descriptors:int}
 * @throws \Throwable
 */
function testTerminalChurn(TerminalOptions $options): array
{
    $loop = new SelectLoop();
    $runner = new ProcessRunner();
    $initial = scandir('/proc/self/fd');
    if ($initial === false) {
        throw new RuntimeException('Cannot inspect native process descriptors.');
    }
    $elapsed = [];
    for ($session = 0; $session < 16; ++$session) {
        $start = hrtime(true);
        $handle = $runner->startTerminal($loop, terminalCommand('short')->output(IoMode::CAPTURE, IoMode::NULL), $options);
        $result = completeTerminal($loop, $runner, $handle);
        verifyTerminal($result->exitCode === 0 && trim($result->stdout) === 'READY', 'Repeated native PTY exchange failed.');
        $elapsed[] = hrtime(true) - $start;
    }
    $final = scandir('/proc/self/fd');
    verifyTerminal(is_array($final) && count($initial) === count($final), 'Terminal churn retained native descriptors.');

    return ['iterations' => count($elapsed), 'elapsed_ns' => $elapsed, 'open_descriptors' => count($initial)];
}

/** @throws \Throwable */
function testTerminalStartupFailure(): void
{
    $loop = new SelectLoop();
    $runner = new ProcessRunner();
    $process = $runner->startTerminal($loop, terminalCommand('wait')->output(IoMode::CAPTURE, IoMode::NULL), new TerminalOptions('/bin/false'));

    try {
        completeTerminal($loop, $runner, $process);
    } catch (ProcessStartException) {
        return;
    }

    throw new RuntimeException('Native terminal accepted a helper that never established a controlling terminal.');
}

/** @throws \Throwable */
function testUnavailableTerminal(): void
{
    $runner = new ProcessRunner();

    try {
        $runner->startTerminal(new SelectLoop(), terminalCommand('wait')->output(IoMode::CAPTURE, IoMode::NULL), new TerminalOptions('/bin/false'));
    } catch (ProcessStartException) {
        return;
    }

    throw new RuntimeException('Native terminal did not fail closed without the supported native runtime.');
}

if (TerminalOptions::supported()) {
    $options = new TerminalOptions(dirname(__DIR__, 2) . '/native/runwire_native/runwire-pty');
    $start = hrtime(true);
    testTerminalSession($options);
    $session = hrtime(true) - $start;
    $start = hrtime(true);
    testTerminalBounds($options);
    $bounds = hrtime(true) - $start;
    $churn = testTerminalChurn($options);
    testTerminalStartupFailure();

    fwrite(STDOUT, json_encode([
        'php' => PHP_VERSION,
        'interactive_resize_io_close_ns' => $session,
        'output_limit_cancel_timeout_ns' => $bounds,
        'churn' => $churn,
    ], JSON_THROW_ON_ERROR) . PHP_EOL);
} else {
    testUnavailableTerminal();
}
fwrite(STDOUT, "Native terminal capability and lifecycle passed.\n");
