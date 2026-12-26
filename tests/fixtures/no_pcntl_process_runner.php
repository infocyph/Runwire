<?php

declare(strict_types=1);

use Infocyph\Runwire\Process\Command;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\Internal\ProcessHandle;
use Infocyph\Runwire\Process\ProcessRunner;
use Infocyph\Runwire\Process\ProcessControl;
use Infocyph\Runwire\Process\ProcessPolicy;
use Infocyph\Runwire\Exception\ProcessStartException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$fail = static function (string $message): never {
    throw new RuntimeException($message);
};

if (($argv[1] ?? null) === 'terminal') {
    $runner = new ProcessRunner(new ProcessPolicy(allowInheritedInput: true));
    $command = Command::executable(PHP_BINARY, [
        '-n',
        '-r',
        'exit(stream_isatty(STDIN) && stream_isatty(STDOUT) && stream_isatty(STDERR) ? 0 : 1);',
    ])->interactive();
    if (!$runner->run($command)->successful()) {
        $fail('The child did not inherit a real terminal on all three standard descriptors.');
    }
    fwrite(STDOUT, "portable-inherited-terminal-ok\n");

    return;
}

if (function_exists('pcntl_fork') || defined('SIGTERM') || defined('SIGKILL')) {
    $fail('Portable ProcessRunner acceptance requires PCNTL and signal constants to be unavailable.');
}

$runner = new ProcessRunner();
$normal = $runner->run(Command::executable(PHP_BINARY, ['-r', 'echo "ok";']));
if (!$normal->successful() || $normal->stdout !== 'ok') {
    $fail('Normal child execution failed without PCNTL.');
}

$timeout = $runner->run(
    Command::executable(PHP_BINARY, ['-r', 'usleep(1000000);'])
        ->timeout(0.05)
        ->terminationGrace(0.01),
);
if (!$timeout->timedOut()) {
    $fail('Timeout termination failed without PCNTL.');
}

$outputLimit = $runner->run(
    Command::executable(PHP_BINARY, ['-r', 'while(true){echo str_repeat("x",4096);}'])
        ->maxOutputBytes(10_000)
        ->timeout(2.0)
        ->terminationGrace(0.01),
);
if ($outputLimit->terminationReason !== TerminationReason::OUTPUT_LIMIT) {
    $fail('Output-limit termination failed without PCNTL.');
}

$descriptors = [
    0 => ['file', '/dev/null', 'r'],
    1 => ['file', '/dev/null', 'w'],
    2 => ['file', '/dev/null', 'w'],
];
$pipes = [];
$process = proc_open([PHP_BINARY, '-r', 'usleep(1000000);'], $descriptors, $pipes, null, null, ['bypass_shell' => true]);
if (!is_resource($process)) {
    $fail('Unable to create explicit-abort child.');
}
$handle = new ProcessHandle($process);
$handle->abort();
$handle->close();

try {
    $runner->run(Command::executable(PHP_BINARY, ['-r', 'exit(0);']), control: new ProcessControl(handleSignals: true));
    $fail('Explicit parent signal handling unexpectedly succeeded without PCNTL.');
} catch (ProcessStartException) {
    // Optional signal handling must fail explicitly without affecting portable execution.
}
if (!$runner->run(Command::executable(PHP_BINARY, ['-r', 'exit(0);']))->successful()) {
    $fail('Portable runner became unusable after unsupported signal handling.');
}

fwrite(STDOUT, "portable-process-runner-ok\n");
