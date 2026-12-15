<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

require_once __DIR__ . '/Support/SocketFixture.php';


use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\DnsResolverInterface;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;
use Throwable;

it('falls back from a failing IPv6 candidate to a real IPv4 listener without leaking sockets', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
    if (!is_resource($server)) {
        throw \Infocyph\Runwire\Tests\Support\socketFailure($message, 'Socket operation failed.');
    }
    $address = stream_socket_get_name($server, false);
    if (!is_string($address) || ($separator = strrpos($address, ':')) === false) {
        throw new RuntimeException('Happy Eyeballs test listener did not return a TCP port.');
    }
    $port = (int) substr($address, $separator + 1);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $dialer = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
    $result = null;
    $error = null;
    $racer->connectResolved(['::1', '127.0.0.1'], $port, function ($connection, $failure) use (&$result, &$error, $loop): void {
        $result = $connection;
        $error = $failure;
        $loop->stop();
    });
    $loop->run();
    \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $result);
    expect($error)->toBeNull()
        ->and($racer->pendingCount())->toBe(0)
        ->and($dialer->pendingCount())->toBe(0);
    $peer = stream_socket_accept($server, 1.0);
    \PHPUnit\Framework\Assert::assertIsResource($peer);
    $result->abort();
    fclose($peer);
    fclose($server);
    $executor->close();
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('resolves localhost off-loop and hands the winner to the same numeric connector', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
    if (!is_resource($server)) {
        throw \Infocyph\Runwire\Tests\Support\socketFailure($message, 'Socket operation failed.');
    }
    $address = stream_socket_get_name($server, false);
    if (!is_string($address) || ($separator = strrpos($address, ':')) === false) {
        throw new RuntimeException('Happy Eyeballs test listener did not return a TCP port.');
    }
    $port = (int) substr($address, $separator + 1);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 4);
    $dialer = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
    $result = null;
    $error = null;
    $racer->connect('tcp://localhost:' . $port, function ($connection, $failure) use (&$result, &$error, $loop): void {
        $result = $connection;
        $error = $failure;
        $loop->stop();
    });
    $loop->run();
    \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $result);
    expect($error)->toBeNull()
        ->and($racer->pendingCount())->toBe(0);
    $peer = stream_socket_accept($server, 1.0);
    \PHPUnit\Framework\Assert::assertIsResource($peer);
    $result->abort();
    fclose($peer);
    fclose($server);
    $executor->close();
    expect($loop->diagnostics()->readWatchers)->toBe(0);
});


it('rejects invalid pre-resolved candidates before reserving race capacity', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $racer = new HappyEyeballsDialer($loop, new Dialer($loop), new AsyncDnsResolver($executor));
    expect(fn() => $racer->connectResolved(['not-an-ip'], 443, static function (): void {}))
        ->toThrow(InvalidArgumentException::class)
        ->and($racer->pendingCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
    $executor->close();
});

it('preserves the original cancellation reason for a pre-cancelled logical dial', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $dialer = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
    $source = new CancellationSource();
    $source->cancel(CancellationReason::SCOPE_FAILED);
    $errors = [];

    try {
        $racer->connect('tcp://localhost:80', static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
            expect($connection)->toBeNull();
            $errors[] = $error;
        }, new DialOptions(cancellation: $source->token()));
        $loop->run();
        expect($errors)->toHaveCount(1);
        $failure = $errors[0] ?? null;
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class, $failure);
        expect($failure->reason)->toBe(CancellationReason::SCOPE_FAILED)
            ->and($racer->pendingCount())->toBe(0)
            ->and($executor->diagnostics()['submitted'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $racer->close();
        $dialer->close();
        $executor->close();
        $source->dispose();
    }
});

it('rejects an expired logical dial before DNS or socket admission', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $dialer = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
    $errors = [];

    try {
        $racer->connect('tcp://localhost:80', static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
            expect($connection)->toBeNull();
            $errors[] = $error;
        }, new DialOptions(deadline: new RequestDeadline(0)));
        $loop->run();
        expect($errors)->toHaveCount(1);
        $failure = $errors[0] ?? null;
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class, $failure);
        expect($failure->reason)->toBe(CancellationReason::DEADLINE_EXCEEDED)
            ->and($executor->diagnostics()['submitted'])->toBe(0)
            ->and($racer->pendingCount())->toBe(0)
            ->and($dialer->pendingCount())->toBe(0);
    } finally {
        $racer->close();
        $dialer->close();
        $executor->close();
    }
});

