<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\DnsNoRecordsException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\CachedDnsResolver;
use Infocyph\Runwire\Network\DnsResolverInterface;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;
use Throwable;


function cachedDnsFake(): CachedDnsFakeResolver
{
    return new CachedDnsFakeResolver();
}

it('coalesces pending host lookups but independently cancels each caller', function (): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream, maxEntries: 2);
    $source = new CancellationSource();
    $results = [];

    $one = $resolver->resolve('Example.COM', function ($ips, $failure) use (&$results): void {
        $results['one'] = [$ips, $failure];
    }, $source->token());
    $two = $resolver->resolve('example.com', function ($ips, $failure) use (&$results): void {
        $results['two'] = [$ips, $failure];
    });
    expect($upstream->requests)->toBe(1)
        ->and($resolver->diagnostics()['pendingHosts'])->toBe(1);
    $source->cancel(CancellationReason::HOST_CANCELLED);
    $oneResult = $results['one'] ?? throw new RuntimeException('Cancelled DNS waiter did not settle.');
    expect($oneResult[1])->toBeInstanceOf(Throwable::class)
        ->and($resolver->cancel($one))->toBeFalse()
        ->and($upstream->cancelled)->toBe(0);

    $upstream->complete(1, ['8.8.8.8']);
    $twoResult = $results['two'] ?? throw new RuntimeException('DNS completion was not delivered.');
    expect($twoResult[0])->toBe(['8.8.8.8'])
        ->and($twoResult[1])->toBeNull()
        ->and($resolver->cancel($two))->toBeFalse()
        ->and($resolver->diagnostics()['cached'])->toBe(1);
    $resolver->resolve('example.com', function ($ips, $failure) use (&$results): void {
        $results['cache'] = [$ips, $failure];
    });
    $loop->run();
    $cacheResult = $results['cache'] ?? throw new RuntimeException('Cached DNS result was not delivered.');
    expect($upstream->requests)->toBe(1)
        ->and($cacheResult[0])->toBe(['8.8.8.8'])
        ->and($resolver->diagnostics()['waiters'])->toBe(0);
    $resolver->close();
    $source->dispose();
});

it('cancels upstream only when last waiter goes away and never leaks watchers', function (): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream);
    $errors = [];
    $one = $resolver->resolve('example.org', function ($ips, $failure) use (&$errors): void {
        expect($ips)->toBe([]);
        $errors[] = $failure;
    });
    $two = $resolver->resolve('EXAMPLE.ORG', function ($ips, $failure) use (&$errors): void {
        expect($ips)->toBe([]);
        $errors[] = $failure;
    });
    expect($resolver->cancel($one))->toBeTrue()
        ->and($upstream->cancelled)->toBe(0)
        ->and($resolver->cancel($two))->toBeTrue()
        ->and($upstream->cancelled)->toBe(1)
        ->and($resolver->diagnostics()['pendingHosts'])->toBe(0)
        ->and($errors)->toHaveCount(2);
    $resolver->close();
    expect($loop->diagnostics()->timersActive)->toBe(0);
});

it('bounds admissions and negative-caches only explicit DNS misses', function (): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream, maxEntries: 1, maxPending: 1, maxWaiters: 2);
    $errors = [];
    $resolver->resolve('missing.invalid', function ($ips, $failure) use (&$errors): void {
        expect($ips)->toBe([]);
        $errors[] = $failure;
    });
    expect(fn() => $resolver->resolve('other.invalid', static function (): void {}))
        ->toThrow(OverflowException::class);
    $upstream->complete(1, [], new DnsNoRecordsException('DNS returned no A or AAAA addresses.'));
    $resolver->resolve('missing.invalid', function ($ips, $failure) use (&$errors): void {
        expect($ips)->toBe([]);
        $errors[] = $failure;
    });
    $loop->run();
    expect($upstream->requests)->toBe(1)
        ->and($errors)->toHaveCount(2)
        ->and($errors[1])->toBeInstanceOf(RuntimeException::class);
    $resolver->resolve('other.invalid', function ($ips, $failure) use (&$errors): void {
        expect($ips)->toBe([]);
        $errors[] = $failure;
    });
    $upstream->complete(2, [], new RuntimeException('DNS returned no A or AAAA addresses.'));
    $resolver->resolve('other.invalid', function ($ips, $failure) use (&$errors): void {
        expect($ips)->toBe([]);
        $errors[] = $failure;
    });
    expect($upstream->requests)->toBe(3);
    $resolver->close();
});

