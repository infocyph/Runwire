<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\HttpSessionManager;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use InvalidArgumentException;
use LogicException;
use OverflowException;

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

it('revokes failed H2 pool waiter ownership and retries remaining native handles without duplicate completion', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $pool = new \Infocyph\Runwire\Http\Client\PooledHttp2Session($loop, $dialer, 'https://example.test', 'tenant', 'trust', maxWaiting: 1);
    $policy = new ClientProtocolPolicy(ProtocolVersion::HTTP_2, [ProtocolVersion::HTTP_2]);
    $calls = 0;
    $marker = new \stdClass();
    $reference = \WeakReference::create($marker);
    try {
        $handle = $pool->send(
            new ClientRequest('GET', 'https://example.test/', protocol: $policy),
            static function () use ($marker): void {
                $marker->called = true;
            },
            static function (): void {},
            static function () use (&$calls): void {
                ++$calls;
            },
        );
        unset($marker);
        $reactor->rejectClearCount = 1;
        expect($pool->close(...))->toThrow(\RuntimeException::class)
            ->and($calls)->toBe(1)
            ->and($handle->settled())->toBeTrue()
            ->and($pool->diagnostics()['waiting'])->toBe(0)
            ->and($reference->get())->toBeNull();
        $pool->close();
        expect($calls)->toBe(1)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
    } finally {
        $pool->close();
        $dialer->close();
        $numeric->close();
        $executor->close();
    }
});
