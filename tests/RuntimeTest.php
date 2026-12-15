<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/ProcessFixture.php';

use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Server;

it('rejects duplicate server names before runtime start', function (): void {
    $runtime = Runtime::create(new RuntimeOptions(RuntimeDriver::NATIVE));
    $server = Server::http('127.0.0.1:1', static function (): void {});
    $runtime->listen($server);

    expect(fn () => $runtime->listen($server))->toThrow(LogicException::class);
});

it('serves through a prefork native worker and shuts down cleanly', function (): void {
    $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    \PHPUnit\Framework\Assert::assertIsResource($probe);
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    \PHPUnit\Framework\Assert::assertIsString($address);

    $runtimePid = pcntl_fork();
    expect($runtimePid)->toBeGreaterThanOrEqual(0);
    if ($runtimePid === 0) {
        $server = Server::httpFactory($address, static function (): callable {
            return static function (HttpRequest $request, ResponseWriterInterface $writer): void {
                $request->body->onEnd(static function () use ($writer): void {
                    $writer->end('runwire-native-ok');
                });
            };
        })->withWorkers(1);

        Runtime::create(new RuntimeOptions(RuntimeDriver::NATIVE))->listen($server)->run();
        exit(0);
    }

    $client = false;
    try {
        set_error_handler(static fn (int $severity, string $message): bool => $severity === E_WARNING
            && str_starts_with($message, 'stream_socket_client(): Unable to connect'));

        try {
            for ($attempt = 0; $attempt < 100; ++$attempt) {
                $client = stream_socket_client('tcp://' . $address, $errno, $error, 0.05);
                if (is_resource($client)) {
                    break;
                }
                usleep(20_000);
            }
        } finally {
            restore_error_handler();
        }

        \PHPUnit\Framework\Assert::assertIsResource($client);

        fwrite($client, "GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");
        stream_set_timeout($client, 2);
        $response = '';
        while (!feof($client) && !str_contains($response, 'runwire-native-ok')) {
            $chunk = fread($client, 8_192);
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $response .= $chunk;
        }
        expect($response)->toContain('HTTP/1.1 200')->toContain('runwire-native-ok');
    } finally {
        if (is_resource($client)) {
            fclose($client);
        }
        posix_kill($runtimePid, SIGTERM);
    }

    $status = 0;
    $reaped = 0;
    // Preserve genuine graceful-exit assertions but allow a loaded CI
    // runner time to schedule/reap the supervisor process before killing it.
    $deadline = microtime(true) + 12.0;
    while (microtime(true) < $deadline) {
        $reaped = pcntl_waitpid($runtimePid, $status, WNOHANG);
        $status = \Infocyph\Runwire\Tests\Support\waitStatus($status);
        if ($reaped === $runtimePid) {
            break;
        }
        usleep(20_000);
    }
    if ($reaped !== $runtimePid) {
        posix_kill($runtimePid, SIGKILL);
        pcntl_waitpid($runtimePid, $status);
        $status = \Infocyph\Runwire\Tests\Support\waitStatus($status);
    }

    expect($reaped)->toBe($runtimePid)
        ->and(pcntl_wifexited($status))->toBeTrue()
        ->and(pcntl_wexitstatus($status))->toBe(0);
});

it('rolls back every earlier native listener when a later topology bind fails', function (): void {
    $occupied = \Infocyph\Runwire\Network\TcpListener::bind('127.0.0.1:0');
    $path = sys_get_temp_dir() . '/runwire-bind-rollback-' . bin2hex(random_bytes(6)) . '.sock';
    $runtime = Runtime::create(new RuntimeOptions(driver: RuntimeDriver::NATIVE));
    $runtime->listen(\Infocyph\Runwire\StreamServer::unix(
        $path,
        static fn(): \Infocyph\Runwire\Protocol\LineCodec => new \Infocyph\Runwire\Protocol\LineCodec(),
        static function (): void {},
    ));
    $runtime->listen(Server::http($occupied->address(), static function (): void {}));
    try {
        expect($runtime->run(...))->toThrow(\Infocyph\Runwire\Exception\ListenerException::class);
        clearstatcache(true, $path);
        expect(file_exists($path))->toBeFalse();
    } finally {
        $occupied->close();
        if (file_exists($path)) {
            unlink($path);
        }
    }
});
