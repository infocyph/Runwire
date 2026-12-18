<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\HttpSessionManager;
use Infocyph\Runwire\Http\Client\Internal\HttpPoolCapacity;
use Infocyph\Runwire\Http\Client\Internal\HttpPoolPartition;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\TcpListener;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use Throwable;

it('bounds registered HTTP trust partitions across tenants origins and protocol reservations before dialing', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $manager = new HttpSessionManager($loop, $dialer, maxConnections: 6, maxPerTenant: 4, maxPerOrigin: 4);
    $h1 = ProtocolVersion::HTTP_1_1;
    $h2 = ProtocolVersion::HTTP_2;
    $noop = static function (): void {};
    try {
        $manager->register('tenant-A', 'https://example.test', $h1, 1, tlsPolicyIdentity: 'trust-1');
        $manager->register('tenant-A', 'https://example.test:443/', $h2, 2, tlsPolicyIdentity: 'trust-2');
        expect(fn() => $manager->register('tenant-A', 'https://other.test', $h2, 1, tlsPolicyIdentity: 'trust-3'))
            ->toThrow(OverflowException::class)
            ->and(fn() => $manager->register('tenant-B', 'https://EXAMPLE.test', $h2, 1, tlsPolicyIdentity: 'trust-3'))
            ->toThrow(OverflowException::class)
            ->and(fn() => $manager->register('tenant-A', 'https://EXAMPLE.test/', $h1, 1, tlsPolicyIdentity: 'trust-new'))
            ->toThrow(LogicException::class);
        $manager->register('tenant-B', 'https://other.test', $h2, 2, tlsPolicyIdentity: 'trust-3');
        expect(fn() => $manager->register('tenant-C', 'https://third.test', $h2, 1, tlsPolicyIdentity: 'trust-4'))
            ->toThrow(OverflowException::class)
            ->and($manager->diagnostics())->toBe(['routes' => 3, 'reserved_connections' => 6, 'max_connections' => 6, 'closed' => false]);
        $request = new ClientRequest('GET', 'https://example.test/path', protocol: new ClientProtocolPolicy($h2, [$h2]));
        expect(fn() => $manager->send('tenant-B', $request, $noop, $noop, $noop))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $manager->send('tenant-A', new ClientRequest('GET', 'https://example.test/path'), $noop, $noop, $noop))
            ->toThrow(InvalidArgumentException::class)
            ->and($executor->diagnostics()['submitted'])->toBe(0);
        $manager->close();
        expect(fn() => $manager->send('tenant-A', $request, $noop, $noop, $noop))->toThrow(LogicException::class)
            ->and($manager->diagnostics()['closed'])->toBeTrue();
    } finally {
        $manager->close();
        $dialer->close();
        $numeric->close();
        $executor->close();
    }
});

it('revokes failed H2 pool waiter ownership and retries remaining native handles without duplicate completion', function (bool $consumerThrows): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $pool = new \Infocyph\Runwire\Http\Client\PooledHttp2Session($loop, $dialer, 'https://example.test', 'tenant', 'trust', maxWaiting: 2);
    $policy = new ClientProtocolPolicy(ProtocolVersion::HTTP_2, [ProtocolVersion::HTTP_2]);
    $calls = 0;
    $siblingCalls = 0;
    $marker = new \stdClass();
    $reference = \WeakReference::create($marker);
    try {
        $handle = $pool->send(
            new ClientRequest('GET', 'https://example.test/', protocol: $policy),
            static function () use ($marker): void {
                $marker->called = true;
            },
            static function (): void {},
            static function (?Throwable $error) use (&$calls, $consumerThrows): void {
                ++$calls;
                expect($error)->toBeInstanceOf(\RuntimeException::class);
                if ($consumerThrows) {
                    throw new \RuntimeException('Injected consumer failure.');
                }
            },
        );
        $sibling = $pool->send(new ClientRequest('GET', 'https://example.test/', protocol: $policy),
            static function (): void {}, static function (): void {},
            static function (?Throwable $error) use (&$siblingCalls): void {
                expect($error)->toBeInstanceOf(\RuntimeException::class);
                ++$siblingCalls;
            },
        );
        unset($marker);
        $reactor->rejectClearCount = 1;
        expect($pool->close(...))->toThrow(\RuntimeException::class, 'Swoole/OpenSwoole failed to clear an active Runwire timer.')
            ->and($calls)->toBe(1)
            ->and($siblingCalls)->toBe(1)
            ->and($sibling->settled())->toBeTrue()
            ->and($handle->settled())->toBeTrue()
            ->and($pool->diagnostics()['waiting'])->toBe(0)
            ->and($reference->get())->toBeNull();
        $pool->close();
        expect($calls)->toBe(1)
            ->and($siblingCalls)->toBe(1)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
    } finally {
        $pool->close();
        $dialer->close();
        $numeric->close();
        $executor->close();
    }
})->with([false, true]);

