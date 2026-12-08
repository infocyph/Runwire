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

$expectRejected = static function (Command $command) use ($runner): void {
    try {
        $runner->run($command);
    } catch (ProcessStartException) {
        return;
    }

    throw new RuntimeException('Unsupported pipe request did not fail closed.');
};

if ($windows) {
    $expectRejected($direct->stdin('must not block'));
    $check($runner->run($direct)->exitCode === 7, 'Rejected input corrupted subsequent execution.');
}

if (!$windows || PHP_VERSION_ID >= 80500) {
    $output = $direct->output(IoMode::CAPTURE, IoMode::CAPTURE);
    $captured = $runner->run($output->arguments(['-r', 'fwrite(STDOUT,str_repeat("a",131072));fwrite(STDERR,str_repeat("b",131072));']));
    $check($captured->successful() && $captured->stdout === str_repeat('a', 131_072) && $captured->stderr === str_repeat('b', 131_072), 'Dual output capture was incomplete.');
    $received = '';
    $stream = $runner->run(
        $output->arguments(['-r', 'echo "first";flush();usleep(100000);echo "second";'])->output(IoMode::CAPTURE_AND_STREAM, IoMode::NULL),
        static function (string $chunk) use (&$received): void {
            $received .= $chunk;
        },
    );
    $check($stream->successful() && $stream->stdout === 'firstsecond' && $received === 'firstsecond', 'Combined capture and streaming failed.');
    $idle = $runner->run(
        $output->arguments(['-r', 'usleep(3000000);'])->terminationGrace(0.01),
        control: new ProcessControl(idleTimeoutSeconds: 0.2),
    );
    $check($idle->terminationReason === TerminationReason::IDLE_TIMEOUT && $idle->durationSeconds < 2.5, 'Silent output pipe exceeded idle supervision budget.');
    $limited = $runner->run($output->arguments(['-r', 'while(true){echo str_repeat("x",4096);}'])->maxOutputBytes(4096)->timeout(3.0)->terminationGrace(0.01));
    $check($limited->terminationReason === TerminationReason::OUTPUT_LIMIT && strlen($limited->stdout) <= 4096, 'Output limit failed.');
    $cancelCalls = 0;
    $cancelledOutput = $runner->run(
        $output->arguments(['-r', 'usleep(3000000);'])->terminationGrace(0.01),
        control: new ProcessControl(cancelled: static function () use (&$cancelCalls): bool {
            return ++$cancelCalls >= 3;
        }),
    );
    $check($cancelledOutput->terminationReason === TerminationReason::CANCELLED && $cancelledOutput->durationSeconds < 2.5, 'Silent output cancellation failed.');
    if (!$windows) {
        $command = $output->arguments(['-r', 'echo stream_get_contents(STDIN);'])->stdin('portable');
        $check($runner->run($command)->stdout === 'portable', 'POSIX pipe transfer failed.');
    }
} else {
    $expectRejected($direct->output(IoMode::CAPTURE, IoMode::CAPTURE));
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
