<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Closure;
use Infocyph\Runwire\Http\Client\ClientBodyReadyInterface;
use Infocyph\Runwire\Http\Client\ClientGzipResponse;
use Infocyph\Runwire\Http\Client\ClientGzipUpload;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Client\Http1ConnectedExchange;
use Infocyph\Runwire\Http\Client\Http2ConnectedExchange;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor;
use RuntimeException;
use Throwable;


it('produces a bounded gzip upload and releases a starved readiness registration', function (): void {
    $payload = str_repeat('bounded upload ', 640);
    $source = new class($payload) implements ClientBodyReadyInterface {
        /** @var Closure():void|null */
        private ?Closure $observer = null;

        private int $offset = 0;

        private bool $ready = false;

        public function __construct(private readonly string $payload) {}

        #[\Override]
        public function eof(): bool
        {
            return $this->offset === strlen($this->payload);
        }

        public function observing(): bool
        {
            return $this->observer !== null;
        }

        #[\Override]
        public function read(int $maxBytes = PHP_INT_MAX): string
        {
            if (!$this->ready) {
                return '';
            }
            $part = substr($this->payload, $this->offset, $maxBytes);
            $this->offset += strlen($part);

            return $part;
        }

        public function release(): void
        {
            $this->ready = true;
            $this->observer?->__invoke();
        }

        /**
         * @param callable():void $ready
         * @return Closure():void
         */
        #[\Override]
        public function subscribeReadable(callable $ready): Closure
        {
            $this->observer = $ready(...);

            return function (): void {
                $this->observer = null;
            };
        }

        #[\Override]
        public function trailers(): ?Headers
        {
            return null;
        }
    };
    $request = (new ClientRequest('POST', 'https://example.test/', body: $source))->withGzipBody();
    $upload = $request->body;
    \PHPUnit\Framework\Assert::assertInstanceOf(ClientGzipUpload::class, $upload);
    $notifications = 0;
    $unsubscribe = $upload->subscribeReadable(static function () use (&$notifications): void {
        ++$notifications;
    });
    expect($request->headers->first('content-encoding'))->toBe('gzip')
        ->and($upload->read(7))->toBe('')
        ->and($upload->eof())->toBeFalse();
    $source->release();
    expect($notifications)->toBe(1);
    $encoded = '';
    for ($turn = 0; $turn < 1_024 && !$upload->eof(); ++$turn) {
        $bytes = $upload->read(7);
        expect(strlen($bytes))->toBeLessThanOrEqual(7);
        $encoded .= $bytes;
    }
    expect($upload->eof())->toBeTrue()
        ->and(gzdecode($encoded))->toBe($payload);
    $upload->close();
    $unsubscribe();
    $unsubscribe();
    expect($source->observing())->toBeFalse();
});

it('decodes split and concatenated gzip members without publishing unverified terminal trailers', function (): void {
    $request = new ClientRequest('GET', 'https://example.test/');
    $received = '';
    $trailers = [];
    $response = new ClientGzipResponse(
        $request,
        static function (): void {},
        static function (string $bytes) use (&$received): void { $received .= $bytes; },
        static function (Headers $fields) use (&$trailers): void { $trailers[] = $fields->first('x-end'); },
    );
    $response->headers(200, Headers::fromArray(['content-encoding' => 'gzip']));
    $observer = $response->observer();
    $one = gzencode('first');
    $two = gzencode('second');
    \PHPUnit\Framework\Assert::assertIsString($one);
    \PHPUnit\Framework\Assert::assertIsString($two);
    foreach (str_split($one . $two, 1) as $byte) {
        $observer($byte);
    }
    expect($trailers)->toBe([])
        ->and(ClientResponseBodyObserver::complete($observer, Headers::fromArray(['x-end' => 'yes']), null))->toBeNull()
        ->and($received)->toBe('firstsecond')
        ->and($trailers)->toBe(['yes']);
});

it('rejects gzip expansion before delivering more than the configured output budget', function (int $total, int $turn): void {
    $received = 0;
    $response = new ClientGzipResponse(
        new ClientRequest('GET', 'https://example.test/'),
        static function (): void {},
        static function (string $bytes) use (&$received): void { $received += strlen($bytes); },
        static function (): void {},
        maxDecodedBytes: $total,
        maxDecodedTurnBytes: $turn,
    );
    $response->headers(200, Headers::fromArray(['content-encoding' => 'gzip']));
    $observer = $response->observer();
    $encoded = gzencode(str_repeat('a', 8_192));
    \PHPUnit\Framework\Assert::assertIsString($encoded);
    try {
        $observer($encoded);
        \PHPUnit\Framework\Assert::fail('Expected gzip output limit rejection.');
    } catch (RuntimeException $failure) {
        expect($received)->toBeLessThanOrEqual(min($total, $turn))
            ->and(ClientResponseBodyObserver::complete($observer, null, $failure))->toBe($failure);
    }
})->with([[128, 65_536], [65_536, 128]]);

