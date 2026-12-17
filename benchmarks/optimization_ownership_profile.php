<?php

declare(strict_types=1);

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\CachedDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\RequestContext;

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/r0_host_profile.php';

/** @throws Throwable */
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
        $elapsed = hrtime(true) - $start;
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

/** @throws Throwable */
function profileRequests(): array
{
    $requests = [];
    $heap = memory_get_usage(false);
    $start = hrtime(true);
    for ($i = 0; $i < 512; ++$i) {
        $requests[] = RequestContext::standalone();
    }
    $held = memory_get_usage(false) - $heap;
    $elapsed = hrtime(true) - $start;
    foreach ($requests as $request) {
        $request->complete();
        if (!$request->completed()) {
            throw new RuntimeException('Incomplete request context.');
        }
    }

    return ['count' => 512, 'held_heap_bytes' => $held, 'elapsed_ns' => $elapsed];
}

/** @throws Throwable */
function profileDns(): array
{
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $resolver = new CachedDnsResolver($loop, new AsyncDnsResolver($executor), ttl: 30.0);
    $complete = 0;
    $failure = null;
    $callback = static function (array $addresses, ?Throwable $error) use ($loop, &$complete, &$failure): void {
        if ($error !== null || !in_array('127.0.0.1', $addresses, true)) {
            $failure = $error ?? new RuntimeException('Wrong localhost DNS answer.');
        }
        if (++$complete === 32) {
            $loop->stop();
        }
    };
    $times = [];
    $watchdog = $loop->delay(10.0, $loop->stop(...));
    try {
        foreach (['cold', 'warm'] as $mode) {
            $complete = 0;
            $start = hrtime(true);
            for ($i = 0; $i < 32; ++$i) {
                $resolver->resolve('localhost', $callback);
            }
            if ($complete < 32) {
                $loop->run();
            }
            $times[$mode] = hrtime(true) - $start;
            if ($complete !== 32 || $failure !== null) {
                throw $failure ?? new RuntimeException('DNS profile did not complete.');
            }
        }
        $submitted = $executor->diagnostics()['submitted'];
        if ($submitted !== 1 || $resolver->diagnostics()['waiters'] !== 0) {
            throw new RuntimeException('Coalescing or DNS cache failed its real executor submission invariant.');
        }
    } finally {
        $loop->cancel($watchdog);
        $resolver->close();
        $executor->close();
    }
    $diagnostics = $loop->diagnostics();
    if ($diagnostics->readWatchers !== 0 || $diagnostics->writeWatchers !== 0 || $diagnostics->timersActive !== 0) {
        throw new RuntimeException('DNS profile leaked reactor resources.');
    }

    return ['callers' => 64, 'executor_submitted' => $submitted, 'cold_ns' => $times['cold'], 'warm_ns' => $times['warm']];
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
    $result = runwireR0HostProfile(5000, 1000);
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
