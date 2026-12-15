<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Exception\ApplicationStartupException;
use Infocyph\Runwire\Runtime\Enum\ApplicationStartupPhase;
use Infocyph\Runwire\Supervisor\Internal\WorkerChildRuntime;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use LogicException;
use RuntimeException;

it('reports safe worker-fatal cause metadata without changing exit semantics', function (bool $warmup, int $expectedExitCode, bool $anonymous): void {
    $log = tempnam(sys_get_temp_dir(), 'runwire-fatal-log-');
    if ($log === false) {
        throw new RuntimeException('Unable to allocate worker diagnostic log.');
    }

    try {
        $group = WorkerGroup::callbacks(
            name: 'fatal-diagnostic',
            count: 1,
            factory: static function () use ($warmup, $anonymous): void {
                $previous = new LogicException('private-upstream-credential');
                $failure = $anonymous
                    ? new class ('private-request-body', 0, $previous) extends RuntimeException {}
                : new RuntimeException('private-request-body', 0, $previous);

                throw $warmup
                    ? new ApplicationStartupException(ApplicationStartupPhase::WARMUP, $failure)
                    : $failure;
            },
        );

        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Unable to fork worker diagnostic fixture.');
        }

        if ($pid === 0) {
            ini_set('log_errors', '1');
            ini_set('error_log', $log);
            $readyStream = fopen('php://temp', 'w+');
            if ($readyStream === false) {
                throw new RuntimeException('Unable to open worker readiness fixture.');
            }
            WorkerChildRuntime::run($group, 0, 1, $readyStream);
        }

        $status = 0;
        $waitedPid = pcntl_waitpid($pid, $status);
        // PCNTL returns an int status; normalize the by-reference value through
        // a real runtime guard rather than relying on analyzer-specific inference.
        $exitStatus = (static function (mixed $value): int {
            if (!is_int($value)) {
                throw new RuntimeException('Worker wait status must be an integer.');
            }

            return $value;
        })($status);
        expect($waitedPid)->toBe($pid)
            ->and(pcntl_wifexited($exitStatus))->toBeTrue()
            ->and(pcntl_wexitstatus($exitStatus))->toBe($expectedExitCode);

        $record = file_get_contents($log);
        if (!is_string($record)) {
            throw new RuntimeException('Unable to read worker fatal diagnostics.');
        }
        expect($record)
            ->toContain('Runwire worker fatal: depth=0 type=')
            ->toContain('file=WorkerChildRuntimeFatalDiagnosticsTest.php')
            ->toContain('type=' . LogicException::class)
            ->not->toContain('private-upstream-credential')
            ->not->toContain('private-request-body')
            ->not->toContain(__DIR__ . DIRECTORY_SEPARATOR);

        $entries = preg_match_all('/Runwire worker fatal: depth=\d+/', $record);
        expect($entries)->toBe($warmup ? 3 : 2);

        $completeEntries = preg_match_all(
            '/Runwire worker fatal: depth=\d+ type=[^\s\x00]+ file=WorkerChildRuntimeFatalDiagnosticsTest\.php line=\d+/',
            $record,
        );
        expect($completeEntries)->toBe($entries)
            ->and($record)->toContain('type=' . ($anonymous ? 'RuntimeException@anonymous' : RuntimeException::class) . ' file=');
    } finally {
        unlink($log);
    }
})->with([
    'application fatal preserves exit 70' => [false, 70, false],
    'warmup failure preserves exit 78' => [true, 78, false],
    'anonymous application fatal preserves metadata and exit 70' => [false, 70, true],
    'anonymous warmup cause preserves metadata and exit 78' => [true, 78, true],
]);

it('contains pre-bootstrap failure in the child instead of entering inherited supervisor cleanup', function (): void {
    [$pid, $stream] = WorkerChildRuntime::fork('normalization-failure', 0, static function ($readyStream): never {
        throw new RuntimeException('private normalization detail');
    });

    try {
        expect($pid)->toBeGreaterThan(0);
        $status = 0;
        expect(pcntl_waitpid($pid, $status))->toBe($pid);
        \PHPUnit\Framework\Assert::assertIsInt($status);
        expect(pcntl_wifexited($status))->toBeTrue()
            ->and(pcntl_wexitstatus($status))->toBe(70);
    } finally {
        fclose($stream);
    }
});
