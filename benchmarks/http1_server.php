<?php

declare(strict_types=1);

require_once __DIR__ . '/http1_bench_workload.php';

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Server;

require dirname(__DIR__) . '/vendor/autoload.php';

// Diagnostic helpers are only needed in opt-in soak mode. A clean Composer
// consumer can execute this standalone server fixture without copying them.
if (getenv('RUNWIRE_SOAK_DIAGNOSTICS') === '1') {
    require_once __DIR__ . '/soak_runtime_telemetry.php';
}

if (!isset($argc, $argv)) {
    throw new \RuntimeException('CLI arguments are unavailable.');
}
if ($argc !== 2 || !isset($argv[1])) {
    throw new InvalidArgumentException('Usage: php http1_server.php <port>');
}

$port = (int) $argv[1];
if ($port < 1 || $port > 65_535) {
    throw new InvalidArgumentException('Benchmark port must be between 1 and 65535.');
}

$benchmarkBody = http1BenchResponseBody();

$server = Server::http(
    '127.0.0.1:' . $port,
    static function (HttpRequest $request, ResponseWriterInterface $writer) use ($benchmarkBody): void {
        if ($request->method === 'GET'
            && $request->target === '/__runwire_soak_diagnostics'
            && getenv('RUNWIRE_SOAK_DIAGNOSTICS') === '1') {
            $payload = json_encode(soakRuntimeSnapshot(), JSON_THROW_ON_ERROR);
            $writer->start(200, Headers::fromArray([
                'content-type' => 'application/json',
                'content-length' => (string) strlen($payload),
            ]));
            $writer->end($payload);

            return;
        }

        $valid = $request->method === 'GET' && str_starts_with($request->target, '/benchmark');
        $body = $valid ? $benchmarkBody : 'bad';
        $writer->start(
            $valid ? 200 : 400,
            Headers::fromArray([
                'content-type' => 'text/plain',
                'content-length' => (string) strlen($body),
            ]),
        );
        $writer->end($body);
    },
    'benchmark',
)->withWorkers(http1BenchWorkerCount());

Runtime::create(new RuntimeOptions(driver: RuntimeDriver::NATIVE))
    ->listen($server)
    ->run();
