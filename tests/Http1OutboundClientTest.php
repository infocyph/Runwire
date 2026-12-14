<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http1OutboundClient;
use Infocyph\Runwire\Http\Client\Http2OutboundClient;
use Infocyph\Runwire\Http\Client\HttpNegotiatingOutboundClient;
use Infocyph\Runwire\Interop\Psr\PsrMessageBridge;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use Nyholm\Psr7\Request;
use Throwable;


it('connects a real independent numeric TCP peer and streams H1 response with no hidden fallback', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $error);
    \PHPUnit\Framework\Assert::assertIsResource($listener);
    stream_set_blocking($listener, false);
    $address = stream_socket_get_name($listener, false);
    \PHPUnit\Framework\Assert::assertIsString($address);

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $dialer = new Dialer($loop);
    $hostDialer = new HappyEyeballsDialer($loop, $dialer, new AsyncDnsResolver($executor));
    $request = new ClientRequest(
        'GET',
        'http://' . $address . '/ready',
        protocol: new ClientProtocolPolicy(ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true),
    );
    $peer = null;
    $peerWatcher = null;
    $status = null;
    $body = '';
    $reusable = null;
    $failure = null;
    $acceptWatcher = $loop->onReadable($listener, static function () use ($listener, $loop, &$peer, &$peerWatcher): void {
        $accepted = stream_socket_accept($listener, 0);
        if (!is_resource($accepted)) {
            return;
        }
        stream_set_blocking($accepted, false);
        $peer = $accepted;
        $peerWatcher = $loop->onReadable($peer, static function ($stream, int $watcherId) use ($loop): void {
            $bytes = fread($stream, 8_192);
            if (is_string($bytes) && str_contains($bytes, "\r\n\r\n")) {
                $loop->cancel($watcherId);
                fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Length: 7\r\n\r\nready!!");
            }
        });
    });
    $watchdog = $loop->delay(1.0, static function () use ($loop): void {
        $loop->stop();
    });

    try {
        Http1OutboundClient::connect(
            $loop,
            $hostDialer,
            $request,
            static function (int $code) use (&$status): void {
                $status = $code;
            },
            static function (string $chunk) use (&$body): void {
                $body .= $chunk;
            },
            static function (?Connection $connection, ?Throwable $error) use (&$reusable, &$failure, $loop): void {
                $reusable = $connection;
                $failure = $error;
                $loop->stop();
            },
        );
        $loop->run();
        \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $reusable);
        expect($status)->toBe(200)
            ->and($body)->toBe('ready!!')
            ->and($failure)->toBeNull()
            ->and($reusable->isPoolIdleSafe())->toBeTrue();
    } finally {
        $loop->cancel($acceptWatcher);
        $loop->cancel($watchdog);
        if (is_int($peerWatcher)) {
            $loop->cancel($peerWatcher);
        }
        $reusable?->abort();
        $hostDialer->close();
        $dialer->close();
        $executor->close();
        if (is_resource($peer)) {
            fclose($peer);
        }
        fclose($listener);
    }

    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('rejects a pending PSR HTTP/1 destination without DNS, TCP or worker admission', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $resolver = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $protocol = new ClientProtocolPolicy(ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true);
    $pending = PsrMessageBridge::outboundRequest(new Request('GET', 'http://example.test/blocked'), $protocol);

    try {
        expect(fn() => Http1OutboundClient::connect(
            $loop, $resolver, $pending,
            static function (): void {}, static function (): void {}, static function (): void {},
        ))->toThrow(InvalidArgumentException::class, 'destination policy');
        expect($resolver->pendingCount())->toBe(0)
            ->and($numeric->pendingCount())->toBe(0)
            ->and($executor->diagnostics()['submitted'])->toBe(0);
    } finally {
        $resolver->close();
        $numeric->close();
        $executor->close();
    }
});