it('preserves HTTP framing and makes gzip integrity part of real H1 and H2 terminal settlement', function (bool $h2, bool $truncated): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $reactor = new BatchOSwooleReactor();
    $loop = new SwooleLoop($reactor);
    $connection = new Connection($loop, $socket, negotiatedProtocol: $h2 ? 'h2' : null, encrypted: $h2);
    $request = $h2
        ? new ClientRequest('GET', 'https://example.test/')
        : new ClientRequest('GET', 'http://example.test/', protocol: new ClientProtocolPolicy(
            ProtocolVersion::HTTP_1_1, [ProtocolVersion::HTTP_1_1], allowPlaintext: true,
        ));
    $encoded = gzencode('decoded payload');
    \PHPUnit\Framework\Assert::assertIsString($encoded);
    $wireBody = $truncated ? substr($encoded, 0, -4) : $encoded;
    $actual = '';
    $length = null;
    $results = [];
    $response = new ClientGzipResponse(
        $request,
        static function (int $status, Headers $headers) use (&$length): void {
            expect($status)->toBe(200);
            $length = $headers->first('content-length');
        },
        static function (string $bytes) use (&$actual): void { $actual .= $bytes; },
        static function (): void {},
    );
    $completion = static function (?Connection $returned, ?Throwable $failure) use (&$results): void {
        $results[] = [$returned, $failure];
    };
    $exchange = $h2
        ? new Http2ConnectedExchange($loop, $connection, $request, $response->headers(...), $response->observer(), $completion)
        : new Http1ConnectedExchange($loop, $connection, $request, $response->headers(...), $response->observer(), $completion);

    try {
        $exchange->start();
        if ($h2) {
            $settings = FrameWriter::encode(FrameWriter::settings());
            expect(fwrite($peer, $settings))->toBe(strlen($settings))
                ->and($reactor->fireReadable($socket))->toBeTrue();
            $head = (new Encoder())->encode([[':status', '200'], ['content-encoding', 'gzip'], ['content-length', (string) strlen($wireBody)]]);
            $wire = FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x4, 1, $head))
                . FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, 1, $wireBody));
        } else {
            $wire = "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($wireBody) . "\r\n\r\n" . $wireBody;
        }
        expect(fwrite($peer, $wire))->toBe(strlen($wire))
            ->and($reactor->fireReadable($socket))->toBeTrue()
            ->and($results)->toHaveCount(1)
            ->and($length)->toBe((string) strlen($wireBody));
        if ($truncated) {
            expect($results[0][1])->toBeInstanceOf(RuntimeException::class)
                ->and($results[0][0])->toBeNull();
        } else {
            expect($results[0][1])->toBeNull()
                ->and($actual)->toBe('decoded payload');
        }
    } finally {
        $exchange->close();
        $connection->abort();
        fclose($peer);
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([[false, false], [false, true], [true, false], [true, true]]);

it('rejects corrupted gzip checksums and trailing nonmember data', function (bool $corrupt): void {
    $response = new ClientGzipResponse(
        new ClientRequest('GET', 'https://example.test/'),
        static function (): void {},
        static function (): void {},
        static function (): void {},
    );
    $response->headers(200, Headers::fromArray(['content-encoding' => 'gzip']));
    $observer = $response->observer();
    $encoded = gzencode('verify member footer');
    \PHPUnit\Framework\Assert::assertIsString($encoded);
    if ($corrupt) {
        $encoded[strlen($encoded) - 8] = chr(ord($encoded[strlen($encoded) - 8]) ^ 1);
    } else {
        $encoded .= 'invalid trailing bytes';
    }
    expect(fn() => $observer($encoded))->toThrow(RuntimeException::class);
})->with([false, true]);

it('rejects ambiguous codings and permits a metadata-only gzip HEAD response', function (): void {
    $request = new ClientRequest('GET', 'https://example.test/');
    $response = new ClientGzipResponse($request, static function (): void {}, static function (): void {}, static function (): void {});
    expect(fn() => $response->headers(200, Headers::fromArray(['content-encoding' => ['gzip', 'identity']])))->toThrow(RuntimeException::class);
    $head = new ClientGzipResponse(
        new ClientRequest('HEAD', 'https://example.test/'),
        static function (): void {},
        static function (): void {},
        static function (): void {},
    );
    $head->headers(200, Headers::fromArray(['content-encoding' => 'gzip', 'content-length' => '150']));
    expect(ClientResponseBodyObserver::complete($head->observer(), null, null))->toBeNull();
});
