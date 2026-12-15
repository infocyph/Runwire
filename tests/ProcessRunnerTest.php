<?php

declare(strict_types=1);

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\ProcessStartException;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Process\Command;
use Infocyph\Runwire\Process\Enum\IoMode;
use Infocyph\Runwire\Process\Enum\OutputOverflowPolicy;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\Internal\ProcessHandle;
use Infocyph\Runwire\Process\Internal\ProcessTermination;
use Infocyph\Runwire\Process\ProcessControl;
use Infocyph\Runwire\Process\ProcessPolicy;
use Infocyph\Runwire\Process\ProcessResult;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Process\ProcessRunner;

/**
 * @param array{allowedExecutables?:list<string>|null,allowedEnvironmentKeys?:list<string>,allowedCwdRoots?:list<string>,maxArgumentCount?:int,maxArgumentBytes?:int,maxArgvBytes?:int,maxEnvironmentCount?:int,maxEnvironmentValueBytes?:int,maxEnvironmentBytes?:int,maxStdinBytes?:int,maxOutputBytes?:int,maxTimeoutSeconds?:float,maxTerminationGraceSeconds?:float,postExitDrainSeconds?:float,postKillWaitSeconds?:float,allowInheritedInput?:bool,allowUnlimitedTimeout?:bool,allowUnlimitedStreaming?:bool,executableSearchDirectories?:list<string>,inheritedEnvironmentKeys?:list<string>} $policy
 * @throws \InvalidArgumentException
 */
function processRunner(array $policy = []): ProcessRunner
{
    return new ProcessRunner(new ProcessPolicy(...$policy));
}

it('executes argv literally without a shell', function (): void {
    $result = processRunner()->run(Command::executable(PHP_BINARY, ['-r', 'echo $argv[1];', 'a;$(echo hacked)']));
    expect($result->successful())->toBeTrue()->and($result->stdout)->toBe('a;$(echo hacked)');
});

it('supports bounded string resource and producer stdin', function (): void {
    $runner = processRunner();
    $echo = static fn (mixed $input) : string => $runner->run(Command::executable(PHP_BINARY, ['-r', 'echo stream_get_contents(STDIN);'])->stdin($input))->stdout;
    $resource = fopen('php://temp', 'w+');
    if (!is_resource($resource)) {
        throw new RuntimeException('Unable to create process stdin stream fixture.');
    }
    fwrite($resource, 'resource');
    rewind($resource);
    $chunks = ['pro', 'ducer', null];
    $producer = static function (int $maxBytes) use (&$chunks): ?string {
        $chunk = array_shift($chunks);

        return $chunk === null ? null : substr($chunk, 0, $maxBytes);
    };
    expect($echo('string'))->toBe('string')
        ->and($echo($resource))->toBe('resource')
        ->and($echo($producer))->toBe('producer');
    fclose($resource);
});

it('drains stdout and stderr concurrently without deadlock', function (): void {
    $bytes = 262_144;
    $command = Command::executable(PHP_BINARY, ['-r', sprintf('$s=str_repeat("x",%d);fwrite(STDOUT,$s);fwrite(STDERR,$s);', $bytes)])->maxOutputBytes($bytes * 2);
    $result = processRunner()->run($command);
    expect(strlen($result->stdout))->toBe($bytes)
        ->and(strlen($result->stderr))->toBe($bytes)
        ->and($result->stdoutBytes)->toBe($bytes)
        ->and($result->stderrBytes)->toBe($bytes);
});

it('streams output without retaining capture buffers', function (): void {
    $stdout = '';
    $stderr = '';
    $command = Command::executable(PHP_BINARY, ['-r', 'fwrite(STDOUT,"out");fwrite(STDERR,"err");'])->output(IoMode::STREAM, IoMode::STREAM);
    $result = processRunner()->run(
        $command,
        static function (string $chunk) use (&$stdout): void { $stdout .= $chunk; },
        static function (string $chunk) use (&$stderr): void { $stderr .= $chunk; },
    );
    expect($stdout)->toBe('out')->and($stderr)->toBe('err')->and($result->stdout)->toBe('')->and($result->stderr)->toBe('');
});

it('truncates or terminates explicitly when output exceeds its ceiling', function (): void {
    $truncate = Command::executable(PHP_BINARY, ['-r', 'echo str_repeat("x",10000);fwrite(STDERR,str_repeat("y",10000));'])
        ->maxOutputBytes(1_000)->overflowPolicy(OutputOverflowPolicy::TRUNCATE);
    $truncated = processRunner()->run($truncate);
    expect(strlen($truncated->stdout) + strlen($truncated->stderr))->toBe(1_000)
        ->and($truncated->outputLimitExceeded())->toBeTrue()
        ->and($truncated->successful())->toBeTrue();

    $terminate = Command::executable(PHP_BINARY, ['-r', 'while(true){echo str_repeat("x",4096);}'])
        ->maxOutputBytes(10_000)->timeout(5.0)->terminationGrace(0.05);
    expect(processRunner()->run($terminate)->terminationReason)->toBe(TerminationReason::OUTPUT_LIMIT);
});

it('terminates a process when its execution deadline expires', function (): void {
    $command = Command::executable(PHP_BINARY, ['-r', 'while(true){usleep(100000);}'])
        ->timeout(0.15)->terminationGrace(0.05);
    $result = processRunner()->run($command);
    expect($result->terminationReason)->toBe(TerminationReason::TIMEOUT)
        ->and($result->timedOut())->toBeTrue()
        ->and($result->successful())->toBeFalse();
});