it('rolls back linked HTTP cancellation when the second token has no observer capacity', function (): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $requestSource = new CancellationSource();
    $dialSource = new CancellationSource();
    $ignore = static function (): void {};

    try {
        for ($i = 0; $i < 64; ++$i) {
            $dialSource->token()->onCancel($ignore);
        }
        $request = new ClientRequest('GET', 'http://localhost/', protocol: new ClientProtocolPolicy(
            ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true,
        ), cancellation: $requestSource->token());
        expect(fn() => Http1OutboundClient::connect(
            $loop, $racer, $request, $ignore, $ignore, $ignore,
            new DialOptions(cancellation: $dialSource->token()),
        ))->toThrow(\OverflowException::class);
        expect($requestSource->token()->subscriptionCount())->toBe(0)
            ->and($dialSource->token()->subscriptionCount())->toBe(64)
            ->and($executor->diagnostics()['submitted'])->toBe(0)
            ->and($racer->pendingCount())->toBe(0);
    } finally {
        $racer->close();
        $numeric->close();
        $executor->close();
        $requestSource->dispose();
        $dialSource->dispose();
    }
});

it('rejects the earliest expired request or dial deadline before any HTTP transport admission', function (string $client, bool $requestExpired): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $version = $client === 'h1' ? ProtocolVersion::HTTP_1_1 : ProtocolVersion::HTTP_2;
    $connect = match ($client) {
        'h1' => Http1OutboundClient::connect(...),
        'h2' => Http2OutboundClient::connect(...),
        default => HttpNegotiatingOutboundClient::connect(...),
    };
    /** @var \ArrayObject<int, Throwable|null> $errors */
    $errors = new \ArrayObject();

    try {
        $connect(
            $loop, $racer,
            new ClientRequest('GET', 'https://localhost/', protocol: new ClientProtocolPolicy($version, [$version]),
                deadline: $requestExpired ? new RequestDeadline(0) : RequestDeadline::unlimited()),
            static function (): void {},
            static function (): void {},
            static function (?Connection $connection, ?Throwable $error) use ($errors): void {
                expect($connection)->toBeNull();
                $errors[] = $error;
            },
            new DialOptions(deadline: $requestExpired ? RequestDeadline::unlimited() : new RequestDeadline(0)),
        );
        $loop->run();
        expect($errors)->toHaveCount(1);
        $failure = $errors[0] ?? null;
        \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $failure);
        expect($failure->reason)->toBe(CancellationReason::DEADLINE_EXCEEDED)
            ->and($racer->pendingCount())->toBe(0)
            ->and($numeric->pendingCount())->toBe(0)
            ->and($executor->diagnostics()['submitted'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $racer->close();
        $numeric->close();
        $executor->close();
    }
})->with([
    ['h1', true], ['h1', false], ['h2', true], ['h2', false], ['auto', true], ['auto', false],
]);

it('cancels queued HTTP DNS through either distinct token and releases both observers', function (bool $cancelRequest): void {
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 2);
    $numeric = new Dialer($loop);
    $racer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $requestSource = new CancellationSource();
    $dialSource = new CancellationSource();
    $errors = [];

    try {
        Http1OutboundClient::connect(
            $loop, $racer,
            new ClientRequest('GET', 'http://localhost/', protocol: new ClientProtocolPolicy(
                ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true,
            ), cancellation: $requestSource->token()),
            static function (): void {},
            static function (): void {},
            static function (?Connection $connection, ?Throwable $error) use (&$errors): void {
                expect($connection)->toBeNull();
                $errors[] = $error;
            },
            new DialOptions(cancellation: $dialSource->token()),
        );
        expect($racer->pendingCount())->toBe(1);
        ($cancelRequest ? $requestSource : $dialSource)->cancel(CancellationReason::SCOPE_FAILED);
        $loop->run();
        expect($errors)->toHaveCount(1);
        $failure = $errors[0] ?? null;
        \PHPUnit\Framework\Assert::assertInstanceOf(CancelledException::class, $failure);
        expect($failure->reason)->toBe(CancellationReason::SCOPE_FAILED)
            ->and($requestSource->token()->subscriptionCount())->toBe(0)
            ->and($dialSource->token()->subscriptionCount())->toBe(0)
            ->and($racer->pendingCount())->toBe(0)
            ->and($numeric->pendingCount())->toBe(0)
            ->and($executor->diagnostics()['workers'])->toBe(0)
            ->and($loop->diagnostics()->timersActive)->toBe(0);
    } finally {
        $racer->close();
        $numeric->close();
        $executor->close();
        $requestSource->dispose();
        $dialSource->dispose();
    }
})->with([true, false]);
