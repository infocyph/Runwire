<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Closure;
use Infocyph\Runwire\Http\Client\ClientBodyReadyInterface;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientStreamingBody;
use Infocyph\Runwire\Http\Client\Http1ConnectedExchange;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Throwable;


it('resumes a temporarily starved upload without reactor spinning or retaining socket ownership', function (bool $automatic, bool $shared): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$clientSocket, $serverSocket] = $pair;
    stream_set_blocking($serverSocket, false);

    $source = new class implements ClientBodyReadyInterface {
        /** @var Closure():void|null */
        private ?Closure $observer = null;
        private bool $ready = false;

        private bool $sent = false;

        #[\Override]
        public function eof(): bool
        {
            return $this->sent;
        }

        #[\Override]
        public function read(int $maxBytes = PHP_INT_MAX): string
        {
            if (!$this->ready || $this->sent) {
                return '';
            }
            $this->sent = true;

            return substr('fragment', 0, $maxBytes);
        }

        public function release(bool $notify): void
        {
            $this->ready = true;
            if ($notify) {
                $this->observer?->__invoke();
            }
        }

        /** @return Closure():void */
        #[\Override]
        public function subscribeReadable(callable $ready): Closure
        {
            $this->observer = $ready(...);

            return function (): void {
                $this->observer = null;
            };
        }

        public function observing(): bool
        {
            return $this->observer !== null;
        }

        #[\Override]
        public function trailers(): ?Headers
        {
            return null;
        }
    };

    $loop = new SelectLoop();
    $connection = new Connection($loop, $clientSocket);
    $bodySource = $shared ? new StreamingRequestBody(2, 4, 64, static function (): void {}) : null;
    $request = new ClientRequest(
        'POST',
        'http://example.test/slow',
        body: $bodySource === null ? $source : new ClientStreamingBody($bodySource),
        protocol: new ClientProtocolPolicy(
            ProtocolVersion::HTTP_1_1,
            [ProtocolVersion::HTTP_1_1],
            allowPlaintext: true,
        ),
    );
    $receivedWire = '';
    $headers = null;
    $body = '';
    $completed = null;
    $failure = null;
    $resumed = false;
    $watcher = $loop->onReadable($serverSocket, static function ($stream, int $watcherId) use (
        $loop,
        &$receivedWire,
    ): void {
        $chunk = fread($stream, 8_192);
        if (is_string($chunk)) {
            $receivedWire .= $chunk;
        }
        if (!str_contains($receivedWire, "0\r\n\r\n")) {
            return;
        }
        $loop->cancel($watcherId);
        fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
    });
    $timeout = $loop->delay(1.0, static function () use ($loop): void {
        $loop->stop();
    });
    $exchange = new Http1ConnectedExchange(
        $loop,
        $connection,
        $request,
        static function (int $status) use (&$headers): void {
            $headers = $status;
        },
        static function (string $chunk) use (&$body): void {
            $body .= $chunk;
        },
        static function (?Connection $reusable, ?Throwable $error) use (&$completed, &$failure, $loop): void {
            $completed = $reusable;
            $failure = $error;
            $loop->stop();
        },
    );
    $releaseTimer = $loop->delay(0.01, static function () use ($source, $bodySource, $exchange, $automatic, &$resumed): void {
        $resumed = true;
        if ($bodySource !== null) {
            $bodySource->push('fragment');
            $bodySource->finish();

            return;
        }
        $source->release($automatic);
        if (!$automatic) {
            $exchange->resumeUpload();
        }
    });

    try {
        $exchange->start();
        $loop->run();
        expect($resumed)->toBeTrue()
            ->and($receivedWire)->toContain("8\r\nfragment\r\n0\r\n\r\n")
            ->and($headers)->toBe(200)
            ->and($body)->toBe('ok')
            ->and($failure)->toBeNull()
            ->and($completed)->toBe($connection)
            ->and($connection->isPoolIdleSafe())->toBeTrue()
            ->and($bodySource?->eof() ?? true)->toBeTrue()
            ->and($source->observing())->toBeFalse();
    } finally {
        $loop->cancel($releaseTimer);
        $loop->cancel($watcher);
        $loop->cancel($timeout);
        $exchange->close();
        $connection->abort();
        fclose($serverSocket);
    }

    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([[true, false], [false, false], [true, true]]);
