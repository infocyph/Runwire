<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Enum\RuntimeCapability;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Runtime\RuntimeCapabilityResolver;
use Infocyph\Runwire\Runtime\RuntimeEnvironment;


it('unsubscribes cancellation observers deterministically', function (): void {
    $source = new CancellationSource();
    $calls = 0;
    $subscription = $source->token()->onCancel(static function () use (&$calls): void {
        ++$calls;
    });

    expect($subscription->active())->toBeTrue()
        ->and($subscription->unsubscribe())->toBeTrue()
        ->and($subscription->active())->toBeFalse()
        ->and($subscription->unsubscribe())->toBeFalse()
        ->and($source->cancel(CancellationReason::HOST_CANCELLED))->toBeTrue()
        ->and($calls)->toBe(0);
});

it('retires a synchronously cancelled wait without arming its deadline or retaining the consumer', function (): void {
    $source = new CancellationSource(RequestDeadline::afterSeconds(10.0, (int) hrtime(true)));
    $source->cancel(CancellationReason::WORKER_SHUTDOWN);
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $marker = new \stdClass();
    $reference = \WeakReference::create($marker);
    $reasons = [];
    $wait = new \Infocyph\Runwire\Coroutine\Internal\CancellationWait(
        $loop,
        $source->token(),
        static function (CancelledException $error) use ($marker, &$reasons): void {
            $marker->called = true;
            $reasons[] = $error->reason;
        },
    );
    unset($marker);
    $wait->start();
    $wait->start();
    expect($reasons)->toBe([CancellationReason::WORKER_SHUTDOWN])
        ->and($source->token()->subscriptionCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($reference->get())->toBeNull();
    $wait->close();
});

it('throws a reason-carrying cancellation checkpoint exception', function (): void {
    $source = new CancellationSource();
    $source->cancel(CancellationReason::WORKER_SHUTDOWN);

    try {
        $source->token()->throwIfCancelled();
        \PHPUnit\Framework\Assert::fail('Expected cancellation checkpoint to throw.');
    } catch (CancelledException $exception) {
        expect($exception->reason)->toBe(CancellationReason::WORKER_SHUTDOWN);
    }
});

it('links child cancellation with the earliest deadline and deterministic unlinking', function (): void {
    $now = (int) hrtime(true);
    $parentAt = $now + 2_000_000_000;
    $childAt = $now + 3_000_000_000;
    $detachedAt = $now + 1_500_000_000;
    $parent = new CancellationSource(new RequestDeadline($parentAt));
    $child = $parent->child(new RequestDeadline($childAt));
    $detachedByCompletion = $parent->child(new RequestDeadline($detachedAt));

    expect($child->token()->deadline()->monotonicNanoseconds)->toBe($parentAt)
        ->and($detachedByCompletion->token()->deadline()->monotonicNanoseconds)->toBe($detachedAt)
        ->and($parent->token()->subscriptionCount())->toBe(0);

    $detachedByCompletion->dispose();
    $parent->cancel(CancellationReason::HOST_CANCELLED);

    expect($child->token()->isCancelled())->toBeTrue()
        ->and($child->token()->reason())->toBe(CancellationReason::HOST_CANCELLED)
        ->and($detachedByCompletion->token()->isCancelled())->toBeFalse();
});

it('propagates structured cancellation beyond the public observer limit', function (): void {
    $parent = new CancellationSource();
    $children = [];

    for ($index = 0; $index < 128; ++$index) {
        $children[] = $parent->child();
    }

    expect($parent->token()->subscriptionCount())->toBe(0)
        ->and($parent->cancel(CancellationReason::WORKER_SHUTDOWN))->toBeTrue();

    foreach ($children as $child) {
        expect($child->token()->reason())->toBe(CancellationReason::WORKER_SHUTDOWN);
    }
});

it('propagates deadline-triggered cancellation through structured child links', function (): void {
    $parent = new CancellationSource(new RequestDeadline(0));
    $child = $parent->child();

    expect($parent->token()->isCancelled())->toBeTrue()
        ->and($parent->token()->reason())->toBe(CancellationReason::DEADLINE_EXCEEDED)
        ->and($child->token()->isCancelled())->toBeTrue()
        ->and($child->token()->reason())->toBe(CancellationReason::DEADLINE_EXCEEDED);
});

it('separates host-native coroutine capability from Runwire coroutine readiness', function (): void {
    $resolver = new RuntimeCapabilityResolver();
    $native = $resolver->resolve(
        RuntimeDriver::NATIVE,
        new RuntimeEnvironment(sapi: 'cli', availableDrivers: [RuntimeDriver::NATIVE]),
    );
    $swoole = $resolver->resolve(
        RuntimeDriver::SWOOLE,
        new RuntimeEnvironment(sapi: 'cli', hostedDrivers: [RuntimeDriver::SWOOLE]),
    );

    expect($native->runwireLoopAvailable)->toBeTrue()
        ->and($native->supportsRunwireCoroutines)->toBeTrue()
        ->and($native->hostNativeCoroutines)->toBeFalse()
        ->and($native->supports(RuntimeCapability::CONCURRENT))->toBeTrue()
        ->and($native->supports(RuntimeCapability::RUNWIRE_LOOP_AVAILABLE))->toBeTrue()
        ->and($swoole->hostOwnsEventLoop)->toBeTrue()
        ->and($swoole->hostNativeCoroutines)->toBeTrue()
        ->and($swoole->runwireLoopAvailable)->toBeTrue()
        ->and($swoole->supportsRunwireCoroutines)->toBeTrue()
        ->and($swoole->supports(RuntimeCapability::HOST_NATIVE_COROUTINES))->toBeTrue()
        ->and($swoole->supports(RuntimeCapability::RUNWIRE_LOOP_AVAILABLE))->toBeTrue()
        ->and($swoole->supports(RuntimeCapability::CONCURRENT))->toBeTrue();
});
