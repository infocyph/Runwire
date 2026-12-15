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
use RuntimeException;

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

it('reconciles shared outbound descriptor capacity without probing each acquisition', function (): void {
    $samples = new class {
        /** @var array{limit:int,open:int}|null */
        public ?array $value = ['limit' => 10, 'open' => 6];

        public int $reads = 0;
    };
    $budget = new \Infocyph\Runwire\Network\OutboundDescriptorBudget(3, 2, static function () use ($samples): ?array {
        ++$samples->reads;

        return $samples->value;
    });
    expect($budget->available())->toBeNull()
        ->and(fn() => $budget->acquire())->toThrow(\OverflowException::class)
        ->and($budget->refresh())->toBeTrue()
        ->and($budget->available())->toBe(2);
    $first = $budget->acquire();
    $second = $budget->acquire();
    expect($budget->activeCount())->toBe(2)
        ->and(fn() => $budget->acquire())->toThrow(\OverflowException::class)
        ->and($samples->reads)->toBe(1);
    $samples->value = ['limit' => 10, 'open' => 9];
    expect($budget->refresh())->toBeTrue()->and($budget->available())->toBe(0);
    $budget->release($first);
    expect($budget->available())->toBe(0)
        ->and(fn() => $budget->acquire())->toThrow(\OverflowException::class);
    $budget->release($second);
    expect($budget->available())->toBe(1);
    $third = $budget->acquire();
    $samples->value = null;
    expect($budget->refresh())->toBeFalse();
    $budget->release($third);
    $budget->release($third);
    expect($budget->activeCount())->toBe(0)->and($budget->available())->toBeNull();
    $samples->value = ['limit' => 10, 'open' => 2];
    expect($budget->refresh())->toBeTrue()->and($budget->available())->toBe(3);
});

it('shares descriptor reservations across real dials and established connection lifetime', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
    \PHPUnit\Framework\Assert::assertIsResource($listener);
    $address = stream_socket_get_name($listener, false);
    \PHPUnit\Framework\Assert::assertIsString($address);
    $loop = new \Infocyph\Runwire\Loop\SelectLoop();
    $budget = new \Infocyph\Runwire\Network\OutboundDescriptorBudget(1, 1, static fn(): array => ['limit' => 20, 'open' => 5]);
    $budget->refresh();
    $first = (new \Infocyph\Runwire\Network\Dialer($loop))->withDescriptorBudget($budget);
    $second = (new \Infocyph\Runwire\Network\Dialer($loop))->withDescriptorBudget($budget);
    $connections = [];
    try {
        $first->connect('tcp://' . $address, static function (?\Infocyph\Runwire\Network\Connection $connection, ?\Throwable $failure) use (&$connections, $loop): void {
            expect($failure)->toBeNull();
            \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Network\Connection::class, $connection);
            $connections[] = $connection;
            $loop->stop();
        });
        expect($budget->activeCount())->toBe(1)
            ->and(fn() => $second->connect('tcp://' . $address, static function (): void {}))->toThrow(\OverflowException::class);
        $loop->run();
        expect($first->pendingCount())->toBe(0)
            ->and($budget->activeCount())->toBe(1)
            ->and(fn() => $second->connect('tcp://' . $address, static function (): void {}))->toThrow(\OverflowException::class);
        $connections[0]->abort();
        expect($budget->available())->toBe(1);
        $id = $second->connect('tcp://' . $address, static function (): void {});
        expect($second->cancel($id))->toBeTrue()
            ->and($budget->activeCount())->toBe(0)
            ->and($budget->available())->toBe(1);
    } finally {
        foreach ($connections as $connection) {
            $connection->abort();
        }
        $first->close();
        $second->close();
        fclose($listener);
    }
});

it('retires the established descriptor and notifies observers despite reactor cancellation failure', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $budget = new \Infocyph\Runwire\Network\OutboundDescriptorBudget(1, 1, static fn(): array => ['limit' => 20, 'open' => 5]);
    $budget->refresh();
    $reservation = $budget->acquire();
    $connection = new \Infocyph\Runwire\Network\Connection($loop, $stream);
    $connection->onClose(static function () use ($budget, $reservation): void {
        $budget->release($reservation);
    });

    try {
        stream_set_timeout($peer, 1);
        $reactor->rejectDeleteIn = 1;
        expect($connection->abort(...))->toThrow(RuntimeException::class)
            ->and(stream_get_contents($peer))->toBe('')
            ->and(feof($peer))->toBeTrue()
            ->and($budget->activeCount())->toBe(0)
            ->and($budget->available())->toBe(1)
            ->and($loop->diagnostics()->readWatchers)->toBe(0);
        $connection->abort();
        expect($budget->available())->toBe(1);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});
