<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Internal\ListenerSocketRetirement;
use Infocyph\Runwire\Process\Internal\ProcessIo;
use Infocyph\Runwire\Tests\Fixtures\DescriptorCloseFaultStream;
use Infocyph\Runwire\Tests\Fixtures\RejectDeferredRetirementLoop;
use RuntimeException;

it('isolates each subprocess pipe retirement from independent sibling failures under churn', function (): void {
    $scheme = 'runwireclosefault';
    if (!stream_wrapper_register($scheme, DescriptorCloseFaultStream::class)) {
        throw new RuntimeException('Unable to register descriptor close fault fixture.');
    }

    try {
        for ($iteration = 0; $iteration < 32; ++$iteration) {
            DescriptorCloseFaultStream::$closed = [];
            $first = fopen($scheme . '://pipe/first', 'r');
            $second = fopen($scheme . '://pipe/second', 'r');
            $third = fopen('php://temp', 'w+');
            $fourth = fopen($scheme . '://pipe/pass', 'r');
            if (!is_resource($first) || !is_resource($second) || !is_resource($third) || !is_resource($fourth)) {
                throw new RuntimeException('Unable to acquire descriptor fault fixture.');
            }
            $thirdId = get_resource_id($third);
            $pipes = [$first, $second, $third, $fourth];
            $caught = null;
            try {
                ProcessIo::closePipes($pipes);
            } catch (RuntimeException $error) {
                $caught = $error;
            }
            expect($caught?->getMessage())->toBe($scheme . '://pipe/first')
                ->and($pipes)->toBe([])
                ->and(array_key_exists($thirdId, get_resources('stream')))->toBeFalse()
                ->and(DescriptorCloseFaultStream::$closed)->toBe([
                    $scheme . '://pipe/first',
                    $scheme . '://pipe/second',
                    $scheme . '://pipe/pass',
                ]);
            ProcessIo::closePipes($pipes);
        }
    } finally {
        stream_wrapper_unregister($scheme);
    }
});

it('retains failed listener watchers and completes connection ownership after a descriptor close failure', function (): void {
    $scheme = 'runwireclosefault';
    if (!stream_wrapper_register($scheme, DescriptorCloseFaultStream::class)) {
        throw new RuntimeException('Unable to register descriptor close fault fixture.');
    }

    try {
        for ($iteration = 0; $iteration < 32; ++$iteration) {
            DescriptorCloseFaultStream::$closed = [];
            $socket = fopen($scheme . '://listener/fail', 'r');
            if (!is_resource($socket)) {
                throw new RuntimeException('Unable to acquire listener fault fixture.');
            }
            $loop = new RejectDeferredRetirementLoop();
            $watcher = $loop->defer(static function (): void {
                throw new RuntimeException('Retired watcher dispatched.');
            });
            $failure = ListenerSocketRetirement::close($loop, $watcher, $socket);
            expect($failure?->getMessage())->toBe('Injected deferred retirement rejection.')
                ->and($watcher)->not->toBeNull();
            $loop->rejectRetirement = false;
            expect(ListenerSocketRetirement::close($loop, $watcher, $socket))->toBeNull()
                ->and($watcher)->toBeNull();

            $socket = fopen($scheme . '://connection/fail', 'r');
            if (!is_resource($socket)) {
                throw new RuntimeException('Unable to acquire connection fault fixture.');
            }
            $actual = new SelectLoop();
            $connection = new Connection($actual, $socket);
            $released = 0;
            $observed = 0;
            $connection->retainDescriptorReservation(static function () use (&$released): void {
                ++$released;
                throw new RuntimeException('Secondary reservation failure.');
            });
            $connection->registerCloseObserver(static function () use (&$observed): void {
                ++$observed;
                throw new RuntimeException('Secondary observer failure.');
            });
            $connection->registerCloseObserver(static function () use (&$observed): void {
                ++$observed;
            });
            expect($connection->abort(...))->toThrow(RuntimeException::class, $scheme . '://connection/fail');
            $connection->abort();
            $diagnostics = $actual->diagnostics();
            expect($connection->closeReason())->toBe(CloseReason::LOCAL_ABORT)
                ->and($released)->toBe(1)
                ->and($observed)->toBe(2)
                ->and($diagnostics->readWatchers)->toBe(0)
                ->and($diagnostics->writeWatchers)->toBe(0)
                ->and($diagnostics->timersActive)->toBe(0)
                ->and(DescriptorCloseFaultStream::$closed)->toBe([
                    $scheme . '://listener/fail',
                    $scheme . '://connection/fail',
                ]);
        }
    } finally {
        stream_wrapper_unregister($scheme);
    }
});
