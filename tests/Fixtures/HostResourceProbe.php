<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Fixtures;

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialEndpoint;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\IdleConnectionPool;
use Infocyph\Runwire\Network\PoolIsolationKey;
use RuntimeException;
use stdClass;
use WeakReference;

/** Shared real persistent-host resource qualification; not production instrumentation. */
final class HostResourceProbe
{
    private int $completed = 0;

    /** @var WeakReference<stdClass>|null */
    private ?WeakReference $previous = null;

    private int $sequence = 0;

    /** @throws \Throwable */
    public function handle(HttpRequest $request, ResponseWriterInterface $writer): bool
    {
        if (!str_ends_with($request->target, '?case=resource-churn')) {
            return false;
        }

        gc_collect_cycles();
        $fresh = $this->previous?->get() === null
            && !$request->context->hasAttribute('resource-probe')
            && !$request->context->cancelled();
        $marker = new stdClass();
        $request->context->setAttribute('resource-probe', $marker);
        $this->previous = WeakReference::create($marker);
        $request->context->observeCompletion(function (): void {
            ++$this->completed;
        });
        $sequence = ++$this->sequence;
        $file = self::fileRoundtrip();
        $socket = self::poolRoundtrip($sequence);
        $descriptors = glob('/proc/self/fd/*');
        $payload = json_encode([
            'pid' => (int) getmypid(),
            'sequence' => $sequence,
            'completed' => $this->completed,
            'request_id' => $request->context->requestId,
            'fresh' => $fresh,
            'file' => $file,
            'pool' => $socket,
            'memory_bytes' => memory_get_usage(true),
            'fd_count' => $descriptors === false ? 0 : count($descriptors),
        ], JSON_THROW_ON_ERROR);
        $writer->start(200, Headers::fromArray([
            'content-type' => 'application/json',
            'content-length' => (string) strlen($payload),
        ]));
        $writer->end($payload);

        return true;
    }

    /** @throws \RuntimeException */
    private static function fileRoundtrip(): bool
    {
        $file = tmpfile();
        if (!is_resource($file)) {
            throw new RuntimeException('Unable to create a request-owned temporary file.');
        }
        try {
            $ok = fwrite($file, 'probe') === 5
                && fflush($file)
                && fseek($file, 0) === 0
                && fread($file, 5) === 'probe';
        } finally {
            $closed = fclose($file);
        }

        return $ok && $closed;
    }

    /** @throws \Throwable */
    private static function poolRoundtrip(int $sequence): bool
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if (!is_array($pair) || count($pair) !== 2) {
            throw new RuntimeException('Unable to create request-owned socket pair.');
        }
        [$socket, $peer] = $pair;
        $loop = new SelectLoop();
        $connection = null;
        $pool = null;

        try {
            $connection = new Connection($loop, $socket);
            $pool = new IdleConnectionPool($loop, maxIdle: 1, idleTtlSeconds: 1.0);
            $key = new PoolIsolationKey(DialEndpoint::parse('unix:///tmp/runwire-host-churn.sock'), 'request-' . $sequence);
            $ok = $pool->store($key, $connection)
                && $pool->take($key) === $connection
                && $pool->store($key, $connection);
        } finally {
            $pool?->close();
            if ($connection === null) {
                fclose($socket);
            } else {
                $connection->abort();
            }
            fclose($peer);
        }

        $diagnostics = $loop->diagnostics();

        return $ok && $connection->state() === ConnectionState::CLOSED
            && $diagnostics->readWatchers === 0
            && $diagnostics->writeWatchers === 0
            && $diagnostics->timersActive === 0
            && $diagnostics->deferredBacklog === 0;
    }
}
