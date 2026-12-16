<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\Internal\NativeSwooleDnsBackend;
use Infocyph\Runwire\Network\OutboundAddressPolicy;
use Infocyph\Runwire\Network\SwooleDnsResolver;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleDnsBackend;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;
use Throwable;

it('resolves both native address families once and retires the deadline and observer', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor());
    $backend = new BatchOSwooleDnsBackend();
    $resolver = new SwooleDnsResolver($loop, 1, 5.0, $backend);
    $source = new CancellationSource();
    $calls = 0;
    $id = $resolver->resolve('localhost', static function (array $addresses, ?Throwable $error) use (&$calls): void {
        ++$calls;
        expect($addresses)->toBe(['127.0.0.1', '::1'])->and($error)->toBeNull();
    }, $source->token());
    expect($resolver->pending())->toBe(1)
        ->and($source->token()->subscriptionCount())->toBe(1);
    expect(fn() => $resolver->resolve('localhost', static function (): void {}))->toThrow(OverflowException::class);
    $loop->run();
    expect($calls)->toBe(1)
        ->and($backend->families)->toBe([STREAM_PF_INET, STREAM_PF_INET6])
        ->and($resolver->pending())->toBe(0)
        ->and($resolver->cancel($id))->toBeFalse()
        ->and($source->token()->subscriptionCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
    $resolver->close();
    $source->dispose();
});

it('keeps an active native slot charged after logical cancellation until the native operation returns', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor());
    $backend = new BatchOSwooleDnsBackend();
    $resolver = new SwooleDnsResolver($loop, 1, 5.0, $backend);
    $source = new CancellationSource();
    $calls = 0;
    $observed = null;
    $resolver->resolve('localhost', static function (array $addresses, ?Throwable $error) use (&$calls, &$observed): void {
        ++$calls;
        $observed = [$addresses, $error instanceof CancelledException];
    }, $source->token());
    $during = null;
    $overflow = false;
    $backend->beforeLookup = static function () use ($source, $resolver, &$during, &$overflow): void {
        $source->cancel(CancellationReason::HOST_CANCELLED);
        $during = [$resolver->pending(), $source->token()->subscriptionCount()];
        try {
            $resolver->resolve('localhost', static function (): void {});
        } catch (OverflowException) {
            $overflow = true;
        }
    };
    $loop->run();
    expect($calls)->toBe(1)
        ->and($observed)->toBe([[], true])
        ->and($during)->toBe([1, 0])
        ->and($overflow)->toBeTrue()
        ->and($backend->families)->toBe([STREAM_PF_INET])
        ->and($resolver->pending())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
    $backend->beforeLookup = null;
    $resolver->close();
    $source->dispose();
});

it('expires a native operation without publishing late results or releasing its slot early', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor());
    $backend = new BatchOSwooleDnsBackend();
    $backend->hold = true;
    $resolver = new SwooleDnsResolver($loop, 1, 1.0, $backend);
    $calls = 0;
    $resolver->resolve('localhost', static function (array $addresses, ?Throwable $error) use (&$calls): void {
        ++$calls;
        \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $error);
        expect($addresses)->toBe([])->and($error->reason)->toBe(CancellationReason::DEADLINE_EXCEEDED);
    });
    $loop->run();
    expect($calls)->toBe(1)->and($resolver->pending())->toBe(1);
    $resolver->close();
    $backend->releaseOne();
    expect($resolver->pending())->toBe(1)->and($calls)->toBe(1);
    $backend->releaseOne();
    expect($calls)->toBe(1)
        ->and($resolver->pending())->toBe(0)
        ->and($backend->families)->toBe([])
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('rejects invalid names and expired admission before any native lookup', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor());
    $backend = new BatchOSwooleDnsBackend();
    $resolver = new SwooleDnsResolver($loop, 1, 5.0, $backend);
    expect(fn() => $resolver->resolve('127.0.0.1', static function (): void {}))->toThrow(InvalidArgumentException::class);
    expect(fn() => $resolver->resolve('user@localhost', static function (): void {}))->toThrow(InvalidArgumentException::class);
    $calls = 0;
    $resolver->resolve('localhost', static function (array $addresses, ?Throwable $error) use (&$calls): void {
        ++$calls;
        \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $error);
        expect($addresses)->toBe([])->and($error->reason)->toBe(CancellationReason::DEADLINE_EXCEEDED);
    }, deadline: new RequestDeadline(0));
    expect($calls)->toBe(1)
        ->and($resolver->pending())->toBe(0)
        ->and($backend->families)->toBe([])
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('fences rejected native deadline retirement and retries it without duplicate completion', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $backend = new BatchOSwooleDnsBackend();
    $resolver = new SwooleDnsResolver($loop, 1, 5.0, $backend);
    $calls = 0;
    $id = $resolver->resolve('localhost', static function (array $addresses, ?Throwable $error) use (&$calls): void {
        ++$calls;
        expect($addresses)->toBe([])->and($error)->toBeInstanceOf(CancelledException::class);
    });
    $reactor->rejectClearCount = 2;
    expect(fn() => $resolver->cancel($id))->toThrow(RuntimeException::class);
    expect(fn() => $resolver->resolve('localhost', static function (): void {}))->toThrow(RuntimeException::class);
    expect($calls)->toBe(1)->and($resolver->cancel($id))->toBeFalse();
    $resolver->close();
    $loop->run();
    expect($resolver->pending())->toBe(0)
        ->and($calls)->toBe(1)
        ->and($backend->families)->toBe([])
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('reports refused native coroutine creation and wrong-family answers as failures', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor());
    $backend = new BatchOSwooleDnsBackend();
    $resolver = new SwooleDnsResolver($loop, 1, 5.0, $backend);
    $calls = 0;
    $callback = static function (array $addresses, ?Throwable $error) use (&$calls): void {
        ++$calls;
        expect($addresses)->toBe([])->and($error)->toBeInstanceOf(RuntimeException::class);
    };
    $backend->reject = true;
    $resolver->resolve('localhost', $callback);
    $loop->run();
    $backend->reject = false;
    $backend->answers[STREAM_PF_INET] = ['::1'];
    $resolver->resolve('localhost', $callback);
    $loop->run();
    expect($calls)->toBe(2)
        ->and($resolver->pending())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
});

