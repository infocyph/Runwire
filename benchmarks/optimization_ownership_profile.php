<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Benchmarks;

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\CachedDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\RequestContext;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/r0_host_profile.php';

/**
 * @return array{count:int,held_heap_bytes:int,elapsed_ns:int}
 * @throws Throwable
 */
function profileConnections(): array
{
    $loop = new SelectLoop();
    $connections = [];
    $peers = [];
    $heap = memory_get_usage(false);
    $start = hrtime(true);

    try {
        for ($i = 0; $i < 128; ++$i) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new RuntimeException('Connection profile socket unavailable.');
            }
            [$stream, $peer] = $pair;
            $peers[] = $peer;

            try {
                $connections[] = new Connection($loop, $stream);
            } catch (Throwable $failure) {
                if (is_resource($stream)) {
                    fclose($stream);
                }

                throw $failure;
            }
        }
        $held = memory_get_usage(false) - $heap;
        $elapsed = (int) (hrtime(true) - $start);
    } finally {
        foreach ($connections as $connection) {
            $connection->abort();
        }
        foreach ($peers as $peer) {
            fclose($peer);
        }
    }
    $diagnostics = $loop->diagnostics();
    if ($diagnostics->readWatchers !== 0 || $diagnostics->writeWatchers !== 0 || $diagnostics->timersActive !== 0) {
        throw new RuntimeException('Connection profile leaked reactor resources.');
    }

    return ['count' => 128, 'held_heap_bytes' => $held, 'elapsed_ns' => $elapsed];
}

/**
 * @return array{count:int,held_heap_bytes:int,elapsed_ns:int}
 * @throws Throwable
 */
function profileRequests(): array
{
    $requests = [];
    $heap = memory_get_usage(false);
    $start = hrtime(true);
    for ($i = 0; $i < 512; ++$i) {
        $requests[] = RequestContext::standalone();
    }
    $held = memory_get_usage(false) - $heap;
    $elapsed = (int) (hrtime(true) - $start);
    foreach ($requests as $request) {
        $request->complete();
        if (!$request->completed()) {
            throw new RuntimeException('Incomplete request context.');
        }
    }

    return ['count' => 512, 'held_heap_bytes' => $held, 'elapsed_ns' => $elapsed];
}

/**
 * Mutable completion state belongs to one diagnostic round, not the runtime.
 */
final class DnsProfileCompletion
{
    private int $completed = 0;

    private ?Throwable $failure = null;

    public function __construct(private readonly SelectLoop $loop)
    {}

    public function isComplete(): bool
    {
        return $this->completed === 32;
    }

    /** @param list<string> $addresses */
    public function receive(array $addresses, ?Throwable $error): void
    {
        if ($error !== null || !in_array('127.0.0.1', $addresses, true)) {
            $this->failure = $error ?? new RuntimeException('Wrong localhost DNS answer.');
        }
        if (++$this->completed === 32) {
            $this->loop->stop();
        }
    }

    /** @throws Throwable */
    public function verify(): void
    {
        if (!$this->isComplete() || $this->failure !== null) {
            throw $this->failure ?? new RuntimeException('DNS profile did not complete.');
        }
    }
}

/** @throws Throwable */
function profileDnsRound(SelectLoop $loop, CachedDnsResolver $resolver): int
{
    $completion = new DnsProfileCompletion($loop);
    $watchdog = $loop->delay(10.0, $loop->stop(...));
    $start = hrtime(true);

    try {
        for ($i = 0; $i < 32; ++$i) {
            $resolver->resolve('localhost', $completion->receive(...));
        }
        if (!$completion->isComplete()) {
            $loop->run();
        }
        $completion->verify();

        return (int) (hrtime(true) - $start);
    } finally {
        $loop->cancel($watchdog);
    }
}

/**
 * @return array{callers:int,executor_submitted:int,cold_ns:int,warm_ns:int}
 * @throws Throwable
 */
function profileDns(): array
{
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $resolver = new CachedDnsResolver($loop, new AsyncDnsResolver($executor), ttl: 30.0);

    try {
        $cold = profileDnsRound($loop, $resolver);
        $warm = profileDnsRound($loop, $resolver);
        $submitted = $executor->diagnostics()['submitted'];
        if ($submitted !== 1 || $resolver->diagnostics()['waiters'] !== 0) {
            throw new RuntimeException('Coalescing or DNS cache failed its real executor submission invariant.');
        }
    } finally {
        $resolver->close();
        $executor->close();
    }
    $diagnostics = $loop->diagnostics();
    if ($diagnostics->readWatchers !== 0 || $diagnostics->writeWatchers !== 0 || $diagnostics->timersActive !== 0) {
        throw new RuntimeException('DNS profile leaked reactor resources.');
    }

    return ['callers' => 64, 'executor_submitted' => $submitted, 'cold_ns' => $cold, 'warm_ns' => $warm];
}

$mode = $argv[1] ?? 'allocations';
if ($mode === 'allocations') {
    $result = ['connections' => profileConnections(), 'requests' => profileRequests(), 'dns' => profileDns()];
} elseif ($mode === 'gc-default' || $mode === 'gc-manual') {
    gc_enable();
    gc_collect_cycles();
    if ($mode === 'gc-manual') {
        gc_disable();
    }
    $before = gc_status();
    $result = \runwireR0HostProfile(5000, 1000);
    $after = gc_status();
    $result['gc_before'] = $before;
    $result['gc_after'] = $after;
    $start = hrtime(true);
    $result['explicit_cycles'] = gc_collect_cycles();
    $result['explicit_collection_ns'] = hrtime(true) - $start;
    gc_enable();
} else {
    throw new InvalidArgumentException('Unknown optimization profile mode.');
}
$result['correctness_passed'] = true;
fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
