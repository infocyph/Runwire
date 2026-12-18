<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Process\Internal\ProcessHandle;
use Infocyph\Runwire\Process\Internal\ProcessTerminator;

it('does not attribute newly discovered descendants to a root that becomes terminal during identity acquisition', function (): void {
    $marker = tempnam(sys_get_temp_dir(), 'runwire-root-identity-');
    \PHPUnit\Framework\Assert::assertIsString($marker);
    $script = <<<'PHP'
$child = proc_open([PHP_BINARY, '-r', 'usleep(4000000);'], [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR], $pipes);
if (!is_resource($child)) { exit(2); }
file_put_contents($argv[1], (string) proc_get_status($child)['pid']);
usleep(4000000);
PHP;
    $process = proc_open([PHP_BINARY, '-r', $script, $marker], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ], $pipes);
    \PHPUnit\Framework\Assert::assertIsResource($process);
    $handle = new ProcessHandle($process);
    try {
        $deadline = hrtime(true) + 1_000_000_000;
        do {
            $child = (int) file_get_contents($marker);
            if ($child > 1) {
                break;
            }
            usleep(5_000);
        } while (hrtime(true) < $deadline);
        expect($child)->toBeGreaterThan(1);
        $tracked = [];
        $calls = 0;
        ProcessTerminator::signalOwned(
            $process,
            $handle->status()['pid'],
            false,
            true,
            $tracked,
            static function () use (&$calls): bool { return ++$calls === 1; },
        );
        expect($tracked)->toBe([])
            ->and($handle->status()['running'])->toBeTrue()
            ->and(posix_kill($child, 0))->toBeTrue();
    } finally {
        $handle->abort();
        $handle->awaitStopped(1.0);
        $handle->close(wait: false);
        unlink($marker);
    }
});