it('settles an unrepresentable hostname deadline without leaking race capacity', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $dialer = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor), 1);
    $errors = [];

    try {
        $racer->connect('tcp://localhost:80', static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
            expect($connection)->toBeNull();
            $errors[] = $error;
        }, new DialOptions(connectTimeoutSeconds: PHP_FLOAT_MAX));
        expect($errors)->toHaveCount(1)
            ->and($errors[0])->toBeInstanceOf(OverflowException::class)
            ->and($racer->pendingCount())->toBe(0)
            ->and($executor->diagnostics()['submitted'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $racer->close();
        $dialer->close();
        $executor->close();
    }
});

it('releases logical race capacity when cancellation subscription admission fails', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor), 1);
    $source = new CancellationSource();
    $errors = [];

    try {
        for ($i = 0; $i < 64; ++$i) {
            $source->token()->onCancel(static function (): void {});
        }
        $racer->connect('tcp://localhost:80', static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
            expect($connection)->toBeNull();
            $errors[] = $error;
        }, new DialOptions(cancellation: $source->token()));
        expect($errors)->toHaveCount(1)
            ->and($errors[0])->toBeInstanceOf(OverflowException::class)
            ->and($racer->pendingCount())->toBe(0)
            ->and($source->token()->subscriptionCount())->toBe(64)
            ->and($executor->diagnostics()['submitted'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $racer->close();
        $numeric->close();
        $executor->close();
        $source->dispose();
    }
});

it('retires numeric candidates and settles once after rejected logical timer cancellation', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $executor = new ProcessExecutor($loop, 1, 2);
    $numeric = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $errors = [];

    try {
        $id = $racer->connectResolved(['127.0.0.1', '127.0.0.2'], 80, static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
            expect($connection)->toBeNull();
            $errors[] = $error;
        });
        expect($numeric->pendingCount())->toBe(1);
        $reactor->rejectClearCount = 1;
        expect($racer->cancel($id))->toBeTrue()
            ->and($racer->cancel($id))->toBeFalse()
            ->and($errors)->toHaveCount(1)
            ->and($errors[0])->toBeInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class)
            ->and($numeric->pendingCount())->toBe(0)
            ->and($racer->pendingCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        $racer->close();
        $numeric->close();
        $executor->close();
    }
});

it('retains persistent logical timer retirement under race capacity until explicit close', function (): void {
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $executor = new ProcessExecutor($loop, 1, 2);
    $numeric = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor), 1);
    $errors = [];

    try {
        $id = $racer->connectResolved(['127.0.0.1', '127.0.0.2'], 80, static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
            expect($connection)->toBeNull();
            $errors[] = $error;
        });
        $reactor->rejectClearCount = 4;
        expect($racer->cancel($id))->toBeTrue()
            ->and($racer->pendingCount())->toBe(0)
            ->and($racer->retirementPending())->toBeTrue()
            ->and($numeric->pendingCount())->toBe(0)
            ->and($errors)->toHaveCount(1)
            ->and($loop->diagnostics()->timersActive)->toBe(2);
        expect(fn() => $racer->connectResolved(['127.0.0.1'], 80, static function (): void {}))->toThrow(OverflowException::class);
        $racer->close();
        expect($racer->retirementPending())->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(0)
            ->and($errors)->toHaveCount(1);
    } finally {
        $reactor->rejectClearCount = 0;
        $racer->close();
        $numeric->close();
        $executor->close();
    }
});

it('does not cancel an already delivered DNS handle after synchronous resolver completion', function (): void {
    $loop = new SelectLoop();
    $numeric = new Dialer($loop);
    $resolver = new class implements DnsResolverInterface {
        public int $cancelled = 0;

        #[\Override]
        public function cancel(int $id): bool
        {
            expect($id)->toBe(17);
            ++$this->cancelled;

            return true;
        }

        /** @param callable(list<string>,?Throwable):void $completion */
        #[\Override]
        public function resolve(
            string $hostname,
            callable $completion,
            ?CancellationToken $token = null,
            ?RequestDeadline $deadline = null,
        ): int {
            expect($hostname)->toBe('localhost')
                ->and($token)->toBeNull()
                ->and($deadline)->toBeNull();
            $completion(['127.0.0.1'], null);

            return 17;
        }
    };
    $racer = new HappyEyeballsDialer($loop, $numeric, $resolver);
    $errors = [];

    try {
        $id = $racer->connect('tcp://localhost:80', static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
            expect($connection)->toBeNull();
            $errors[] = $error;
        });
        expect($numeric->pendingCount())->toBe(1);
        expect($racer->cancel($id))->toBeTrue()
            ->and($resolver->cancelled)->toBe(0)
            ->and($errors)->toHaveCount(1)
            ->and($racer->retirementPending())->toBeFalse()
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $racer->close();
        $numeric->close();
    }
});

