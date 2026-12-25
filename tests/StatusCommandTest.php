<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Control\Internal\StatusCommand;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

it('reports health with the Composer status binary and bounds watch samples', function (): void {
    withStatusSocket(static function (string $path, mixed $listener): void {
        $process = statusCommand($path, '--json', '--watch=2');
        $process->start();

        try {
            foreach ([true, false] as $ready) {
                $status = [
                    'runtime_id' => 'instance-id',
                    'health' => ['live' => true, 'ready' => $ready, 'healthy' => true, 'draining' => false],
                    'workers' => [],
                ];
                $reply = ['version' => 1, 'ok' => true, 'runtime_id' => 'instance-id', 'data' => ['status' => $status]];
                withStatusRequest($listener, static function ($client) use ($reply): void {
                    fwrite($client, json_encode($reply, JSON_THROW_ON_ERROR) . "\n");
                });
            }

            expect($process->wait())->toBe(1)
                ->and($process->getErrorOutput())->toBe('');
            $lines = explode("\n", trim($process->getOutput()));
            expect($lines)->toHaveCount(2)
                ->and($lines[0])->toContain('"ready":true')
                ->and($lines[1])->toContain('"ready":false');
        } finally {
            $process->stop(0);
        }
    });
});

it('fails on an invalid or stalled control reply without printing a snapshot', function (?string $reply, string $error): void {
    withStatusSocket(static function (string $path, mixed $listener) use ($reply, $error): void {
        $process = statusCommand($path, '--json');
        $process->start();

        try {
            withStatusRequest($listener, static function ($client) use ($process, $reply, $error): void {
                // A partial line keeps the connection active but never forms a reply.
                fwrite($client, $reply ?? '{"version":1');

                expect($process->wait())->toBe(2)
                    ->and($process->getOutput())->toBe('')
                    ->and($process->getErrorOutput())->toContain($error);
            });
        } finally {
            $process->stop(0);
        }
    });
})->with([
    'malformed JSON' => ["not json\n", 'invalid JSON'],
    'unsupported version' => ["{\"version\":2,\"ok\":true}\n", 'successful status response'],
    'stalled response' => [null, 'timed out'],
]);

it('rejects nonlocal endpoints and reports a stale control socket as unavailable', function (): void {
    $invalid = statusCommand('tcp://127.0.0.1:9000');
    expect($invalid->run())->toBe(2)
        ->and($invalid->getErrorOutput())->toContain('absolute Unix path');

    [$path, $listener] = statusSocket();
    fclose($listener);

    try {
        $unavailable = statusCommand($path);
        expect($unavailable->run())->toBe(2)
            ->and($unavailable->getErrorOutput())->toContain('Cannot connect to the control socket');
    } finally {
        unlink($path);
    }
});

it('rejects a watch outside the supported sample range', function (): void {
    $output = fopen('php://memory', 'w+');
    $errors = fopen('php://memory', 'w+');
    Assert::assertIsResource($output);
    Assert::assertIsResource($errors);

    try {
        expect(StatusCommand::run(['status', '--watch=3601'], $output, $errors))->toBe(2);
        rewind($errors);
        expect(stream_get_contents($errors))->toContain('Watch samples must be between 1 and 3600.');
    } finally {
        fclose($output);
        fclose($errors);
    }
});

/** @param callable(string, resource): void $test */
function withStatusSocket(callable $test): void
{
    [$path, $listener] = statusSocket();

    try {
        $test($path, $listener);
    } finally {
        fclose($listener);
        unlink($path);
    }
}

/**
 * @param resource $listener
 * @param callable(resource): void $test
 */
function withStatusRequest(mixed $listener, callable $test): void
{
    $client = stream_socket_accept($listener, 3);
    Assert::assertIsResource($client);

    try {
        stream_set_timeout($client, 3);
        expect(fgets($client))->toBe("{\"version\":1,\"action\":\"status\"}\n");
        $test($client);
    } finally {
        fclose($client);
    }
}

/** @throws \Symfony\Component\Process\Exception\LogicException */
function statusCommand(string $path, string ...$options): Process
{
    return new Process([PHP_BINARY, dirname(__DIR__) . '/bin/runwire', 'status', '--socket', $path, ...$options], timeout: 8);
}

/** @return array{string, resource} */
function statusSocket(): array
{
    $path = sys_get_temp_dir() . '/rw-status-' . bin2hex(random_bytes(6)) . '.sock';
    $listener = stream_socket_server('unix://' . $path);
    Assert::assertIsResource($listener);

    return [$path, $listener];
}
