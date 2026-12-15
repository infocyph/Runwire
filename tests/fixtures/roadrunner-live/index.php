<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialEndpoint;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\IdleConnectionPool;
use Infocyph\Runwire\Network\PoolIsolationKey;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Tests\Fixtures\HostDisconnectProbe;
use Infocyph\Runwire\Tests\Fixtures\HostResourceProbe;
use RuntimeException;
use Throwable;

function roadRunnerFixtureFdCount(): int
{
    $descriptors = glob('/proc/self/fd/*');

    return $descriptors === false ? 0 : count($descriptors);
}

$workerPid = getmypid();
if ($workerPid === false) {
    throw new RuntimeException('Unable to identify the RoadRunner worker.');
}
$diagnosticPath = sys_get_temp_dir() . '/runwire-road-runner-worker-error.log';
file_put_contents($diagnosticPath, sprintf(
    "BOOT pid=%d RR_MODE=%s RR_RELAY=%s%s",
    $workerPid,
    (string) getenv('RR_MODE'),
    (string) getenv('RR_RELAY'),
    PHP_EOL,
), FILE_APPEND);

try {
    require dirname(__DIR__, 3) . '/vendor/autoload.php';
    $disconnectProbe = new HostDisconnectProbe(false);
    $resourceProbe = new HostResourceProbe();

    $sequence = 0;
    $previousTempPath = null;
    $lastRequestFds = null;
    Runtime::create(new RuntimeOptions(driver: RuntimeDriver::ROADRUNNER))->serve(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$sequence, &$previousTempPath, &$lastRequestFds, $disconnectProbe, $resourceProbe): void {
            if ($disconnectProbe->handle($request, $writer) || $resourceProbe->handle($request, $writer)) {
                return;
            }
            if (str_ends_with($request->target, '?case=header-fidelity')) {
                $writer->start(200, Headers::fromArray([
                    'content-length' => '2',
                    'set-cookie' => ['first=one; Path=/', 'second=two; Path=/'],
                    'x-runwire-repeat' => ['one', 'two'],
                    'x-cookie-observed' => $request->headers->first('cookie') ?? '',
                ]));
                $writer->end('ok');

                return;
            }
            ++$sequence;
            $priorClean = $previousTempPath === null || !file_exists($previousTempPath);
            $beforeFds = roadRunnerFixtureFdCount();
            $priorFdStable = $lastRequestFds === null || $beforeFds <= $lastRequestFds;
            $path = tempnam(sys_get_temp_dir(), 'runwire-rr-scope-');
            if (!is_string($path)) {
                throw new RuntimeException('RoadRunner fixture could not allocate a temporary file.');
            }
            $previousTempPath = $path;
            $file = null;
            $pair = null;
            $pool = null;
            $poolConnection = null;
            $poolSocket = null;
            $poolPeer = null;
            $poolLoop = null;

            try {
                $file = fopen($path, 'c+b');
                if (!is_resource($file)) {
                    throw new RuntimeException('RoadRunner fixture could not open its request file.');
                }
                $fileRoundtrip = fwrite($file, 'rr-file') === 7
                    && fflush($file)
                    && fseek($file, 0) === 0
                    && fread($file, 7) === 'rr-file';
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if (!is_array($pair) || count($pair) !== 2) {
                    throw new RuntimeException('RoadRunner fixture Unix socket-pair is unavailable.');
                }
                $socketRoundtrip = fwrite($pair[0], 'peer') === 4
                    && fread($pair[1], 4) === 'peer';

                // Real socket lease/reborrow in one request only; the next
                // persistent-worker request must have no inherited pool owner.
                $poolPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if (!is_array($poolPair) || count($poolPair) !== 2) {
                    throw new RuntimeException('RoadRunner pooled socket-pair is unavailable.');
                }
                [$poolSocket, $poolPeer] = $poolPair;
                $poolLoop = new SelectLoop();
                $poolConnection = new Connection($poolLoop, $poolSocket);
                $pool = new IdleConnectionPool($poolLoop, maxIdle: 1, idleTtlSeconds: 1.0);
                $poolKey = new PoolIsolationKey(
                    DialEndpoint::parse('unix:///tmp/runwire-rr-scoped-pool.sock'),
                    'request-' . $sequence,
                );
                $poolRoundtrip = $pool->store($poolKey, $poolConnection)
                    && $pool->take($poolKey) === $poolConnection
                    && $pool->store($poolKey, $poolConnection)
                    && $pool->count() === 1;
            } finally {
                $pool?->close();
                $poolClosed = $poolConnection?->state() === ConnectionState::CLOSED;
                $poolConnection?->abort();
                if ($poolConnection === null && $poolSocket !== null) {
                    fclose($poolSocket);
                }
                if ($poolPeer !== null) {
                    fclose($poolPeer);
                }
                $poolWatchersClean = $poolLoop === null || (
                    $poolLoop->diagnostics()->readWatchers === 0
                    && $poolLoop->diagnostics()->writeWatchers === 0
                    && $poolLoop->diagnostics()->timersActive === 0
                );
                if (is_resource($file)) {
                    fclose($file);
                }
                if (is_array($pair)) {
                    $socketClean = fclose($pair[0]);
                    $socketClean = fclose($pair[1]) && $socketClean;
                }
                if (is_file($path)) {
                    unlink($path);
                }
            }
            clearstatcache(true, $path);
            $fileClean = gettype($file) === 'resource (closed)' && !is_file($path);
            $afterFds = roadRunnerFixtureFdCount();
            $fdStable = $afterFds <= $beforeFds;
            $lastRequestFds = $afterFds;

            $data = json_encode([
                'method' => $request->method,
                'target' => $request->target,
                'pid' => posix_getpid(),
                'sequence' => $sequence,
                'prior_file_clean' => $priorClean,
                'fd_before' => $beforeFds,
                'fd_after' => $afterFds,
                'fd_stable' => $fdStable,
                'prior_fd_stable' => $priorFdStable,
                'file_roundtrip' => $fileRoundtrip,
                'file_closed' => $fileClean,
                'socket_roundtrip' => $socketRoundtrip,
                'socket_closed' => $socketClean,
                'pool_roundtrip' => $poolRoundtrip,
                'pool_closed' => $poolClosed,
                'pool_watchers_clean' => $poolWatchersClean,
            ], JSON_THROW_ON_ERROR);
            $writer->start(200, Headers::fromArray([
                'content-type' => 'application/json',
                'content-length' => (string) strlen($data),
            ]));
            $writer->end($data);
        },
    );
} catch (Throwable $exception) {
    $message = sprintf('%s: %s%s', $exception::class, $exception->getMessage(), PHP_EOL);
    file_put_contents($diagnosticPath, $message, FILE_APPEND);
    fwrite(STDERR, $message);

    throw $exception;
}