it('shares physical permits in eligible FIFO order without blocking unrelated quota domains', function (): void {
    $capacity = new HttpPoolCapacity(2, 1, 2);
    $a = new HttpPoolPartition('a', 'tenant-a', 'origin-a');
    $b = new HttpPoolPartition('b', 'tenant-a', 'origin-b');
    $c = new HttpPoolPartition('c', 'tenant-c', 'origin-c');
    $d = new HttpPoolPartition('d', 'tenant-d', 'origin-d');
    foreach ([$a, $b, $c, $d] as $partition) {
        $capacity->register($partition);
    }
    expect($capacity->acquire($a))->toBeTrue()
        ->and($capacity->acquire($b))->toBeFalse()
        ->and($capacity->shouldYield($a))->toBeTrue()
        ->and($capacity->acquire($c))->toBeTrue()
        ->and($capacity->acquire($d))->toBeFalse()
        ->and($capacity->used())->toBe(2);
    $capacity->release($a);
    expect($capacity->acquire($d))->toBeFalse()
        ->and($capacity->acquire($b))->toBeTrue()
        ->and($capacity->used())->toBe(2);
    $capacity->release($b);
    expect($capacity->acquire($d))->toBeTrue();
    $capacity->release($d);
    $capacity->release($c);
    expect($capacity->used())->toBe(0);
});

it('registers independently authorized dynamic routes without reserving idle capacity or changing fixed quotas', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $manager = new HttpSessionManager($loop, $dialer, 2, 2, 2);
    $h1 = ProtocolVersion::HTTP_1_1;
    $h2 = ProtocolVersion::HTTP_2;
    $mixed = new ClientProtocolPolicy($h2, [$h2, $h1], allowFallback: true);
    $noop = static function (): void {};
    try {
        $manager->registerDynamic('tenant-a', 'https://example.test', $mixed, 2, tlsPolicyIdentity: 'revision-a');
        $manager->registerDynamic('tenant-b', 'https://other.test', $mixed, 2, tlsPolicyIdentity: 'revision-b');
        expect($manager->diagnostics()['reserved_connections'])->toBe(0)
            ->and(fn() => $manager->registerDynamic('tenant-a', 'https://EXAMPLE.test:443/', $mixed, 2, tlsPolicyIdentity: 'revision-c'))->toThrow(LogicException::class)
            ->and(fn() => $manager->send('tenant-b', new ClientRequest('GET', 'https://example.test', protocol: $mixed), $noop, $noop, $noop))->toThrow(InvalidArgumentException::class);
        $manager->register('tenant-c', 'https://third.test', $h2, 2, tlsPolicyIdentity: 'revision-c');
        expect($manager->diagnostics()['reserved_connections'])->toBe(2)
            ->and($executor->diagnostics()['submitted'])->toBe(0);
    } finally {
        $manager->close();
        $dialer->close();
        $numeric->close();
        $executor->close();
    }
});

