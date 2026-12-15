<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Internal\NativeDescriptorBudget;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Server;
use InvalidArgumentException;
use LogicException;

it('bounds native descriptor capacity across startup baseline, topology and reserve', function (): void {
    expect(NativeDescriptorBudget::softLimit("Limit Soft Limit Hard Limit Units\nMax open files            1024                 4096                 files\n"))->toBe(1024)
        ->and(NativeDescriptorBudget::softLimit("Max open files unlimited unlimited files\n"))->toBeNull()
        ->and(NativeDescriptorBudget::softLimit("Max open files 999999999999999999999 999999999999999999999 files\n"))->toBeNull()
        ->and(NativeDescriptorBudget::allocate(1024, 12, 4, 3, 128, true))->toBe(880)
        ->and(NativeDescriptorBudget::allocate(1024, 12, 4, 3, 128, false))->toBe(293)
        ->and(NativeDescriptorBudget::allocate(1024, 12, 4, 0, 128, false))->toBe(PHP_INT_MAX)
        ->and(fn() => NativeDescriptorBudget::allocate(10, 8, 1, 1, 1, true))->toThrow(RuntimeUnavailableException::class)
        ->and(fn() => NativeDescriptorBudget::allocate(10, 8, 2, 2, PHP_INT_MAX, false))->toThrow(RuntimeUnavailableException::class)
        ->and(fn() => NativeDescriptorBudget::allocate(10, 0, 1, 2, 1, false))->toThrow(InvalidArgumentException::class);
});

it('rejects unsupported or exhausted opt-in descriptor budgeting before binding a native socket', function (): void {
    $runtime = Runtime::create(new RuntimeOptions(driver: RuntimeDriver::NATIVE));
    expect(fn() => $runtime->descriptorReserve(-1))->toThrow(InvalidArgumentException::class);
    $runtime->descriptorReserve(PHP_INT_MAX)->listen(Server::http('tcp://127.0.0.1:0', static function (): void {}));
    expect(fn() => $runtime->run())->toThrow(RuntimeUnavailableException::class, 'descriptor')
        ->and(fn() => $runtime->descriptorReserve(0))->toThrow(LogicException::class);
});

it('rejects native descriptor budgeting on host-owned serve and retains the disabled default', function (): void {
    $runtime = Runtime::create()->descriptorReserve(128);
    expect(fn() => $runtime->serve(static function (): void {}))->toThrow(LogicException::class, 'descriptor budgeting')
        ->and(NativeDescriptorBudget::resolve(null, [], false))->toBe(PHP_INT_MAX);
});