it('escalates a ready TERM-resistant child from TERM to KILL at the timeout and grace boundaries', function (): void {
    $command = Command::executable(PHP_BINARY, ['-r', 'pcntl_async_signals(true);pcntl_signal(SIGTERM,SIG_IGN);fwrite(STDOUT,"ready\\n");fflush(STDOUT);while(true){usleep(100000);}'])
        ->terminationGrace(0.05);
    $child = proc_open(
        [$command->executable, ...$command->arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    \PHPUnit\Framework\Assert::assertIsResource($child);
    $handle = new ProcessHandle($child);

    try {
        stream_set_timeout($pipes[1], 5);
        expect(fgets($pipes[1]))->toBe("ready\n");
        $deadline = hrtime(true);
        $termination = new ProcessTermination(new ProcessPolicy(), $deadline);
        $termination->observe($handle, $command, true, $deadline - 1);
        expect($termination->reason())->toBe(TerminationReason::EXITED);
        $termination->observe($handle, $command, true, $deadline);
        expect($termination->reason())->toBe(TerminationReason::TIMEOUT)
            ->and($handle->status()['running'])->toBeTrue();
        $termination->observe($handle, $command, true, $deadline + 49_999_999);
        expect($handle->status()['running'])->toBeTrue();
        $termination->observe($handle, $command, true, $deadline + 50_000_000);
        $handle->awaitStopped(2.0);
        $status = $handle->status();
        expect($status['running'])->toBeFalse()
            ->and($status['signaled'])->toBeTrue()
            ->and($status['termsig'])->toBe(SIGKILL)
            ->and($termination->reason())->toBe(TerminationReason::TIMEOUT);
    } finally {
        fclose($pipes[1]);
        if (!$handle->stopped()) {
            $handle->abort();
            $handle->awaitStopped(2.0);
        }
        $handle->close(wait: false);
    }
});

it('enforces executable environment cwd and command resource policy', function (): void {
    $root = sys_get_temp_dir();
    $runner = processRunner([
        'allowedExecutables' => [PHP_BINARY],
        'allowedEnvironmentKeys' => ['RUNWIRE_TEST'],
        'allowedCwdRoots' => [$root],
        'maxTerminationGraceSeconds' => 0.5,
    ]);
    $command = Command::executable(PHP_BINARY, ['-r', 'echo getenv("RUNWIRE_TEST")."|".getcwd();'])
        ->environment(['RUNWIRE_TEST' => 'yes'])
        ->cwd($root)
        ->terminationGrace(0.5);
    $canonicalRoot = realpath($root);
    \PHPUnit\Framework\Assert::assertIsString($canonicalRoot);
    expect($runner->run($command)->stdout)->toBe('yes|' . $canonicalRoot);
    expect(fn () => $runner->run($command->environment(['DENIED' => 'x'])))->toThrow(ProcessStartException::class)
        ->and(fn () => $runner->run($command->terminationGrace(1.0)))->toThrow(ProcessStartException::class);
});


it('rejects unauthorized process inputs without including raw command data in diagnostics', function (): void {
    $runner = processRunner(['allowedExecutables' => [], 'allowedEnvironmentKeys' => []]);
    expect(fn () => $runner->run(Command::executable(PHP_BINARY)))
        ->toThrow(ProcessStartException::class, 'Executable is not allowed by process policy.');

    $runner = processRunner(['allowedExecutables' => [PHP_BINARY]]);
    $command = Command::executable(PHP_BINARY);
    expect(fn () => $runner->run($command->environment(["DENIED\nPRIVATE" => 'secret'])))
        ->toThrow(ProcessStartException::class, 'Environment variable is not allowed.')
        ->and(fn () => $runner->run($command->cwd(sys_get_temp_dir())))
        ->toThrow(ProcessStartException::class, 'Working directory is outside allowed roots.')
        ->and(fn () => $runner->run($command->arguments(["bad\0argument"])))
        ->toThrow(ProcessStartException::class, 'Process arguments cannot contain NUL bytes.');
});

it('rejects an executable search alias and cwd symlink escaping their granted roots', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $runner = processRunner(['allowedExecutables' => [PHP_BINARY]]);
        expect(fn () => $runner->run(Command::executable(PHP_BINARY . ':alternate.exe')))
            ->toThrow(ProcessStartException::class)
            ->and(fn () => $runner->run(Command::executable(PHP_BINARY)->cwd(sys_get_temp_dir())))
            ->toThrow(ProcessStartException::class, 'Working directory is outside allowed roots.');

        return;
    }
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'runwire-command-' . bin2hex(random_bytes(8));
    $allowed = $root . DIRECTORY_SEPARATOR . 'allowed';
    $outside = $root . DIRECTORY_SEPARATOR . 'outside';
    $binary = $allowed . DIRECTORY_SEPARATOR . 'php-alias';
    $directory = $allowed . DIRECTORY_SEPARATOR . 'cwd-alias';
    \PHPUnit\Framework\Assert::assertTrue(mkdir($root, 0700));
    try {
        \PHPUnit\Framework\Assert::assertTrue(mkdir($allowed, 0700));
        \PHPUnit\Framework\Assert::assertTrue(mkdir($outside, 0700));
        \PHPUnit\Framework\Assert::assertTrue(symlink(PHP_BINARY, $binary));
        \PHPUnit\Framework\Assert::assertTrue(symlink($outside, $directory));
        $runner = processRunner([
            'allowedExecutables' => [PHP_BINARY],
            'executableSearchDirectories' => [$allowed],
            'allowedCwdRoots' => [$allowed],
        ]);
        expect(fn () => $runner->run(Command::executable('php-alias')))
            ->toThrow(ProcessStartException::class, 'Executable is unavailable or outside trusted search roots.')
            ->and(fn () => $runner->run(Command::executable(PHP_BINARY)->cwd($directory)))
            ->toThrow(ProcessStartException::class, 'Working directory is outside allowed roots.');
    } finally {
        if (is_link($binary)) {
            unlink($binary);
        }
        if (is_link($directory)) {
            unlink($directory);
        }
        if (is_dir($allowed)) {
            rmdir($allowed);
        }
        if (is_dir($outside)) {
            rmdir($outside);
        }
        rmdir($root);
    }
});

it('normalizes exit status and fails before spawn for invalid executable or oversized stdin', function (): void {
    $runner = processRunner(['maxStdinBytes' => 4]);
    expect($runner->run(Command::executable(PHP_BINARY, ['-r', 'exit(7);']))->exitCode)->toBe(7)
        ->and(fn () => $runner->run(Command::executable('/definitely/missing/runwire-binary')))->toThrow(ProcessStartException::class)
        ->and(fn () => $runner->run(Command::executable(PHP_BINARY)->stdin('12345')))->toThrow(ProcessStartException::class);
});

it('rejects non-stream stdin resources before spawning the configured command', function (): void {
    $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $fixture = proc_open(
        [PHP_BINARY, '-r', 'usleep(500000);'],
        [0 => ['file', $nullDevice, 'r'], 1 => ['file', $nullDevice, 'w'], 2 => ['file', $nullDevice, 'w']],
        $pipes,
    );
    if (!is_resource($fixture)) {
        throw new RuntimeException('Unable to start process resource fixture.');
    }

    try {
        expect(fn() => Command::executable(PHP_BINARY)->stdin($fixture))
            ->toThrow(InvalidArgumentException::class, 'stdin resource must be a stream.');
    } finally {
        proc_terminate($fixture, 9);
        proc_close($fixture);
    }
});

it('requires a consumer for stream mode', function (): void {
    $command = Command::executable(PHP_BINARY)->output(IoMode::STREAM, IoMode::NULL);
    expect(fn () => processRunner()->run($command))->toThrow(ProcessStartException::class);
});

it('terminates descendants with an isolated POSIX process group', function (): void {
    if (
        DIRECTORY_SEPARATOR === '\\'
        || !function_exists('posix_setpgid')
        || !function_exists('posix_kill')
    ) {
        expect(function_exists('posix_setpgid') && function_exists('posix_kill'))->toBeFalse();

        return;
    }

    $marker = tempnam(sys_get_temp_dir(), 'runwire-process-group-');
    if (!is_string($marker)) {
        throw new RuntimeException('Unable to create process-group marker fixture.');
    }
    unlink($marker);

    $script = <<<'PHP'
$marker = $argv[1];
$childCode = <<<'CHILD'
pcntl_async_signals(true);
$marker = $argv[1];
pcntl_signal(SIGTERM, static function () use ($marker): void {
    file_put_contents($marker, 'terminated');
    exit(0);
});
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
while (true) { usleep(100000); }
CHILD;
$child = proc_open([PHP_BINARY, '-r', $childCode, $marker], [
    0 => ['file', '/dev/null', 'r'],
    1 => ['pipe', 'w'],
    2 => STDERR,
], $pipes);
if (!is_resource($child)) {
    exit(2);
}
$ready = fgets($pipes[1]);
fclose($pipes[1]);
if ($ready !== "ready\n") {
    exit(3);
}
pcntl_async_signals(true);
pcntl_signal(SIGTERM, SIG_IGN);
while (true) { usleep(100000); }
PHP;

    try {
        $result = processRunner()->run(
            Command::executable(PHP_BINARY, ['-r', $script, $marker])
                ->timeout(0.75)
                ->terminationGrace(0.25),
        );

        expect($result->timedOut())->toBeTrue()
            ->and(is_file($marker))->toBeTrue()
            ->and(file_get_contents($marker))->toBe('terminated');
    } finally {
        if (is_file($marker)) {
            unlink($marker);
        }
    }
});

