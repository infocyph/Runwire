<?php

declare(strict_types=1);

use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Process\Command;
use Infocyph\Runwire\Process\Enum\IoMode;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\ProcessControl;
use Infocyph\Runwire\Process\ProcessRunner;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$runner = new ProcessRunner();
$direct = Command::executable(PHP_BINARY, ['-r', 'exit(7);'])->output(IoMode::NULL, IoMode::NULL);
if (PHP_OS_FAMILY === 'Windows') {
    // Compare native exit status and close code before attributing a failure to Runwire.
    foreach ([[], ['SystemRoot' => (string) getenv('SystemRoot')], null] as $index => $environment) {
        $native = proc_open([PHP_BINARY, '-r', 'exit(7);'], [
            0 => ['file', 'NUL', 'r'],
            1 => ['file', 'NUL', 'w'],
            2 => STDERR,
        ], $nativePipes, null, $environment, ['bypass_shell' => true]);
        if (!is_resource($native)) {
            fwrite(STDERR, "native-process-probe $index: launch failed\n");
            continue;
        }
        $deadline = hrtime(true) + 3_000_000_000;
        do {
            $status = proc_get_status($native);
            if (!$status['running']) {
                break;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($native);
        }
        $close = proc_close($native);
        fwrite(STDERR, sprintf("native-process-probe %d: running=%s exit=%d hex=%08x close=%d\n", $index, $status['running'] ? 'yes' : 'no', $status['exitcode'], $status['exitcode'] & 0xffffffff, $close));
    }
}
$directResult = $runner->run($direct);
$check($directResult->exitCode === 7, sprintf('Direct subprocess exit status did not survive: exit=%s reason=%s signal=%s', var_export($directResult->exitCode, true), $directResult->terminationReason->value, var_export($directResult->terminationSignal, true)));
$timeout = $direct->arguments(['-r', 'usleep(3000000);'])->timeout(0.2)->terminationGrace(0.01);
$check($runner->run($timeout)->terminationReason === TerminationReason::TIMEOUT, 'Direct subprocess timeout failed.');

if (PHP_OS_FAMILY === 'Windows') {
    try {
        $runner->run(Command::executable(PHP_BINARY, ['-r', 'exit(0);']));
        throw new RuntimeException('Windows pipe request did not fail closed.');
    } catch (ProcessStartException) {
        // Native PHP cannot select proc_open pipes on Windows.
    }
    $check($runner->run($direct)->exitCode === 7, 'Unsupported Windows mode corrupted subsequent direct execution.');
} else {
    $command = Command::executable(PHP_BINARY, ['-r', 'echo stream_get_contents(STDIN);'])->stdin('portable');
    $check($runner->run($command)->stdout === 'portable', 'POSIX pipe transfer failed.');
    $idle = $runner->run(
        Command::executable(PHP_BINARY, ['-r', 'usleep(3000000);'])->terminationGrace(0.01),
        control: new ProcessControl(idleTimeoutSeconds: 0.2),
    );
    $check($idle->terminationReason === TerminationReason::IDLE_TIMEOUT, 'POSIX idle deadline failed.');
}

$calls = 0;
$cancelled = $runner->run(
    $direct->arguments(['-r', 'usleep(3000000);'])->terminationGrace(0.01),
    control: new ProcessControl(cancelled: static function () use (&$calls): bool {
        return ++$calls >= 3;
    }),
);
$check($cancelled->terminationReason === TerminationReason::CANCELLED, 'Direct subprocess cancellation failed.');

fwrite(STDOUT, "process-platform-ok " . PHP_OS_FAMILY . "\n");