it('routes native answers through the existing pre-connect numeric address policy', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor());
    $backend = new BatchOSwooleDnsBackend();
    $resolver = new SwooleDnsResolver($loop, 1, 5.0, $backend);
    $racer = new HappyEyeballsDialer($loop, new Dialer($loop), $resolver);
    $calls = 0;
    $racer->connect('tcp://localhost:80', static function (?Connection $connection, ?Throwable $error) use (&$calls): void {
        ++$calls;
        \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
        expect($connection)->toBeNull()->and($error->getMessage())->toContain('Outbound address policy');
    }, new DialOptions(addressPolicy: new OutboundAddressPolicy()));
    $loop->run();
    expect($calls)->toBe(1)
        ->and($resolver->pending())->toBe(0)
        ->and($racer->pendingCount())->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
    $racer->close();
    $resolver->close();
});

it('rolls back rejected native timer and deferred admission without notifying an unadmitted caller', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $backend = new BatchOSwooleDnsBackend();
    $resolver = new SwooleDnsResolver($loop, 1, 5.0, $backend);
    $source = new CancellationSource();
    $calls = 0;
    $callback = static function () use (&$calls): void {
        ++$calls;
    };
    $reactor->rejectNextAfter = true;
    expect(fn() => $resolver->resolve('localhost', $callback, $source->token()))->toThrow(RuntimeException::class);
    $reactor->rejectNextDefer = true;
    expect(fn() => $resolver->resolve('localhost', $callback, $source->token()))->toThrow(RuntimeException::class);
    expect($calls)->toBe(0)
        ->and($resolver->pending())->toBe(0)
        ->and($source->token()->subscriptionCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->deferredBacklog)->toBe(0);
    $resolver->close();
    $source->dispose();
});

it('returns usable addresses when only one native family has records', function (): void {
    $loop = new SwooleLoop(new BatchOSwooleReactor());
    $backend = new BatchOSwooleDnsBackend();
    $backend->answers[STREAM_PF_INET] = false;
    $resolver = new SwooleDnsResolver($loop, 1, 5.0, $backend);
    $calls = 0;
    $resolver->resolve('localhost', static function (array $addresses, ?Throwable $error) use (&$calls): void {
        ++$calls;
        expect($addresses)->toBe(['::1'])->and($error)->toBeNull();
    });
    $loop->run();
    expect($calls)->toBe(1)->and($resolver->pending())->toBe(0);
    $resolver->close();
});

it('binds native DNS only on an installed host with the required coroutine APIs', function (): void {
    if (!extension_loaded('swoole') && !extension_loaded('openswoole')) {
        expect(fn() => new NativeSwooleDnsBackend())->toThrow(RuntimeUnavailableException::class);

        return;
    }
    expect(fn() => new NativeSwooleDnsBackend())->not->toThrow(RuntimeUnavailableException::class);
});