it('retires the DNS handle returned after cancellation reenters resolver admission', function (): void {
    $loop = new SelectLoop();
    $numeric = new Dialer($loop);
    $source = new CancellationSource();
    $resolver = new class ($source) implements DnsResolverInterface {
        /** @var list<int> */
        public array $cancelled = [];

        /** @var (\Closure(list<string>, ?Throwable): void)|null */
        private ?\Closure $completion = null;

        public function __construct(private readonly CancellationSource $source) {}

        #[\Override]
        public function cancel(int $id): bool
        {
            $this->cancelled[] = $id;
            $completion = $this->completion ?? throw new RuntimeException('DNS fixture has no active completion.');
            $this->completion = null;
            $completion([], new \Infocyph\Runwire\Exception\CancelledException(CancellationReason::SCOPE_FAILED));

            return true;
        }

        /** @param callable(list<string>,?Throwable):void $completion */
        #[\Override]
        public function resolve(
            string $hostname,
            callable $completion,
            ?CancellationToken $token = null,
            ?RequestDeadline $deadline = null,
        ): int {
            expect($hostname)->toBe('localhost')
                ->and($token)->toBe($this->source->token())
                ->and($deadline)->toBeNull();
            $this->completion = \Closure::fromCallable($completion);
            $this->source->cancel(CancellationReason::SCOPE_FAILED);

            return 17;
        }
    };
    $racer = new HappyEyeballsDialer($loop, $numeric, $resolver, 1);
    $errors = [];

    try {
        $racer->connect('tcp://localhost:80', static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
            expect($connection)->toBeNull();
            $errors[] = $error;
        }, new DialOptions(cancellation: $source->token()));
        expect($resolver->cancelled)->toBe([17])
            ->and($errors)->toHaveCount(1)
            ->and($errors[0])->toBeInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class)
            ->and($racer->pendingCount())->toBe(0)
            ->and($racer->retirementPending())->toBeFalse()
            ->and($numeric->pendingCount())->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $racer->close();
        $numeric->close();
        $source->dispose();
    }
});

it('rejects hostile asynchronous DNS answers before dial admission and releases the race', function (string $address, int $count, bool $malformed): void {
    $addresses = array_fill(0, $count, $address);
    $loop = new SelectLoop();
    $numeric = new Dialer($loop);
    $resolver = new class ($loop, $addresses) implements DnsResolverInterface {
        /** @param list<string> $addresses */
        public function __construct(private SelectLoop $loop, private array $addresses) {}

        #[\Override]
        public function cancel(int $id): bool
        {
            return $this->loop->cancel($id);
        }

        /**
         * @param callable(list<string>,?Throwable):void $completion
         * @throws \OverflowException
         */
        #[\Override]
        public function resolve(
            string $hostname,
            callable $completion,
            ?CancellationToken $token = null,
            ?RequestDeadline $deadline = null,
        ): int {
            expect($hostname)->toBe('example.test')
                ->and($token)->toBeNull()
                ->and($deadline)->toBeNull();

            return $this->loop->defer(function () use ($completion): void {
                $completion($this->addresses, null);
            });
        }
    };
    $racer = new HappyEyeballsDialer($loop, $numeric, $resolver, maxPending: 1);
    $completed = 0;
    try {
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $racer->connect('tcp://example.test:443', static function (?Connection $connection, ?Throwable $error) use (&$completed, $malformed): void {
                expect($connection)->toBeNull()
                    ->and($error)->toBeInstanceOf($malformed ? InvalidArgumentException::class : RuntimeException::class);
                ++$completed;
            }, new DialOptions(addressPolicy: new \Infocyph\Runwire\Network\OutboundAddressPolicy()));
            $loop->run();
            expect($racer->pendingCount())->toBe(0)
                ->and($racer->retirementPending())->toBeFalse()
                ->and($numeric->pendingCount())->toBe(0)
                ->and($loop->diagnostics()->timersActive)->toBe(0)
                ->and($loop->diagnostics()->writeWatchers)->toBe(0);
        }
        expect($completed)->toBe(2);
    } finally {
        $racer->close();
        $numeric->close();
    }
})->with([
    ['127.0.0.1', 1, false],
    ['::ffff:10.0.0.1', 1, false],
    ['not-an-ip', 1, true],
    ['8.8.8.8', 17, true],
]);
