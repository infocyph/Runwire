<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\Http1\Http1ResponseWriter;
use Infocyph\Runwire\Http\Http2\Http2ResponseWriter;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Http\Internal\ResponseSemantics;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;

it('ends suppressed HTTP/2 responses without matching representation Content-Length', function (string $method, int $status): void {
    $data = [];
    $writer = new Http2ResponseWriter(
        $method,
        static fn(): WriteResult => new WriteResult(WriteState::ACCEPTED, 0),
        static function (string $chunk, bool $end) use (&$data): WriteResult {
            $data[] = [$chunk, $end];

            return new WriteResult(WriteState::ACCEPTED, 0);
        },
        static function (): void {},
        static function (): void {},
    );

    $writer->start($status, Headers::fromArray(['content-length' => '4']));
    $writer->end();

    expect($data)->toBe([['', true]])
        ->and($writer->isEnded())->toBeTrue();
})->with([
    ['HEAD', 200],
    ['GET', 304],
]);

it('suppresses HTTP 205 content and rejects informational final responses', function (): void {
    $chunks = [];
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (string $chunk) use (&$chunks): void {
            $chunks[] = $chunk;
        },
        static function (): void {},
        64,
    );

    $writer->start(205, new Headers([new HeaderField('content-length', '0')]));
    $writer->end('hidden');

    $informational = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function (): void {},
        64,
    );

    expect($chunks)->toBe([])
        ->and(fn() => $informational->start(103))->toThrow(InvalidArgumentException::class);
});

it('rejects non-zero Content-Length on HTTP 205 responses', function (): void {
    $writer = new Http2ResponseWriter(
        'GET',
        static fn(): WriteResult => new WriteResult(WriteState::ACCEPTED, 0),
        static fn(): WriteResult => new WriteResult(WriteState::ACCEPTED, 0),
        static function (): void {},
        static function (): void {},
    );

    expect(fn() => $writer->start(205, Headers::fromArray(['content-length' => '1'])))
        ->toThrow(InvalidArgumentException::class);
});

it('preserves response framing semantics through the canonical decimal parser', function (): void {
    expect(ResponseSemantics::contentLength(new Headers()))->toBeNull()
        ->and(ResponseSemantics::contentLength(new Headers([
            new HeaderField('content-length', '000'),
            new HeaderField('content-length', '0'),
        ])))->toBe(0)
        ->and(ResponseSemantics::contentLength(Headers::fromArray(['content-length' => (string) PHP_INT_MAX])))
        ->toBe(PHP_INT_MAX);
    expect(fn() => ResponseSemantics::contentLength(new Headers([
        new HeaderField('content-length', '1'),
        new HeaderField('content-length', '2'),
    ])))->toThrow(InvalidArgumentException::class, 'Conflicting response Content-Length fields are forbidden.')
        ->and(fn() => ResponseSemantics::contentLength(Headers::fromArray(['content-length' => '1e2'])))
        ->toThrow(InvalidArgumentException::class, 'Invalid response Content-Length.')
        ->and(fn() => ResponseSemantics::contentLength(Headers::fromArray(['content-length' => PHP_INT_MAX . '0'])))
        ->toThrow(InvalidArgumentException::class, 'Response Content-Length exceeds platform integer range.');
});

it('rejects identical malformed response framing across all writers without committing output', function (string $first, ?string $second, string $message): void {
    $values = $second === null ? [$first] : [$first, $second];
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    [$stream, $peer] = $pair;
    $connection = new Connection(new SelectLoop(), $stream);
    $accepted = static fn(): WriteResult => new WriteResult(WriteState::ACCEPTED, 0);
    $noop = static function (): void {};
    $writers = [
        new Http1ResponseWriter($connection, new Http1Limits(), 'GET', true, $noop),
        new Http2ResponseWriter('GET', $accepted, $accepted, $noop, $noop),
        new CallbackResponseWriter($noop, $noop, $noop, 64),
    ];

    try {
        foreach ($writers as $writer) {
            expect(fn() => $writer->start(200, Headers::fromArray(['content-length' => $values])))
                ->toThrow(InvalidArgumentException::class, $message)
                ->and($writer->isStarted())->toBeFalse();
            expect($writer->start(200, Headers::fromArray(['content-length' => ['01', '1']]))->accepted())->toBeTrue()
                ->and($writer->end('x')->accepted())->toBeTrue();
        }
    } finally {
        $connection->abort();
        fclose($peer);
    }
})->with([
    'conflict' => ['1', '2', 'Conflicting response Content-Length fields are forbidden.'],
    'invalid' => ['1e2', null, 'Invalid response Content-Length.'],
    'overflow' => [PHP_INT_MAX . '0', null, 'Response Content-Length exceeds platform integer range.'],
]);