it('remains reusable across repeated forced terminations', function (): void {
    if (!function_exists('pcntl_signal') || !defined('SIGTERM')) {
        expect(function_exists('pcntl_signal') && defined('SIGTERM'))->toBeFalse();

        return;
    }

    $runner = processRunner(['postKillWaitSeconds' => 0.25]);
    for ($attempt = 0; $attempt < 3; ++$attempt) {
        $command = Command::executable(PHP_BINARY, [
            '-r',
            'pcntl_async_signals(true);pcntl_signal(SIGTERM,SIG_IGN);while(true){usleep(100000);}',
        ])->timeout(0.05)->terminationGrace(0.01);

        expect($runner->run($command)->timedOut())->toBeTrue();
    }

    expect($runner->run(Command::executable(PHP_BINARY, ['-r', 'echo "ok";']))->stdout)->toBe('ok');
});

it('rejects an already closed stdin resource without corrupting subsequent runs', function (): void {
    $closed = fopen('php://temp', 'w+');
    if (!is_resource($closed)) {
        throw new RuntimeException('Unable to create closed stdin fixture.');
    }
    fclose($closed);

    $runner = processRunner();
    expect(fn () => Command::executable(PHP_BINARY, ['-r', 'echo stream_get_contents(STDIN);'])->stdin($closed))
        ->toThrow(InvalidArgumentException::class);
    expect($runner->run(Command::executable(PHP_BINARY, ['-r', 'echo "ready";']))->stdout)->toBe('ready');
});

