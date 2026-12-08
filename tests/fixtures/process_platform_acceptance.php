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

$windows = PHP_OS_FAMILY === 'Windows';
$runner = new ProcessRunner(new \Infocyph\Runwire\Process\ProcessPolicy(
    allowedEnvironmentKeys: $windows ? ['SystemRoot'] : [],
    inheritedEnvironmentKeys: $windows ? ['SystemRoot'] : [],
));
$direct = Command::executable(PHP_BINARY, ['-r', 'exit(7);'])->output(IoMode::NULL, IoMode::NULL);
if ($windows) {
    $root = getenv('SystemRoot');
    $check(is_string($root) && $root !== '', 'Windows PHP subprocess requires a valid SystemRoot.');
    $direct = $direct->inheritEnvironment();
    // Negative Windows startup/exit statuses are real failures, not missing status.
    $negative = $runner->run($direct->arguments(['-r', 'exit(-2);']));
    $check($negative->exitCode === -2 && !$negative->successful(), 'Signed Windows exit status was lost.');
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
