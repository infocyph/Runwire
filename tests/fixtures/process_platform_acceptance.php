<?php

declare(strict_types=1);

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Process\Command;
use Infocyph\Runwire\Process\Enum\IoMode;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\ProcessControl;
use Infocyph\Runwire\Process\ProcessResult;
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

$loop = new SelectLoop();
$runtime = new CoroutineRuntime($loop);
$baseline = $runner->ownershipSnapshot();
if ($windows) {
    try {
        $runner->startAsync($loop, $direct);
        throw new RuntimeException('Windows asynchronous process capability did not reject.');
    } catch (ProcessStartException) {
        $check($runner->ownershipSnapshot() === $baseline, 'Rejected Windows async launch acquired ownership.');
    }
    $runtime->run(static function (CoroutineScope $scope) use ($runner, $direct, $baseline, $check): void {
        try {
            $runner->runInScope($scope, $direct);
            throw new RuntimeException('Windows cooperative process capability did not reject.');
        } catch (ProcessStartException) {
            $check($runner->ownershipSnapshot() === $baseline, 'Rejected Windows cooperative launch acquired ownership.');
        }
    });
} else {
    $binary = str_repeat("x\0y", 65_536);
    $command = $direct->output(IoMode::CAPTURE, IoMode::CAPTURE)
        ->arguments(['-r', 'fwrite(STDERR,str_repeat("e",131072));echo stream_get_contents(STDIN);'])
        ->stdin($binary);
    $handle = $runner->startAsync($loop, $command);
    $check($runner->ownershipSnapshot()['active'] === $baseline['active'] + 1, 'Independent process admission was not accounted.');
    $result = $runtime->run(static fn(CoroutineScope $scope): ProcessResult => $handle->await($scope));
    $check($result->successful() && $result->stdout === $binary && $result->stderr === str_repeat('e', 131_072), 'Independent process full-duplex parity failed.');
    $check($handle->sampleResources() === null && $runner->ownershipSnapshot() === $baseline, 'Independent terminal resource ownership leaked.');
    $cooperative = $runtime->run(static fn(CoroutineScope $scope): ProcessResult => $runner->runInScope($scope, $command));
    $check($cooperative->successful() && $cooperative->stdout === $binary && $cooperative->stderr === str_repeat('e', 131_072), 'Cooperative process full-duplex parity failed.');
    $cancelledHandle = $runner->startAsync($loop, $timeout);
    $loop->delay(0.02, $cancelledHandle->cancel(...));
    $loop->run();
    $check($cancelledHandle->result()->terminationReason === TerminationReason::CANCELLED, 'Independent process cancellation failed.');
    $check($runner->ownershipSnapshot() === $baseline, 'POSIX asynchronous ownership did not return to baseline.');
}
$loopDiagnostics = $loop->diagnostics();
$check($loopDiagnostics->readWatchers === 0 && $loopDiagnostics->writeWatchers === 0 && $loopDiagnostics->timersActive === 0, 'Process platform fixture retained loop handles.');

fwrite(STDOUT, "process-platform-ok " . PHP_OS_FAMILY . "\n");