it('reuses a clean H1 dynamic socket or retires unsolicited idle data before yielding its physical permit', function (bool $unsolicited): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $manager = new HttpSessionManager($loop, $dialer, 1, 1, 1);
    $listener = TcpListener::bind('127.0.0.1:0');
    $origin = 'http://' . $listener->address();
    $policy = new ClientProtocolPolicy(ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true);
    $accepted = 0;
    $served = 0;
    $peers = [];
    $errors = [];
    $body = '';
    $listener->start($loop, static function (Connection $connection) use (&$accepted, &$served, &$peers): void {
        ++$accepted;
        $peers[] = $connection;
        $connection->onData(static function (Connection $owner) use (&$served): void {
            $incoming = $owner->read();
            if (str_contains($incoming, "\r\n\r\n")) {
                ++$served;
                $owner->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
            }
        });
    });
    $watchdog = $loop->delay(2.0, $loop->stop(...));
    $next = static function (string $tenant) use ($manager, $origin, $policy, &$body, &$errors, $loop): void {
        $manager->send($tenant, new ClientRequest('GET', $origin, protocol: $policy),
            static function (): void {},
            static function (string $bytes) use (&$body): void {
                $body .= $bytes;
            },
            static function (?Throwable $error) use (&$errors, $loop): void {
                $errors[] = $error;
                $loop->stop();
            },
        );
    };

    try {
        $manager->registerDynamic('tenant-a', $origin, $policy, 1);
        $manager->registerDynamic('tenant-b', $origin, $policy, 1);
        $next('tenant-a');
        $loop->run();
        expect($manager->diagnostics()['reserved_connections'])->toBe(1);
        if ($unsolicited) {
            \PHPUnit\Framework\Assert::assertArrayHasKey(0, $peers);
            expect($peers[0]->write("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nrogue")->accepted())->toBeTrue();
            usleep(10_000);
        }
        foreach (['tenant-a', 'tenant-b'] as $tenant) {
            $next($tenant);
            $loop->run();
            expect($manager->diagnostics()['reserved_connections'])->toBe(1);
        }
        expect($errors)->toBe([null, null, null])
            ->and($accepted)->toBe($unsolicited ? 3 : 2)
            ->and($served)->toBe(3)
            ->and($body)->toBe('okokok');
        $manager->close();
        expect($manager->diagnostics()['reserved_connections'])->toBe(0);
    } finally {
        $manager->close();
        $listener->abortConnections();
        $listener->close();
        $dialer->close();
        $numeric->close();
        $executor->close();
        $loop->cancel($watchdog);
    }
    expect($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0);
})->with([false, true]);

it('keeps a physical permit only while native pool timer retirement is outstanding', function (string $fault): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $capacity = new HttpPoolCapacity(1, 1, 1);
    $partition = new HttpPoolPartition('a', 'tenant', 'origin');
    $capacity->register($partition);
    $pool = new \Infocyph\Runwire\Http\Client\PooledHttp2Session($loop, $dialer, 'https://example.test', 'tenant', 'trust', capacity: $capacity, partition: $partition);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    try {
        expect($capacity->acquire($partition))->toBeTrue();
        $slot = new \Infocyph\Runwire\Http\Client\Internal\Http2PoolSlot();
        $slot->connection = new Connection($loop, $socket);
        $slot->ready = true;
        (new \ReflectionProperty($pool, 'slots'))->setValue($pool, [1 => $slot]);
        $drain = static function () use ($pool): void {
            (new \ReflectionMethod($pool, 'drain'))->invoke($pool);
        };
        if ($fault === 'setup') {
            $slot->ready = false;
            (new \ReflectionMethod($pool, 'armSlotTimer'))->invoke($pool, 1, $slot, 10.0);
            $reactor->rejectClearCount = 10;
            expect($drain)->toThrow(\RuntimeException::class);
            $protocol = new ClientProtocolPolicy(ProtocolVersion::HTTP_2, [ProtocolVersion::HTTP_2]);
            $noop = static function (): void {};
            $queued = $pool->send(new ClientRequest('GET', 'https://example.test/', protocol: $protocol), $noop, $noop, $noop);
            expect($reactor->fireNextTimer())->toBeTrue()
                ->and($queued->settled())->toBeFalse()
                ->and($pool->diagnostics()['waiting'])->toBe(1);
            $reactor->rejectClearCount = 0;
            expect($queued->cancel())->toBeTrue();
        } elseif ($fault === 'arm') {
            $reactor->rejectNextAfter = true;
            expect($drain)->toThrow(\RuntimeException::class, 'Injected host timer rejection.');
        } else {
            $drain();
            expect($loop->diagnostics()->timersActive)->toBe(1);
            $reactor->rejectClearCount = 10;
            expect(fn() => $pool->close())->toThrow(\RuntimeException::class)
                ->and($capacity->used())->toBe(1)
                ->and($pool->diagnostics()['connections'])->toBe(1)
                ->and($loop->diagnostics()->readWatchers)->toBe(0);
            if ($fault === 'late') {
                expect($reactor->fireNextTimer())->toBeTrue();
            } else {
                $reactor->rejectClearCount = 0;
                $pool->close();
            }
        }
        expect($capacity->used())->toBe(0)
            ->and($pool->diagnostics()['connections'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($reactor->fireNextTimer())->toBeFalse();
    } finally {
        $reactor->rejectClearCount = 0;
        $pool->close();
        fclose($peer);
        $dialer->close();
        $numeric->close();
        $executor->close();
    }
    expect($capacity->used())->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0);
})->with(['arm', 'retry', 'late', 'setup']);