it('rejects expired caller deadlines without submitting upstream DNS', function (): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream);
    $received = [];
    $resolver->resolve('example.com', function ($ips, $failure) use (&$received): void {
        expect($ips)->toBe([]);
        $received[] = $failure;
    }, deadline: new RequestDeadline(0));

    expect($upstream->requests)->toBe(0)
        ->and($received)->toHaveCount(1)
        ->and($received[0])->toBeInstanceOf(Throwable::class);
    $resolver->close();
});

it('settles every coalesced DNS caller before surfacing a consumer exception', function (int $throwAt, bool $lookupError): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream);
    $source = new CancellationSource();
    $seen = [];
    $lookupFailure = $lookupError ? new RuntimeException('upstream failed') : null;
    for ($index = 0; $index < 3; ++$index) {
        $resolver->resolve('example.org', static function ($addresses, $error) use ($index, $throwAt, &$seen, $lookupFailure): void {
            $seen[] = $index;
            expect($error)->toBe($lookupFailure)
                ->and($addresses)->toBe($lookupFailure === null ? ['8.8.8.8'] : []);
            if ($index === $throwAt) {
                throw new RuntimeException('consumer failed');
            }
        }, $source->token(), RequestDeadline::afterSeconds(1, hrtime(true)));
    }
    expect(static function () use ($upstream, $lookupError, $lookupFailure): void {
        $upstream->complete(1, $lookupError ? [] : ['8.8.8.8'], $lookupFailure);
    })
        ->toThrow(RuntimeException::class, 'consumer failed');
    expect($seen)->toBe([0, 1, 2])
        ->and($resolver->diagnostics()['waiters'])->toBe(0)
        ->and($resolver->diagnostics()['pendingHosts'])->toBe(0)
        ->and($source->token()->subscriptionCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
    $resolver->close();
    $source->dispose();
})->with([[0, false], [1, false], [0, true], [1, true]]);

it('closes all DNS callers and upstream groups when a close callback throws', function (): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream);
    $source = new CancellationSource();
    $seen = [];
    foreach (['one.example', 'two.example'] as $index => $host) {
        $resolver->resolve($host, static function ($addresses, $error) use ($index, &$seen): void {
            $seen[] = $index;
            \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class, $error);
            expect($addresses)->toBe([]);
            if ($index === 0) {
                throw new RuntimeException('close consumer failed');
            }
        }, $source->token(), RequestDeadline::afterSeconds(1, hrtime(true)));
    }
    expect(fn() => $resolver->close())->toThrow(RuntimeException::class, 'close consumer failed');
    expect($seen)->toBe([0, 1])->and($upstream->cancelled)->toBe(2)
        ->and($resolver->diagnostics())->toBe(['cached' => 0, 'pendingHosts' => 0, 'waiters' => 0])
        ->and($source->token()->subscriptionCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
    $resolver->close();
    $source->dispose();
});

it('preserves reentrant DNS lookups and cancellation while an older fanout fails', function (): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream, ttl: 0);
    $cancelled = 0;
    $next = [];
    $second = 0;
    $resolver->resolve('example.org', static function () use ($resolver, &$second, &$next): void {
        $resolver->cancel($second);
        $resolver->resolve('example.org', static function ($ips) use (&$next): void { $next = $ips; });
        throw new RuntimeException('first consumer failed');
    });
    $second = $resolver->resolve('example.org', static function ($ips, $error) use (&$cancelled): void {
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class, $error);
        expect($ips)->toBe([]);
        ++$cancelled;
    });
    expect($second)->toBeGreaterThan(0);
    expect(static function () use ($upstream): void {
        $upstream->complete(1, ['8.8.8.8']);
    })->toThrow(RuntimeException::class, 'first consumer failed');
    expect($cancelled)->toBe(1)->and($upstream->requests)->toBe(2)
        ->and($resolver->diagnostics()['pendingHosts'])->toBe(1);
    $upstream->complete(2, ['1.1.1.1']);
    expect($next)->toBe(['1.1.1.1'])->and($resolver->diagnostics()['waiters'])->toBe(0);
    $resolver->close();
});

