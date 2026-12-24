<?php

declare(strict_types=1);


namespace Infocyph\Runwire\Tests;

require_once __DIR__ . '/Support/SocketFixture.php';


use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Client\ClientDestinationPolicy;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRedirectRetryPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Client\Http1PolicyClient;
use Infocyph\Runwire\Http\Client\HttpPolicyClient;
use Infocyph\Runwire\Http\Client\HttpSessionManager;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use RuntimeException;
use Throwable;


it('follows one bounded independent H1 redirect without forwarding cross-origin credentials', function (bool $negotiated, bool $pooled): void {
    $first = stream_socket_server('tcp://127.0.0.1:0', $code, $reason);
    $second = stream_socket_server('tcp://127.0.0.1:0', $code, $reason);
    \PHPUnit\Framework\Assert::assertIsResource($first);
    \PHPUnit\Framework\Assert::assertIsResource($second);
    stream_set_blocking($first, false);
    stream_set_blocking($second, false);
    $firstAddress = stream_socket_get_name($first, false);
    $secondAddress = stream_socket_get_name($second, false);
    \PHPUnit\Framework\Assert::assertIsString($firstAddress);
    \PHPUnit\Framework\Assert::assertIsString($secondAddress);

    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $servers = [];
    $peerWatchers = [];
    $requests = ['first' => '', 'second' => ''];
    $statuses = [];
    $body = '';
    $trailers = [];
    $completed = null;
    $failed = null;

    $register = static function (mixed $listener, string $name) use (
        $loop,
        &$servers,
        &$peerWatchers,
        &$requests,
        $secondAddress,
    ): int {
        \PHPUnit\Framework\Assert::assertIsResource($listener);
        return $loop->onReadable($listener, static function ($stream) use (
            $loop,
            $name,
            &$servers,
            &$peerWatchers,
            &$requests,
            $secondAddress,
        ): void {
            $peer = stream_socket_accept($stream, 0);
            if (!is_resource($peer)) {
                return;
            }
            stream_set_blocking($peer, false);
            $servers[] = $peer;
            $peerWatchers[] = $loop->onReadable($peer, static function ($client, int $id) use (
                $loop,
                $name,
                &$requests,
                $secondAddress,
            ): void {
                $chunk = fread($client, 8_192);
                if (is_string($chunk)) {
                    $requests[$name] .= $chunk;
                }
                if (!str_contains($requests[$name], "\r\n\r\n")) {
                    return;
                }
                $loop->cancel($id);
                if ($name === 'first') {
                    fwrite($client, "HTTP/1.1 302 Found\r\n"
                        . 'Location: http://' . $secondAddress . "/new\r\n"
                        . "Transfer-Encoding: chunked\r\n\r\n4\r\nskip\r\n0\r\nx-end: hidden\r\n\r\n");

                    return;
                }
                fwrite($client, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n4\r\ndone\r\n0\r\nx-end: final\r\n\r\n");
            });
        });
    };

    $listenerA = $register($first, 'first');
    $listenerB = $register($second, 'second');
    $watchdog = $loop->delay(2.0, static function () use ($loop): void {
        $loop->stop();
    });
    $request = new ClientRequest(
        'GET',
        'http://' . $firstAddress . '/original',
        Headers::fromArray([
            'authorization' => 'Bearer private',
            'cookie' => 'session=confidential',
            'x-tenant' => 'sensitive',
            'accept' => 'text/plain',
        ]),
        protocol: new ClientProtocolPolicy(
            ProtocolVersion::HTTP_1_1,
            [ProtocolVersion::HTTP_1_1],
            allowPlaintext: true,
            destinationPolicy: new ClientDestinationPolicy([
                'http://' . $firstAddress . '/original',
                'http://' . $secondAddress . '/new',
            ]),
        ),
    );
    $manager = $pooled ? new HttpSessionManager($loop, $dialer) : null;
    $manager?->register('policy', 'http://' . $firstAddress, ProtocolVersion::HTTP_1_1, 1);
    $manager?->register('policy', 'http://' . $secondAddress, ProtocolVersion::HTTP_1_1, 1);
    $clientClass = $negotiated ? HttpPolicyClient::class : Http1PolicyClient::class;
    $client = new $clientClass(
        $loop,
        $dialer,
        $request,
        new ClientRedirectRetryPolicy(maxRedirects: 1, maxRetries: 0, allowCrossOrigin: true),
        static function (int $status) use (&$statuses): void {
            $statuses[] = $status;
        },
        new ClientResponseBodyObserver(
            static function (string $chunk) use (&$body): void {
                $body .= $chunk;
            },
            static function (Headers $fields) use (&$trailers): void {
                $trailers[] = $fields->first('x-end');
            },
        ),
        static function (?Connection $connection, ?Throwable $error) use (&$completed, &$failed, $loop): void {
            $completed = $connection;
            $failed = $error;
            $loop->stop();
        },
    );

    try {
        if ($manager !== null && $client instanceof HttpPolicyClient) {
            $client->startPooled($manager, 'policy');
        } else {
            $client->start();
        }
        $loop->run();
        expect($failed)->toBeNull()
            ->and($statuses)->toBe([200])
            ->and($body)->toBe('done')
            ->and($trailers)->toBe(['final'])
            ->and($requests['first'])->toContain('authorization: Bearer private')
            ->and($requests['first'])->toContain('cookie: session=confidential')
            ->and($requests['second'])->toContain('GET /new HTTP/1.1')
            ->and(strtolower($requests['second']))->not->toContain('authorization:')
            ->and(strtolower($requests['second']))->not->toContain('cookie:')
            ->and(strtolower($requests['second']))->not->toContain('x-tenant:');
        if ($pooled) {
            expect($completed)->toBeNull();
        } else {
            \PHPUnit\Framework\Assert::assertInstanceOf(Connection::class, $completed);
            expect($completed->isPoolIdleSafe())->toBeTrue();
        }
    } finally {
        $manager?->close();
        $completed?->abort();
        $loop->cancel($watchdog);
        $loop->cancel($listenerA);
        $loop->cancel($listenerB);
        foreach ($peerWatchers as $id) {
            $loop->cancel($id);
        }
        foreach ($servers as $peer) {
            \Infocyph\Runwire\Tests\Support\closeSocket($peer);
        }
        $dialer->close();
        $numeric->close();
        $executor->close();
        fclose($first);
        fclose($second);
    }

    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([[false, false], [true, false], [true, true]]);

it('retries only an empty transient disconnect and preserves terminal response framing', function (string $response, ?int $expectedStatus, string $expectedBody, bool $pooled): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $reason);
    \PHPUnit\Framework\Assert::assertIsResource($listener);
    stream_set_blocking($listener, false);
    $address = stream_socket_get_name($listener, false);
    \PHPUnit\Framework\Assert::assertIsString($address);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $peers = [];
    $watchers = [];
    $attempts = 0;
    $statuses = [];
    $body = '';
    $completed = 0;
    $failure = null;
    $accept = $loop->onReadable($listener, static function ($stream) use ($loop, &$peers, &$watchers, &$attempts, $response): void {
        $peer = stream_socket_accept($stream, 0);
        if (!is_resource($peer)) {
            return;
        }
        ++$attempts;
        $reply = $response === '' && $attempts === 2
            ? "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: close\r\n\r\ndone"
            : $response;
        $peers[] = $peer;
        stream_set_blocking($peer, false);
        $request = '';
        $watchers[] = $loop->onReadable($peer, static function ($socket, int $id) use ($loop, &$request, $reply): void {
            $chunk = fread($socket, 8_192);
            if (is_string($chunk)) {
                $request .= $chunk;
            }
            if (!str_contains($request, "\r\n\r\n")) {
                return;
            }
            $loop->cancel($id);
            expect($request)->toStartWith('GET /retry-after-head HTTP/1.1');
            if ($reply !== '') {
                fwrite($socket, $reply);
            }
            stream_socket_shutdown($socket, STREAM_SHUT_WR);
        });
    });
    $watchdog = $loop->delay(2.0, static fn() => $loop->stop());
    $manager = $pooled ? new HttpSessionManager($loop, $dialer) : null;
    $manager?->register('policy', 'http://' . $address, ProtocolVersion::HTTP_1_1, 1);
    $clientClass = $pooled ? HttpPolicyClient::class : Http1PolicyClient::class;
    $client = new $clientClass(
        $loop, $dialer,
        new ClientRequest('GET', 'http://' . $address . '/retry-after-head', protocol: new ClientProtocolPolicy(
            ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true,
        )),
        new ClientRedirectRetryPolicy(maxRetries: 1),
        static function (int $status) use (&$statuses): void { $statuses[] = $status; },
        static function (string $bytes) use (&$body): void { $body .= $bytes; },
        static function (?Connection $connection, ?Throwable $error) use (&$completed, &$failure, $loop): void {
            ++$completed;
            $failure = $error;
            $connection?->abort();
            $loop->stop();
        },
    );
    try {
        if ($manager !== null && $client instanceof HttpPolicyClient) {
            $client->startPooled($manager, 'policy');
        } else {
            $client->start();
        }
        $loop->run();
        expect($attempts)->toBe($response === '' ? 2 : 1)
            ->and($completed)->toBe(1)
            ->and($statuses)->toBe($expectedStatus === null ? [] : [$expectedStatus])
            ->and($body)->toBe($expectedBody)
            ->and($dialer->pendingCount())->toBe(0)
            ->and($numeric->pendingCount())->toBe(0);
        if ($response === '') {
            expect($failure)->toBeNull();
        } else {
            expect($failure)->toBeInstanceOf(RuntimeException::class);
        }
    } finally {
        $manager?->close();
        $loop->cancel($watchdog);
        $loop->cancel($accept);
        foreach ($watchers as $id) {
            $loop->cancel($id);
        }
        foreach ($peers as $peer) {
            \Infocyph\Runwire\Tests\Support\closeSocket($peer);
        }
        $dialer->close();
        $numeric->close();
        $executor->close();
        fclose($listener);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([
    ["HTTP/1.1 200 OK\r\nContent-Length: 10\r\nConnection: close\r\n\r\npart", 200, 'part', false],
    ["HTTP/1.1 200 OK\r\nContent-Length: 10\r\nTransfer-Encoding: chunked\r\n\r\n", null, '', false],
    ["HTTP/1.1 20", null, '', false],
    ['', 200, 'done', false],
    ["HTTP/1.1 200 OK\r\nContent-Length: 10\r\nConnection: close\r\n\r\npart", 200, 'part', true],
    ["HTTP/1.1 200 OK\r\nContent-Length: 10\r\nTransfer-Encoding: chunked\r\n\r\n", null, '', true],
    ["HTTP/1.1 20", null, '', true],
    ['', 200, 'done', true],
]);

it('replays only an admitted Retry-After response and releases waiting ownership on cancellation', function (string $hint, bool $cancel, int $expectedAttempts, ?int $expectedStatus, bool $pooled): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $reason);
    \PHPUnit\Framework\Assert::assertIsResource($listener);
    stream_set_blocking($listener, false);
    $address = stream_socket_get_name($listener, false);
    \PHPUnit\Framework\Assert::assertIsString($address);
    $loop = new SelectLoop();
    $executor = new ProcessExecutor($loop, 1, 1);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $source = new \Infocyph\Runwire\CancellationSource();
    $peers = [];
    $watchers = [];
    $attempts = 0;
    $statuses = [];
    $body = '';
    $completed = 0;
    $failure = null;
    $cancelTimer = null;
    $accept = $loop->onReadable($listener, static function ($stream) use ($loop, $source, &$peers, &$watchers, &$attempts, &$cancelTimer, $hint, $cancel): void {
        $peer = stream_socket_accept($stream, 0);
        if (!is_resource($peer)) {
            return;
        }
        ++$attempts;
        $reply = $attempts === 1
            ? "HTTP/1.1 503 Service Unavailable\r\nRetry-After: {$hint}\r\nContent-Length: 4\r\nConnection: close\r\n\r\nwait"
            : "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: close\r\n\r\ndone";
        $peers[] = $peer;
        stream_set_blocking($peer, false);
        $request = '';
        $watchers[] = $loop->onReadable($peer, static function ($socket, int $id) use ($loop, $source, &$request, &$cancelTimer, $reply, $cancel): void {
            $chunk = fread($socket, 8_192);
            if (is_string($chunk)) {
                $request .= $chunk;
            }
            if (!str_contains($request, "\r\n\r\n")) {
                return;
            }
            $loop->cancel($id);
            fwrite($socket, $reply);
            stream_socket_shutdown($socket, STREAM_SHUT_WR);
            if ($cancel) {
                $cancelTimer = $loop->delay(0.05, static function () use ($source): void {
                    $source->cancel(\Infocyph\Runwire\Runtime\Enum\CancellationReason::HOST_CANCELLED);
                });
            }
        });
    });
    $watchdog = $loop->delay(3.0, static fn() => $loop->stop());
    $manager = $pooled ? new HttpSessionManager($loop, $dialer) : null;
    $manager?->register('policy', 'http://' . $address, ProtocolVersion::HTTP_1_1, 1);
    $client = new HttpPolicyClient(
        $loop, $dialer,
        new ClientRequest('GET', 'http://' . $address . '/retry-after', protocol: new ClientProtocolPolicy(
            ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true,
        ), cancellation: $source->token(), deadline: \Infocyph\Runwire\RequestDeadline::afterSeconds(2.0, hrtime(true))),
        new ClientRedirectRetryPolicy(maxRetries: 1),
        static function (int $status) use (&$statuses): void { $statuses[] = $status; },
        static function (string $bytes) use (&$body): void { $body .= $bytes; },
        static function (?Connection $connection, ?Throwable $error) use (&$completed, &$failure, $loop): void {
            ++$completed;
            $failure = $error;
            $connection?->abort();
            $loop->stop();
        },
        maxRetryAfterSeconds: 1,
    );
    try {
        if ($manager !== null) {
            $client->startPooled($manager, 'policy');
        } else {
            $client->start();
        }
        $loop->run();
        expect($attempts)->toBe($expectedAttempts)
            ->and($completed)->toBe(1)
            ->and($statuses)->toBe($expectedStatus === null ? [] : [$expectedStatus])
            ->and($body)->toBe(match ($expectedStatus) { 200 => 'done', 503 => 'wait', default => '' })
            ->and($source->token()->subscriptionCount())->toBe(0);
        if ($cancel) {
            expect($failure)->toBeInstanceOf(\Infocyph\Runwire\Exception\CancelledException::class);
        } else {
            expect($failure)->toBeNull();
        }
    } finally {
        $manager?->close();
        if ($cancelTimer !== null) {
            $loop->cancel($cancelTimer);
        }
        $loop->cancel($watchdog);
        $loop->cancel($accept);
        foreach ($watchers as $id) {
            $loop->cancel($id);
        }
        foreach ($peers as $peer) {
            \Infocyph\Runwire\Tests\Support\closeSocket($peer);
        }
        $dialer->close();
        $numeric->close();
        $executor->close();
        $source->dispose();
        fclose($listener);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([
    ['0', false, 2, 200, false],
    ['1', true, 1, null, false],
    ['2', false, 1, 503, false],
    ['invalid', false, 1, 503, false],
    ['0', false, 2, 200, true],
    ['1', true, 1, null, true],
    ['2', false, 1, 503, true],
    ['invalid', false, 1, 503, true],
]);