it('records terminate-policy overflow even after the child has exited', function (): void {
    $child = proc_open(
        [PHP_BINARY, '-r', 'exit(0);'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    \PHPUnit\Framework\Assert::assertIsResource($child);
    $handle = new ProcessHandle($child);
    try {
        $handle->close();
        $termination = new ProcessTermination(new ProcessPolicy(), 1);
        $termination->observeOutputLimit($handle, Command::executable(PHP_BINARY), true, false);
        expect($termination->reason())->toBe(TerminationReason::OUTPUT_LIMIT)
            ->and($termination->deadlines(100))->toBe([null, null, null, 100]);
        $termination->request($handle, Command::executable(PHP_BINARY), TerminationReason::TIMEOUT, 2, false);
        expect($termination->reason())->toBe(TerminationReason::OUTPUT_LIMIT);
    } finally {
        $handle->close(wait: false);
    }
});

it('never reports successful execution after terminate-policy overflow', function (): void {
    $result = processRunner()->run(Command::executable(PHP_BINARY, ['-r', 'echo "overflow";'])->maxOutputBytes(1));
    expect($result->terminationReason)->toBe(TerminationReason::OUTPUT_LIMIT)
        ->and($result->successful())->toBeFalse()
        ->and($result->stdout)->toBe('o');
});

it('does not launch an already cancelled command', function (): void {
    $source = new CancellationSource();
    $source->cancel(CancellationReason::HOST_CANCELLED);
    $result = processRunner()->run(
        Command::executable(PHP_BINARY, ['-r', 'echo "unexpected";']),
        control: new ProcessControl(token: $source->token()),
    );
    expect($result->terminationReason)->toBe(TerminationReason::CANCELLED)
        ->and($result->exitCode)->toBeNull()
        ->and($result->stdoutBytes)->toBe(0)
        ->and($result->interruptionSignal)->toBeNull()
        ->and($result->successful())->toBeFalse();
});

it('observes native token deadlines even when the subprocess has no output', function (): void {
    $source = new CancellationSource(RequestDeadline::afterSeconds(0.1, hrtime(true)));
    $result = processRunner()->run(
        Command::executable(PHP_BINARY, ['-r', 'usleep(2000000);'])->timeout(3.0)->terminationGrace(0.01),
        control: new ProcessControl(token: $source->token()),
    );
    expect($result->terminationReason)->toBe(TerminationReason::CANCELLED)
        ->and($result->successful())->toBeFalse()
        ->and($result->durationSeconds)->toBeLessThan(2.0);
});

it('observes cancellation probes during silent execution and keeps runs independent', function (): void {
    $calls = 0;
    $runner = processRunner();
    $result = $runner->run(
        Command::executable(PHP_BINARY, ['-r', 'usleep(2000000);'])->terminationGrace(0.01),
        control: new ProcessControl(cancelled: static function () use (&$calls): bool {
            return ++$calls >= 3;
        }),
    );
    expect($result->terminationReason)->toBe(TerminationReason::CANCELLED)
        ->and($runner->run(Command::executable(PHP_BINARY, ['-r', 'echo "ok";']))->stdout)->toBe('ok');
});

it('renews heartbeats on silent children and terminates on lease loss', function (): void {
    $calls = 0;
    $result = processRunner()->run(
        Command::executable(PHP_BINARY, ['-r', 'usleep(2000000);'])->terminationGrace(0.01),
        control: new ProcessControl(
            heartbeat: static function () use (&$calls): bool {
                return ++$calls < 3;
            },
            heartbeatIntervalSeconds: 0.025,
        ),
    );
    expect($calls)->toBe(3)
        ->and($result->terminationReason)->toBe(TerminationReason::HEARTBEAT_LOST)
        ->and($result->successful())->toBeFalse();
});

it('stops calling the stdin producer when supervision requests termination', function (TerminationReason $reason): void {
    $polls = 0;
    $control = $reason === TerminationReason::CANCELLED
        ? new ProcessControl(cancelled: static function () use (&$polls): bool {
            return ++$polls >= 2;
        })
        : new ProcessControl(heartbeat: static fn (): bool => false);
    $command = Command::executable(PHP_BINARY, ['-r', 'usleep(2000000);'])
        ->terminationGrace(0.01)
        ->stdin(static function (): never {
            throw new LogicException('stdin producer called after termination.');
        });

    expect(processRunner()->run($command, control: $control)->terminationReason)->toBe($reason);
})->with([TerminationReason::CANCELLED, TerminationReason::HEARTBEAT_LOST]);

it('rejects non-positive and non-finite heartbeat intervals', function (float $interval): void {
    expect(fn () => new ProcessControl(heartbeat: static fn (): bool => true, heartbeatIntervalSeconds: $interval))
        ->toThrow(InvalidArgumentException::class);
})->with([0.0, -1.0, INF, NAN]);

it('terminates silent children at the idle deadline', function (): void {
    $result = processRunner()->run(
        Command::executable(PHP_BINARY, ['-r', 'usleep(2000000);'])->timeout(3.0)->terminationGrace(0.01),
        control: new ProcessControl(idleTimeoutSeconds: 0.1),
    );
    expect($result->terminationReason)->toBe(TerminationReason::IDLE_TIMEOUT)
        ->and($result->timedOut())->toBeTrue()
        ->and($result->successful())->toBeFalse();
});

it('refreshes idle deadlines when child output progresses', function (): void {
    $result = processRunner()->run(
        Command::executable(PHP_BINARY, ['-r', 'for($i=0;$i<8;$i++){echo "x";usleep(50000);}'])->timeout(3.0),
        control: new ProcessControl(idleTimeoutSeconds: 0.25),
    );
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('xxxxxxxx');
});

it('rejects an idle deadline without observable input or output', function (): void {
    expect(fn () => processRunner()->run(
        Command::executable(PHP_BINARY)->output(IoMode::INHERIT, IoMode::NULL),
        control: new ProcessControl(idleTimeoutSeconds: 1.0),
    ))->toThrow(ProcessStartException::class);
});

it('requires explicit policy permission for inherited standard input', function (): void {
    $command = Command::executable(PHP_BINARY)->inheritInput();
    expect(fn () => processRunner()->run($command))->toThrow(ProcessStartException::class)
        ->and(fn () => $command->stdin('conflicting input'))->toThrow(InvalidArgumentException::class);
});

it('inherits all three standard streams without capturing or allocating a terminal', function (): void {
    $interactive = Command::executable(PHP_BINARY)->interactive();
    expect($interactive->inheritInput)->toBeTrue()
        ->and($interactive->stdoutMode)->toBe(IoMode::INHERIT)
        ->and($interactive->stderrMode)->toBe(IoMode::INHERIT);

    $code = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
        . ' $runner = new \Infocyph\Runwire\Process\ProcessRunner(new \Infocyph\Runwire\Process\ProcessPolicy(allowInheritedInput: true));'
        . ' $command = \Infocyph\Runwire\Process\Command::executable(PHP_BINARY, ["-r", "echo stream_get_contents(STDIN); fwrite(STDERR, \"err\");"])->interactive();'
        . ' exit($runner->run($command)->successful() ? 0 : 1);';
    $result = processRunner()->run(Command::executable(PHP_BINARY, ['-r', $code])->stdin('inherited'));
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('inherited')
        ->and($result->stderr)->toBe('err');
});

it('restores parent signal handlers and records interruption independently of the child signal', function (): void {
    $code = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
        . ' pcntl_async_signals(false); pcntl_signal(SIGINT, SIG_IGN);'
        . ' $runner = new \Infocyph\Runwire\Process\ProcessRunner();'
        . ' $calls = 0; $control = new \Infocyph\Runwire\Process\ProcessControl(cancelled: static function () use (&$calls): bool {'
        . ' if (++$calls === 2) { posix_kill(getmypid(), SIGINT); } return false; }, handleSignals: true);'
        . ' $command = \Infocyph\Runwire\Process\Command::executable(PHP_BINARY, ["-r", "usleep(2000000);"])->terminationGrace(0.01);'
        . ' $result = $runner->run($command, control: $control);'
        . ' echo json_encode([$result->terminationReason->value, $result->interruptionSignal, pcntl_signal_get_handler(SIGINT) === SIG_IGN, pcntl_async_signals()]);';
    $result = processRunner()->run(Command::executable(PHP_BINARY, ['-r', $code]));
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('["interrupted",2,true,false]');
});

it('rejects opt-in signal handling when an existing custom handler owns the signal', function (): void {
    $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
        . ' $handler = static function (): void {}; pcntl_signal(SIGTERM, $handler);'
        . ' $runner = new \Infocyph\Runwire\Process\ProcessRunner();'
        . ' try { $runner->run(\Infocyph\Runwire\Process\Command::executable(PHP_BINARY, ["-r", "exit(0);"]),'
        . ' control: new \Infocyph\Runwire\Process\ProcessControl(handleSignals: true)); exit(1); }'
        . ' catch (\Infocyph\Runwire\Exception\ProcessStartException) { echo pcntl_signal_get_handler(SIGTERM) === $handler ? "preserved" : "changed"; }';
    $result = processRunner()->run(Command::executable(PHP_BINARY, ['-r', $script]));
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('preserved');
});

it('allows trusted long-running commands without a total deadline', function (): void {
    $command = Command::executable(PHP_BINARY, ['-r', 'usleep(100000);echo "done";'])->timeout(0.01);
    $control = new ProcessControl(unlimitedTimeout: true);
    expect(fn () => processRunner()->run($command, control: $control))->toThrow(ProcessStartException::class);
    $result = processRunner(['allowUnlimitedTimeout' => true])->run($command, control: $control);
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('done');
});

it('streams beyond the capture budget only under explicit policy', function (): void {
    $bytes = 0;
    $consumer = static function (string $chunk) use (&$bytes): void {
        $bytes += strlen($chunk);
    };
    $command = Command::executable(PHP_BINARY, ['-r', 'echo str_repeat("x", 262144);fwrite(STDERR,"ok");'])
        ->output(IoMode::STREAM, IoMode::CAPTURE)->maxOutputBytes(16);
    $control = new ProcessControl(unlimitedStreaming: true);
    expect(fn () => processRunner()->run($command, $consumer, control: $control))->toThrow(ProcessStartException::class);
    $result = processRunner(['allowUnlimitedStreaming' => true])->run($command, $consumer, control: $control);
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('')
        ->and($result->stderr)->toBe('ok')
        ->and($result->stdoutBytes)->toBe(262_144)
        ->and($bytes)->toBe(262_144);
});

it('keeps separate finite capture and stream ceilings inside the aggregate policy', function (): void {
    $command = Command::executable(PHP_BINARY, ['-r', 'echo "abcdef";fwrite(STDERR,"ok");'])
        ->output(IoMode::STREAM, IoMode::CAPTURE)->maxOutputBytes(2)
        ->overflowPolicy(OutputOverflowPolicy::TRUNCATE);
    $received = '';
    $consumer = static function (string $chunk) use (&$received): void {
        $received .= $chunk;
    };
    $control = new ProcessControl(streamLimitBytes: 4);
    expect(fn () => processRunner(['maxOutputBytes' => 5])->run($command, $consumer, control: $control))
        ->toThrow(ProcessStartException::class);
    $result = processRunner(['maxOutputBytes' => 6])->run($command, $consumer, control: $control);
    expect($result->successful())->toBeTrue()
        ->and($received)->toBe('abcd')
        ->and($result->stderr)->toBe('ok')
        ->and($result->stdoutTruncated)->toBeTrue();
});

it('captures and streams the same output through one sink', function (): void {
    $received = '';
    $command = Command::executable(PHP_BINARY, ['-r', 'echo "abcdef";'])
        ->output(IoMode::CAPTURE_AND_STREAM, IoMode::NULL);
    $result = processRunner()->run($command, static function (string $chunk) use (&$received): void {
        $received .= $chunk;
    });
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('abcdef')
        ->and($received)->toBe('abcdef');
});

it('continues forwarding output after bounded capture truncation', function (): void {
    $received = '';
    $command = Command::executable(PHP_BINARY, ['-r', 'echo "abcdef";'])
        ->output(IoMode::CAPTURE_AND_STREAM, IoMode::NULL)
        ->maxOutputBytes(2)->overflowPolicy(OutputOverflowPolicy::TRUNCATE);
    $result = processRunner(['allowUnlimitedStreaming' => true])->run(
        $command,
        static function (string $chunk) use (&$received): void {
            $received .= $chunk;
        },
        control: new ProcessControl(unlimitedStreaming: true),
    );
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('ab')
        ->and($received)->toBe('abcdef')
        ->and($result->stdoutTruncated)->toBeTrue();
});

it('escalates a known live descendant after the terminating leader exits', function (): void {
    if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_kill')) {
        expect(PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_kill'))->toBeTrue();

        return;
    }

    $marker = tempnam(sys_get_temp_dir(), 'runwire-descendant-');
    \PHPUnit\Framework\Assert::assertIsString($marker);
    $script = <<<'PHP'
$code = 'pcntl_async_signals(true);pcntl_signal(SIGTERM,SIG_IGN);file_put_contents($argv[1],(string)getmypid());usleep(4000000);';
$child = proc_open([PHP_BINARY, '-r', $code, $argv[1]], [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR], $pipes);
if (!is_resource($child)) { exit(2); }
while (true) { usleep(100000); }
PHP;
    try {
        $result = processRunner()->run(
            Command::executable(PHP_BINARY, ['-r', $script, $marker])->timeout(0.75)->terminationGrace(0.1),
        );
        $pid = (int) file_get_contents($marker);
        expect($pid)->toBeGreaterThan(1)->and($result->timedOut())->toBeTrue();
        $path = sprintf('/proc/%d/stat', $pid);
        $stat = is_readable($path) ? file_get_contents($path) : false;
        if (is_string($stat)) {
            $end = strrpos($stat, ')');
            \PHPUnit\Framework\Assert::assertIsInt($end);
            expect(in_array(trim(substr($stat, $end + 1))[0], ['Z', 'X'], true))->toBeTrue();
        }
    } finally {
        unlink($marker);
    }
});

it('preserves a throwing lifecycle probe and reaps the direct child', function (): void {
    $marker = tempnam(sys_get_temp_dir(), 'runwire-callback-pid-');
    \PHPUnit\Framework\Assert::assertIsString($marker);
    $failure = new LogicException('Lifecycle probe failed.');
    try {
        $command = Command::executable(PHP_BINARY, ['-r', 'file_put_contents($argv[1],(string)getmypid());usleep(4000000);', $marker]);
        $runner = processRunner();
        $control = new ProcessControl(
            heartbeat: static function () use ($marker, $failure): bool {
                if ((int) file_get_contents($marker) > 1) {
                    throw $failure;
                }

                return true;
            },
            heartbeatIntervalSeconds: 0.025,
        );
        try {
            $runner->run($command, control: $control);
            throw new RuntimeException('Expected lifecycle failure.');
        } catch (LogicException $error) {
            expect($error)->toBe($failure);
        }
        $pid = (int) file_get_contents($marker);
        expect($pid)->toBeGreaterThan(1);
        if (function_exists('posix_kill')) {
            expect(posix_kill($pid, 0))->toBeFalse();
        }
        expect($runner->run(Command::executable(PHP_BINARY, ['-r', 'echo "ok";']))->stdout)->toBe('ok');
    } finally {
        unlink($marker);
    }
});

it('rejects use of an inherited process handle after fork', function (): void {
    $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
        . ' $child = proc_open([PHP_BINARY, "-r", "usleep(3000000);"], [0=>["file","/dev/null","r"],1=>["file","/dev/null","w"],2=>["file","/dev/null","w"]], $pipes);'
        . ' if (!is_resource($child)) { exit(2); }'
        . ' $handle = new \Infocyph\Runwire\Process\Internal\ProcessHandle($child);'
        . ' try { $fork = pcntl_fork();'
        . ' if ($fork === 0) { try { $handle->abort(); } catch (\Infocyph\Runwire\Exception\ProcessException) { exit(0); } exit(1); }'
        . ' if ($fork < 0) { exit(3); }'
        . ' pcntl_waitpid($fork, $status);'
        . ' echo json_encode([pcntl_wifexited($status),pcntl_wexitstatus($status),proc_get_status($handle->resource())["running"]]);'
        . ' } finally { $handle->abort(); $handle->close(); }';
    $result = processRunner()->run(Command::executable(PHP_BINARY, ['-r', $script]));
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('[true,0,true]');
});

it('resolves a basename only through explicit trusted executable directories', function (): void {
    $command = Command::executable(basename(PHP_BINARY), ['-r', 'echo "resolved";']);
    expect(fn () => processRunner()->run($command))->toThrow(ProcessStartException::class);
    $runner = processRunner([
        'allowedExecutables' => [PHP_BINARY],
        'executableSearchDirectories' => [dirname(PHP_BINARY)],
    ]);
    expect($runner->run($command)->stdout)->toBe('resolved')
        ->and(fn () => $runner->run(Command::executable('../' . basename(PHP_BINARY))))->toThrow(ProcessStartException::class)
        ->and(fn () => $runner->run(Command::executable(PHP_BINARY . "\0")))->toThrow(ProcessStartException::class);
});

it('inherits only allowlisted environment keys and applies explicit overlays', function (): void {
    $previous = getenv('RUNWIRE_INHERIT_FIXTURE');
    $secret = getenv('RUNWIRE_PRIVATE_FIXTURE');
    putenv('RUNWIRE_INHERIT_FIXTURE=ambient');
    putenv('RUNWIRE_PRIVATE_FIXTURE=private');
    try {
        $command = Command::executable(PHP_BINARY, ['-r', 'echo json_encode([getenv("RUNWIRE_INHERIT_FIXTURE"),getenv("RUNWIRE_PRIVATE_FIXTURE")]);']);
        $runner = processRunner([
            'allowedEnvironmentKeys' => ['RUNWIRE_INHERIT_FIXTURE'],
            'inheritedEnvironmentKeys' => ['RUNWIRE_INHERIT_FIXTURE'],
        ]);
        expect($runner->run($command)->stdout)->toBe('[false,false]')
            ->and($runner->run($command->inheritEnvironment())->stdout)->toBe('["ambient",false]')
            ->and($runner->run($command->inheritEnvironment()->environment(['RUNWIRE_INHERIT_FIXTURE' => 'override']))->stdout)->toBe('["override",false]')
            ->and(fn () => processRunner()->run($command->inheritEnvironment()))->toThrow(ProcessStartException::class)
            ->and(fn () => new ProcessPolicy(inheritedEnvironmentKeys: ['UNGRANTED']))->toThrow(InvalidArgumentException::class);
    } finally {
        putenv($previous === false ? 'RUNWIRE_INHERIT_FIXTURE' : 'RUNWIRE_INHERIT_FIXTURE=' . $previous);
        putenv($secret === false ? 'RUNWIRE_PRIVATE_FIXTURE' : 'RUNWIRE_PRIVATE_FIXTURE=' . $secret);
    }
});

it('handles early child stdin closure without masking a normal exit', function (): void {
    $command = Command::executable(PHP_BINARY, ['-r', 'fclose(STDIN); usleep(100000); echo "ok";'])
        ->stdin(str_repeat('x', 524_288));
    $result = processRunner()->run($command);
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('ok');
});

it('supervises a quiet worker lease while stdin is backpressured', function (): void {
    $renewals = 0;
    $runner = processRunner();
    $control = new ProcessControl(
        heartbeat: static function () use (&$renewals): bool {
            return ++$renewals < 3;
        },
        heartbeatIntervalSeconds: 0.025,
        idleTimeoutSeconds: 2.0,
    );
    $command = Command::executable(PHP_BINARY, ['-r', 'usleep(4000000);'])
        ->stdin(str_repeat('x', 524_288))
        ->timeout(3.0)
        ->terminationGrace(0.01);

    $result = $runner->run($command, control: $control);
    expect($result->terminationReason)->toBe(TerminationReason::HEARTBEAT_LOST)
        ->and($result->successful())->toBeFalse()
        ->and($renewals)->toBe(3)
        ->and($runner->run(Command::executable(PHP_BINARY, ['-r', 'echo "next";']))->stdout)->toBe('next');
});

it('gives cancellation priority over a due lease renewal without spawning', function (): void {
    $renewals = 0;
    $result = processRunner()->run(
        Command::executable(PHP_BINARY, ['-r', 'echo "must-not-run";']),
        control: new ProcessControl(
            cancelled: static fn (): bool => true,
            heartbeat: static function () use (&$renewals): bool {
                ++$renewals;

                return false;
            },
        ),
    );
    expect($result->terminationReason)->toBe(TerminationReason::CANCELLED)
        ->and($result->exitCode)->toBeNull()
        ->and($result->stdout)->toBe('')
        ->and($renewals)->toBe(0);
});

it('preserves all stdin bytes while the child writes output and reads input in small chunks', function (): void {
    $input = str_repeat('runwire-input-0123456789', 16_384);
    $script = <<<'PHP'
fwrite(STDERR, str_repeat('e', 131072));
$data = '';
while (!feof(STDIN)) {
    $chunk = fread(STDIN, 1024);
    if ($chunk === false) { exit(2); }
    $data .= $chunk;
    usleep(100);
}
echo $data;
PHP;
    $result = processRunner()->run(
        Command::executable(PHP_BINARY, ['-r', $script])->stdin($input)->timeout(5.0),
    );
    expect($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe($input)
        ->and($result->stderr)->toBe(str_repeat('e', 131_072));
});

it('observes cancellation with pending input when the child does not read stdin', function (): void {
    $source = new CancellationSource(RequestDeadline::afterSeconds(0.15, hrtime(true)));
    $result = processRunner()->run(
        Command::executable(PHP_BINARY, ['-r', 'usleep(3000000);'])->stdin(str_repeat('i', 524_288))->timeout(4.0)->terminationGrace(0.01),
        control: new ProcessControl(token: $source->token()),
    );
    expect($result->terminationReason)->toBe(TerminationReason::CANCELLED)
        ->and($result->timedOut())->toBeFalse()
        ->and($result->durationSeconds)->toBeLessThan(3.0);
});

it('reaps the child when a streaming consumer throws with input pending', function (): void {
    $marker = tempnam(sys_get_temp_dir(), 'runwire-output-pid-');
    \PHPUnit\Framework\Assert::assertIsString($marker);
    try {
        $command = Command::executable(PHP_BINARY, ['-r', 'file_put_contents($argv[1],(string)getmypid());echo "ready";flush();usleep(4000000);', $marker])
            ->stdin(str_repeat('i', 524_288))->output(IoMode::STREAM, IoMode::CAPTURE)->terminationGrace(0.01);
        $runner = processRunner();
        expect(fn () => $runner->run($command, static function (string $chunk): void {
            throw new LogicException('Streaming observer failed: ' . $chunk);
        }))->toThrow(LogicException::class, 'Streaming observer failed: ready');
        $pid = (int) file_get_contents($marker);
        expect($pid)->toBeGreaterThan(1);
        if (function_exists('posix_kill')) {
            expect(posix_kill($pid, 0))->toBeFalse();
        }
        expect($runner->run(Command::executable(PHP_BINARY, ['-r', 'echo "next";']))->stdout)->toBe('next');
    } finally {
        unlink($marker);
    }
});

it('reaps the interactive child when a lifecycle callback throws', function (): void {
    $marker = tempnam(sys_get_temp_dir(), 'runwire-interactive-pid-');
    \PHPUnit\Framework\Assert::assertIsString($marker);
    try {
        $command = Command::executable(PHP_BINARY, ['-r', 'file_put_contents($argv[1],(string)getmypid());usleep(4000000);', $marker])->interactive();
        $runner = processRunner(['allowInheritedInput' => true]);
        $control = new ProcessControl(
            heartbeat: static function () use ($marker): bool {
                if ((int) file_get_contents($marker) > 1) {
                    throw new LogicException('Interactive lease failed.');
                }

                return true;
            },
            heartbeatIntervalSeconds: 0.025,
        );
        expect(fn () => $runner->run($command, control: $control))->toThrow(LogicException::class, 'Interactive lease failed.');
        $pid = (int) file_get_contents($marker);
        expect($pid)->toBeGreaterThan(1);
        if (function_exists('posix_kill')) {
            expect(posix_kill($pid, 0))->toBeFalse();
        }
    } finally {
        unlink($marker);
    }
});

it('rejects process input beyond its remaining byte allowance before accounting', function (): void {
    $source = new \Infocyph\Runwire\Process\Internal\InputSource('abcde', 4);
    expect($source->pull(3))->toBe('abc');
    expect(fn() => $source->pull(2))->toThrow(\Infocyph\Runwire\Exception\ProcessException::class, 'byte limit');
});

it('cooperatively drains a native subprocess while sibling coroutine work advances', function (): void {
    $runtime = new \Infocyph\Runwire\Coroutine\CoroutineRuntime();
    $runner = processRunner();
    $result = $runtime->run(static function (\Infocyph\Runwire\Coroutine\CoroutineScope $scope) use ($runner): array {
        $progress = false;
        $task = $scope->spawn(static function () use ($scope, &$progress): void {
            $scope->sleep(0.01);
            $progress = true;
        });
        $command = Command::executable(PHP_BINARY, ['-r', 'usleep(100000);echo stream_get_contents(STDIN);fwrite(STDERR,"err");'])
            ->stdin('cooperative');
        $result = $runner->runInScope($scope, $command);
        $advancedBeforeExit = $progress;
        $task->await();

        return [$result, $advancedBeforeExit];
    });
    expect($result[0]->successful())->toBeTrue()
        ->and($result[0]->stdout)->toBe('cooperative')
        ->and($result[0]->stderr)->toBe('err')
        ->and($result[1])->toBeTrue();
});

it('preserves existing process cancellation and rejects signal ownership before cooperative spawn', function (): void {
    $runtime = new \Infocyph\Runwire\Coroutine\CoroutineRuntime();
    $runner = processRunner();
    $runtime->run(static function (\Infocyph\Runwire\Coroutine\CoroutineScope $scope) use ($runner): void {
        $cancelled = false;
        $scope->spawn(static function () use ($scope, &$cancelled): void {
            $scope->sleep(0.02);
            $cancelled = true;
        });
        $command = Command::executable(PHP_BINARY, ['-r', 'usleep(1000000);'])->terminationGrace(0.05);
        $result = $runner->runInScope($scope, $command, control: new ProcessControl(
            cancelled: static function () use (&$cancelled): bool { return $cancelled; },
        ));
        expect($result->terminationReason)->toBe(TerminationReason::CANCELLED)
            ->and(fn () => $runner->runInScope($scope, $command, control: new ProcessControl(handleSignals: true)))
            ->toThrow(ProcessStartException::class);
    });
});

it('runs independent loop-owned native processes with terminal notification and no watchers left', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runner = processRunner();
    $first = $runner->startAsync($loop, Command::executable(PHP_BINARY, ['-r', 'usleep(30000);echo stream_get_contents(STDIN);'])->stdin('first'));
    $second = $runner->startAsync($loop, Command::executable(PHP_BINARY, ['-r', 'fwrite(STDERR,"second");exit(7);']));
    $notifications = 0;
    $first->onComplete(static function (\Infocyph\Runwire\Process\AsyncProcess $handle) use (&$notifications): void {
        expect($handle->result()->stdout)->toBe('first');
        ++$notifications;
    });
    expect($first->isComplete())->toBeFalse()
        ->and(fn () => $first->result())->toThrow(LogicException::class);
    $loop->run();
    expect($first->result()->successful())->toBeTrue()
        ->and($second->result()->stderr)->toBe('second')
        ->and($second->result()->exitCode)->toBe(7)
        ->and($notifications)->toBe(1)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('cancels an independent process on the loop and preserves its terminal result', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $handle = processRunner()->startAsync($loop, Command::executable(PHP_BINARY, ['-r', 'usleep(1000000);'])->terminationGrace(0.05));
    $loop->delay(0.02, $handle->cancel(...));
    $loop->run();
    expect($handle->isComplete())->toBeTrue()
        ->and($handle->result()->terminationReason)->toBe(TerminationReason::CANCELLED)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('preserves prelaunch cancellation and explicitly abandons a loop-owned process without waiting', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runner = processRunner();
    $command = Command::executable(PHP_BINARY, ['-r', 'usleep(1000000);']);
    $cancelled = $runner->startAsync($loop, $command, control: new ProcessControl(cancelled: static fn (): bool => true));
    expect($cancelled->isComplete())->toBeTrue()
        ->and($cancelled->result()->terminationReason)->toBe(TerminationReason::CANCELLED);
    $handle = $runner->startAsync($loop, $command);
    $handle->close();
    expect($handle->isComplete())->toBeTrue()
        ->and(fn () => $handle->result())->toThrow(\Infocyph\Runwire\Exception\ProcessException::class);
    $loop->run();
    expect(ProcessHandle::detachedCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('reaps a failed asynchronous invocation before publishing its original callback error', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runner = processRunner();
    $pid = 0;
    $command = Command::executable(PHP_BINARY, ['-r', 'echo getmypid();flush();usleep(2000000);'])
        ->output(IoMode::STREAM, IoMode::CAPTURE);
    $handle = $runner->startAsync($loop, $command, static function (string $chunk) use (&$pid): void {
        $pid = (int) $chunk;
        throw new LogicException('stream consumer failed');
    });
    $notifications = 0;
    $handle->onComplete(static function (\Infocyph\Runwire\Process\AsyncProcess $completed) use (&$notifications, &$pid): void {
        expect($pid)->toBeGreaterThan(1)
            ->and(posix_kill($pid, 0))->toBeFalse()
            ->and(fn () => $completed->result())->toThrow(LogicException::class, 'stream consumer failed');
        ++$notifications;
    });
    $loop->run();
    expect($notifications)->toBe(1)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
});

it('reaps a coroutine-owned process after task cancellation and preserves the cancellation failure', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new \Infocyph\Runwire\Coroutine\CoroutineRuntime($loop);
    $runner = processRunner();
    $pid = 0;
    $runtime->run(static function (\Infocyph\Runwire\Coroutine\CoroutineScope $scope) use ($runner, &$pid): void {
        $command = Command::executable(PHP_BINARY, ['-r', 'echo getmypid();flush();usleep(2000000);'])
            ->output(IoMode::STREAM, IoMode::CAPTURE);
        $task = $scope->spawn(static function () use ($scope, $runner, $command, &$pid): ProcessResult {
            return $runner->runInScope($scope, $command, static function (string $chunk) use (&$pid): void {
                $pid = (int) $chunk;
            });
        });
        $deadline = hrtime(true) + 1_000_000_000;
        while ($pid < 2 && hrtime(true) < $deadline) {
            $scope->sleep(0.005);
        }
        expect($pid)->toBeGreaterThan(1);
        $task->cancel();
        expect(fn () => $task->await())->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
            ->and(posix_kill($pid, 0))->toBeFalse();
    });
    expect($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
});

it('preserves distinct signal termination and numeric exit status across native process drivers', function (): void {
    $runner = processRunner();
    $normal = Command::executable(PHP_BINARY, ['-r', 'exit(143);']);
    $signal = Command::executable(PHP_BINARY, ['-r', 'posix_kill(getmypid(), SIGTERM);']);
    $sync = $runner->run($signal);
    expect($sync->exitCode)->toBeNull()
        ->and($sync->terminationSignal)->toBe(SIGTERM)
        ->and($runner->run($normal)->exitCode)->toBe(143)
        ->and($runner->run($normal)->terminationSignal)->toBeNull();
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $signalled = $runner->startAsync($loop, $signal);
    $exited = $runner->startAsync($loop, $normal);
    $loop->run();
    expect($signalled->result()->exitCode)->toBeNull()
        ->and($signalled->result()->terminationSignal)->toBe(SIGTERM)
        ->and($exited->result()->exitCode)->toBe(143)
        ->and($exited->result()->terminationSignal)->toBeNull();
});

it('retains first terminal status across repeated owned termination observations', function (): void {
    $process = proc_open([PHP_BINARY, '-r', 'exit(37);'], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ], $pipes);
    \PHPUnit\Framework\Assert::assertIsResource($process);
    $handle = new ProcessHandle($process);
    try {
        $handle->awaitStopped(1.0);
        expect($handle->stopped())->toBeTrue();
        $status = $handle->status();
        expect($status['exitcode'])->toBe(37)
            ->and($handle->terminateGracefully())->toBeTrue()
            ->and($handle->abort())->toBeTrue()
            ->and($handle->status())->toBe($status);
    } finally {
        $handle->close(wait: false);
    }
});

it('awaits an independent process in its owning coroutine loop without replacing its completion observer', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new \Infocyph\Runwire\Coroutine\CoroutineRuntime($loop);
    $handle = processRunner()->startAsync($loop, Command::executable(PHP_BINARY, ['-r', 'usleep(20000);echo "awaited";']));
    $notifications = 0;
    $handle->onComplete(static function () use (&$notifications): void { ++$notifications; });
    $result = $runtime->run(static fn (\Infocyph\Runwire\Coroutine\CoroutineScope $scope): ProcessResult => $handle->await($scope));
    expect($result->stdout)->toBe('awaited')
        ->and($notifications)->toBe(1)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('detaches a cancelled process waiter without cancelling independent ownership', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new \Infocyph\Runwire\Coroutine\CoroutineRuntime($loop);
    $handle = processRunner()->startAsync($loop, Command::executable(PHP_BINARY, ['-r', 'usleep(200000);echo "still running";']));
    $result = $runtime->run(static function (\Infocyph\Runwire\Coroutine\CoroutineScope $scope) use ($handle): ProcessResult {
        $waiter = $scope->spawn(static fn (): ProcessResult => $handle->await($scope));
        $scope->sleep(0.01);
        $waiter->cancel();
        expect(fn () => $waiter->await())->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        expect($handle->isComplete())->toBeFalse();

        return $handle->await($scope);
    });
    expect($result->successful())->toBeTrue()->and($result->stdout)->toBe('still running');
});

it('counts pending launch reservations and live async handles against one native admission ceiling', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runner = processRunner();
    $command = Command::executable(PHP_BINARY, ['-r', 'usleep(1000000);']);
    $reserved = 0;
    $handle = null;
    try {
        for ($index = 0; $index < 63; ++$index) {
            ProcessHandle::reserveSpawn();
            ++$reserved;
        }
        $handle = $runner->startAsync($loop, $command);
        expect(fn () => $runner->startAsync($loop, $command))->toThrow(ProcessStartException::class, 'ownership limit');
        ProcessHandle::releaseSpawnReservation();
        --$reserved;
        $replacement = $runner->startAsync($loop, Command::executable(PHP_BINARY, ['-r', 'echo "admitted";']));
        $handle->cancel();
        $loop->run();
        expect($handle->result()->terminationReason)->toBe(TerminationReason::CANCELLED)
            ->and($replacement->result()->stdout)->toBe('admitted');
    } finally {
        $handle?->close();
        while ($reserved > 0) {
            ProcessHandle::releaseSpawnReservation();
            --$reserved;
        }
    }
});

it('retains heartbeat and idle timeout semantics with the same control policy in native async drivers', function (bool $independent): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runner = processRunner();
    $runtime = new \Infocyph\Runwire\Coroutine\CoroutineRuntime($loop);
    $command = Command::executable(PHP_BINARY, ['-r', 'usleep(300000);'])->terminationGrace(0.05);
    $renewals = 0;
    $control = new ProcessControl(
        heartbeat: static function () use (&$renewals): bool { ++$renewals; return true; },
        heartbeatIntervalSeconds: 0.01,
        idleTimeoutSeconds: 0.08,
    );
    if ($independent) {
        $handle = $runner->startAsync($loop, $command, control: $control);
        $loop->run();
        $result = $handle->result();
    } else {
        $result = $runtime->run(static fn (\Infocyph\Runwire\Coroutine\CoroutineScope $scope): ProcessResult => $runner->runInScope($scope, $command, control: $control));
    }
    expect($result->terminationReason)->toBe(TerminationReason::IDLE_TIMEOUT)
        ->and($renewals)->toBeGreaterThanOrEqual(1)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([false, true]);

it('coalesces detached process retirement retries on one loop without a later spawn', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runner = processRunner();
    $command = Command::executable(PHP_BINARY, ['-r', 'usleep(1000000);']);
    $first = $runner->startAsync($loop, $command);
    $second = $runner->startAsync($loop, $command);
    try {
        $first->close();
        $second->close();
        expect($loop->diagnostics()->timersActive)->toBeLessThanOrEqual(1);
        $loop->run();
        expect(ProcessHandle::detachedCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $first->close();
        $second->close();
        ProcessHandle::reapDetached();
    }
});

it('retains and reaps asynchronously acquired children if post-spawn initialization fails', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runner = processRunner(['maxTimeoutSeconds' => 1.0e12]);
    $command = Command::executable(PHP_BINARY, ['-r', 'usleep(1000000);'])->timeout(1.0e12);
    expect(fn () => $runner->startAsync($loop, $command))->toThrow(OverflowException::class);
    $loop->run();
    expect(ProcessHandle::detachedCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
    $runtime = new \Infocyph\Runwire\Coroutine\CoroutineRuntime($loop);
    $runtime->run(static function (\Infocyph\Runwire\Coroutine\CoroutineScope $scope) use ($runner, $command): void {
        expect(fn () => $runner->runInScope($scope, $command))->toThrow(OverflowException::class);
    });
    expect(ProcessHandle::detachedCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('enforces the independent handle owning loop before and after completion', function (): void {
    $owner = new \Infocyph\Runwire\Loop\SelectLoop();
    $foreign = new \Infocyph\Runwire\Coroutine\CoroutineRuntime(new \Infocyph\Runwire\Loop\SelectLoop());
    $handle = processRunner()->startAsync($owner, Command::executable(PHP_BINARY, ['-r', 'echo "owned";']));
    try {
        $foreign->run(static function (\Infocyph\Runwire\Coroutine\CoroutineScope $scope) use ($handle): void {
            expect(fn() => $handle->await($scope))->toThrow(LogicException::class, 'owning loop');
        });
        $owner->run();
        $foreign->run(static function (\Infocyph\Runwire\Coroutine\CoroutineScope $scope) use ($handle): void {
            expect(fn() => $handle->await($scope))->toThrow(LogicException::class, 'owning loop');
        });
        expect($handle->result()->stdout)->toBe('owned');
    } finally {
        $handle->close();
    }
});

it('preserves binary full-duplex streaming and independent byte ceilings across both async drivers', function (bool $independent): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runtime = new \Infocyph\Runwire\Coroutine\CoroutineRuntime($loop);
    $runner = processRunner();
    $input = str_repeat("abc\0def", 32_768);
    $source = fopen('php://temp', 'w+b');
    \PHPUnit\Framework\Assert::assertIsResource($source);
    fwrite($source, $input);
    rewind($source);
    $script = <<<'PHP'
fwrite(STDERR, str_repeat('e', 131072));
while (!feof(STDIN)) {
    $chunk = fread(STDIN, 4096);
    if ($chunk === false) { exit(2); }
    echo $chunk;
}
PHP;
    $command = Command::executable(PHP_BINARY, ['-r', $script])->stdin($source)
        ->output(IoMode::CAPTURE_AND_STREAM, IoMode::CAPTURE)->timeout(5.0)
        ->maxOutputBytes(400_000);
    $received = '';
    $consumer = static function (string $chunk) use (&$received): void {
        $received .= $chunk;
    };
    $control = new ProcessControl(streamLimitBytes: 250_000);

    try {
        if ($independent) {
            $handle = $runner->startAsync($loop, $command, $consumer, control: $control);
            $loop->run();
            $result = $handle->result();
        } else {
            $result = $runtime->run(static fn(\Infocyph\Runwire\Coroutine\CoroutineScope $scope): ProcessResult => $runner->runInScope($scope, $command, $consumer, control: $control));
        }
        expect($result->successful())->toBeTrue()
            ->and($result->stdout)->toBe($input)
            ->and($result->stderr)->toBe(str_repeat('e', 131_072))
            ->and($received)->toBe($input)
            ->and($loop->diagnostics()->readWatchers)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        fclose($source);
    }
})->with([false, true]);

it('observes native runner ownership and portable live process counters without changing execution', function (): void {
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $runner = processRunner();
    $before = $runner->ownershipSnapshot();
    $command = Command::executable(PHP_BINARY, ['-r', 'echo stream_get_contents(STDIN);'])->stdin('accounted');
    $handle = $runner->startAsync($loop, $command);
    try {
        expect($runner->ownershipSnapshot()['active'])->toBe($before['active'] + 1);
        $sample = $handle->sampleResources();
        \PHPUnit\Framework\Assert::assertNotNull($sample);
        expect($sample['inputProducedBytes'])->toBe(0)
            ->and($sample['openPipes'])->toBe(3);
        $loop->run();
        expect($handle->result()->stdoutBytes)->toBe(9)
            ->and($handle->sampleResources())->toBeNull()
            ->and($runner->ownershipSnapshot())->toBe($before);
    } finally {
        $handle->close();
    }
});