it('surfaces synchronous DNS consumer failures without poisoning a new lookup', function (): void {
    $upstream = new class implements DnsResolverInterface {
        public ?\Closure $pending = null;
        public int $requests = 0;
        /**
         * @throws \InvalidArgumentException
         */
        #[\Override]
        public function resolve(string $hostname, callable $completion, ?\Infocyph\Runwire\CancellationToken $token = null, ?RequestDeadline $deadline = null): int
        {
            if ($hostname !== 'example.org' || $token?->isCancelled() || $deadline?->expired()) {
                throw new InvalidArgumentException('Synchronous DNS fixture requires a live example.org lookup.');
            }
            $id = ++$this->requests;
            if ($id === 1) {
                $completion(['8.8.8.8'], null);
            } else {
                $this->pending = \Closure::fromCallable($completion);
            }
            return $id;
        }
        #[\Override]
        public function cancel(int $id): bool { return $id > 0; }
    };
    $resolver = new CachedDnsResolver(new SelectLoop(), $upstream, ttl: 0);
    $next = [];
    expect(static function () use ($resolver, &$next): void {
        $resolver->resolve('example.org', static function () use ($resolver, &$next): void {
            $resolver->resolve('example.org', static function ($ips) use (&$next): void { $next = $ips; });
            throw new RuntimeException('synchronous consumer failed');
        });
    })->toThrow(RuntimeException::class, 'synchronous consumer failed');
    expect($resolver->diagnostics()['waiters'])->toBe(1);
    $pending = $upstream->pending;
    if (!$pending instanceof \Closure) {
        throw new RuntimeException('Synchronous DNS fixture did not retain a pending completion.');
    }
    $pending(['1.1.1.1'], null);
    expect($next)->toBe(['1.1.1.1'])->and($resolver->diagnostics()['waiters'])->toBe(0);
    $resolver->close();
});

it('rolls back DNS caller admission when cancellation observation is exhausted', function (): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream, maxWaiters: 1);
    $source = new CancellationSource();
    try {
        for ($i = 0; $i < 64; ++$i) {
            $source->token()->onCancel(static function (): void {});
        }
        $called = false;
        $callback = static function () use (&$called): void {
            $called = true;
        };
        expect(fn() => $resolver->resolve('example.org', $callback, $source->token(), RequestDeadline::afterSeconds(5, hrtime(true))))
            ->toThrow(OverflowException::class);
        expect($resolver->diagnostics()['waiters'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($upstream->requests)->toBe(0)
            ->and($called)->toBeFalse();
        $resolver->resolve('example.org', $callback);
        $upstream->complete(1, ['8.8.8.8']);
        expect($called)->toBeTrue();
    } finally {
        $resolver->close();
        $source->dispose();
    }
});

it('rolls back a cache-hit waiter when the host rejects deferred delivery', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream, maxWaiters: 1);
    $source = new CancellationSource();
    try {
        $resolver->resolve('example.org', static function (): void {});
        $upstream->complete(1, ['8.8.8.8']);
        $reactor->rejectNextDefer = true;
        $called = false;
        $callback = static function () use (&$called): void {
            $called = true;
        };
        expect(fn() => $resolver->resolve('example.org', $callback, $source->token()))
            ->toThrow(RuntimeException::class, 'Injected host defer rejection.');
        expect($resolver->diagnostics()['waiters'])->toBe(0)
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($called)->toBeFalse();
        $resolver->resolve('example.org', $callback);
        $loop->run();
        expect($called)->toBeTrue()
            ->and($upstream->requests)->toBe(1);
    } finally {
        $resolver->close();
        $source->dispose();
    }
});

it('preserves the cancellation owner reason for a coalesced DNS caller', function (CancellationReason $reason): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream);
    $source = new CancellationSource();
    $received = [];
    try {
        $resolver->resolve('example.org', static function (array $addresses, ?Throwable $error) use (&$received): void {
            expect($addresses)->toBe([]);
            $received[] = $error;
        }, $source->token());
        $resolver->resolve('example.org', static function (array $addresses, ?Throwable $error): void {
            expect($addresses)->toBe(['8.8.8.8'])->and($error)->toBeNull();
        });

        $source->cancel($reason);
        expect($received)->toHaveCount(1);
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class, $received[0]);
        expect($received[0]->reason)->toBe($reason)
            ->and($upstream->cancelled)->toBe(0)
            ->and($resolver->diagnostics()['waiters'])->toBe(1);
        $upstream->complete(1, ['8.8.8.8']);
        expect($resolver->diagnostics()['waiters'])->toBe(0)
            ->and($source->token()->subscriptionCount())->toBe(0);
    } finally {
        $resolver->close();
        $source->dispose();
    }
})->with(CancellationReason::cases());

it('enforces caller deadlines before delivering late DNS results', function (bool $failed): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream);
    $results = [];
    $resolver->resolve('example.org', static function (array $addresses, ?Throwable $error) use (&$results): void {
        $results[] = [$addresses, $error];
    }, deadline: RequestDeadline::afterSeconds(0.01, hrtime(true)));
    $resolver->resolve('example.org', static function (array $addresses, ?Throwable $error) use (&$results): void {
        $results[] = [$addresses, $error];
    });
    usleep(20_000);
    $failure = $failed ? new RuntimeException('late lookup failure') : null;
    $addresses = $failed ? [] : ['8.8.8.8'];
    $upstream->complete(1, $addresses, $failure);
    expect($results)->toHaveCount(2)
        ->and($results[0][0])->toBe([])
        ->and($results[0][1])->toBeInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class)
        ->and($results[1])->toBe([$addresses, $failure])
        ->and($loop->diagnostics()->timersActive)->toBe(0);
    $resolver->close();
})->with([false, true]);

it('expires positive cached DNS answers and keeps separate tenant cache owners isolated', function (): void {
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $first = new CachedDnsResolver($loop, $upstream, ttl: 0.005);
    $second = new CachedDnsResolver($loop, $upstream, ttl: 10.0);
    /** @var \ArrayObject<string,list<string>> $seen */
    $seen = new \ArrayObject(['first' => [], 'second' => [], 'fresh' => []]);

    try {
        $first->resolve('example.org', static function (array $addresses) use ($seen): void {
            $seen['first'] = $addresses;
        });
        $second->resolve('example.org', static function (array $addresses) use ($seen): void {
            $seen['second'] = $addresses;
        });
        expect($upstream->requests)->toBe(2);
        $upstream->complete(1, ['192.0.2.1']);
        $upstream->complete(2, ['192.0.2.2']);
        $loop->delay(0.02, static function () use ($first, $seen): void {
            $first->resolve('example.org', static function (array $addresses) use ($seen): void {
                $seen['fresh'] = $addresses;
            });
        });
        $loop->run();
        expect($upstream->requests)->toBe(3);
        $upstream->complete(3, ['192.0.2.3']);
        expect($seen->getArrayCopy())->toBe([
            'first' => ['192.0.2.1'],
            'second' => ['192.0.2.2'],
            'fresh' => ['192.0.2.3'],
        ]);
        $second->resolve('example.org', static function (array $addresses): void {
            expect($addresses)->toBe(['192.0.2.2']);
        });
        $loop->run();
        expect($upstream->requests)->toBe(3);
    } finally {
        $first->close();
        $second->close();
    }
});

it('settles a cancelled DNS caller despite independent native retirement rejection and retries owned handles', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream, maxWaiters: 1);
    $source = new CancellationSource();
    $calls = 0;

    try {
        $id = $resolver->resolve('example.org', static function (array $addresses, ?Throwable $error) use (&$calls): void {
            \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class, $error);
            expect($addresses)->toBe([])
                ->and($error->reason)->toBe(CancellationReason::HOST_CANCELLED);
            ++$calls;
        }, $source->token(), RequestDeadline::afterSeconds(30.0, hrtime(true)));
        $reactor->rejectClearCount = 2;
        $upstream->rejectCancelCount = 2;
        expect($resolver->cancel($id))->toBeTrue()
            ->and($calls)->toBe(1)
            ->and($resolver->retirementPending())->toBeTrue()
            ->and($source->token()->subscriptionCount())->toBe(0)
            ->and($resolver->diagnostics()['waiters'])->toBe(0);
        expect(fn() => $resolver->resolve('other.example', static function (): void {}))->toThrow(RuntimeException::class);
        expect($upstream->requests)->toBe(1);
        $resolver->close();
        expect($resolver->retirementPending())->toBeFalse()
            ->and($upstream->cancelled)->toBe(1)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($calls)->toBe(1);
    } finally {
        $reactor->rejectClearCount = 0;
        $upstream->rejectCancelCount = 0;
        $resolver->close();
        $source->dispose();
    }
});

it('rejects malformed oversized and ambiguous empty upstream answers without caching them', function (string $address, int $count): void {
    $addresses = array_fill(0, $count, $address);
    $loop = new SelectLoop();
    $upstream = cachedDnsFake();
    $resolver = new CachedDnsResolver($loop, $upstream, maxEntries: 1);
    $calls = 0;
    try {
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            $resolver->resolve('example.test', static function (array $ips, ?Throwable $error) use (&$calls): void {
                expect($ips)->toBe([])
                    ->and($error)->toBeInstanceOf(RuntimeException::class);
                ++$calls;
            });
            $upstream->complete($attempt, $addresses);
            expect($resolver->diagnostics()['cached'])->toBe(0)
                ->and($resolver->diagnostics()['waiters'])->toBe(0);
        }
        expect($calls)->toBe(2)
            ->and($upstream->requests)->toBe(2);
    } finally {
        $resolver->close();
    }
})->with([
    ['', 0],
    ['not-an-ip', 1],
    ['8.8.8.8', 17],
]);
