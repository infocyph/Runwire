<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientMultiplexSession;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Interop\Psr\PsrMessageBridge;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameParser;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use InvalidArgumentException;
use Nyholm\Psr7\Request;
use RuntimeException;
use Throwable;

it('shares one H2 preface and HPACK decoder across simultaneously live response streams', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase01(): void
{
    $session = new Http2ClientMultiplexSession(2);
    expect(str_starts_with($session->start(), Http2Connection::CLIENT_PREFACE))->toBeTrue()
        ->and(fn() => $session->request(
            new ClientRequest('GET', 'https://example.test/a'),
            static function (): void {},
            static function (): void {},
            static function (): void {},
        ))->toThrow(RuntimeException::class, 'admission');

    $ack = (new FrameParser())->push($session->receive(FrameWriter::settings()));
    expect($ack)->toHaveCount(1)
        ->and($ack[0]->knownType())->toBe(FrameType::SETTINGS)
        ->and($ack[0]->hasFlag(0x1))->toBeTrue();

    $codes = [];
    $bodies = [];
    $completions = [];
    $request = static function (string $path) use ($session, &$codes, &$bodies, &$completions): array {
        return $session->request(
            new ClientRequest('GET', 'https://example.test/' . $path),
            static function (int $status) use (&$codes, $path): void { $codes[$path] = $status; },
            static function (string $bytes) use (&$bodies, $path): void { $bodies[$path] = ($bodies[$path] ?? '') . $bytes; },
            static function (?Throwable $error) use (&$completions, $path): void { $completions[$path][] = $error; },
        );
    };
    $one = $request('one');
    $three = $request('three');
    expect($one['stream'])->toBe(1)
        ->and($three['stream'])->toBe(3)
        ->and($session->activeCount())->toBe(2);
    expect(fn() => $request('overflow'))->toThrow(RuntimeException::class, 'admission');

    $encoder = new Encoder();
    $headOne = $encoder->encode([[':status', '200'], ['x-dynamic', 'same']]);
    $headThree = $encoder->encode([[':status', '200'], ['x-dynamic', 'same']]);
    $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 1, $headOne));
    $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 3, $headThree));
    $credits = (new FrameParser())->push($session->receive(new Frame(FrameType::DATA->value, 0, 1, 'part')));
    expect($credits)->toHaveCount(2)
        ->and($credits[0]->streamId)->toBe(0)
        ->and($credits[1]->streamId)->toBe(1);
    $finalCredit = (new FrameParser())->push($session->receive(new Frame(FrameType::DATA->value, 0x1, 3, 'three')));
    expect($finalCredit)->toHaveCount(1)->and($finalCredit[0]->streamId)->toBe(0);
    expect($session->activeCount())->toBe(1);
    $session->receive(new Frame(FrameType::DATA->value, 0x1, 1, 'one'));
    expect($session->activeCount())->toBe(0)
        ->and($codes)->toBe(['one' => 200, 'three' => 200])
        ->and($bodies)->toBe(['one' => 'partone', 'three' => 'three'])
        ->and($completions['one'])->toBe([null])
        ->and($completions['three'])->toBe([null]);
}

it('isolates peer RST and client cancellation while rejecting unsafe late frames', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase02();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase02(): void
{
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $failures = [];
    foreach (['a', 'b'] as $path) {
        $session->request(
            new ClientRequest('GET', 'https://example.test/' . $path),
            static function (): void {},
            static function (): void {},
            static function (?Throwable $error) use (&$failures, $path): void { $failures[$path][] = $error; },
        );
    }
    $reset = (new FrameParser())->push($session->cancel(1));
    $firstFailure = $failures['a'][0] ?? throw new RuntimeException('HTTP/2 client cancellation callback was not delivered.');
    \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $firstFailure);
    expect($reset)->toHaveCount(1)
        ->and($reset[0]->knownType())->toBe(FrameType::RST_STREAM)
        ->and($reset[0]->streamId)->toBe(1)
        ->and($session->activeCount())->toBe(1);
    $lateCredit = (new FrameParser())->push($session->receive(new Frame(FrameType::DATA->value, 0x1, 1, 'late')));
    expect($lateCredit)->toHaveCount(1)->and($lateCredit[0]->streamId)->toBe(0);
    expect(fn() => $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 1, 'x')))
        ->toThrow(RuntimeException::class, 'unknown');

    $session->receive(new Frame(FrameType::RST_STREAM->value, 0, 3, pack('N', ErrorCode::CANCEL->value)));
    $secondFailure = $failures['b'][0] ?? throw new RuntimeException('HTTP/2 peer reset callback was not delivered.');
    expect($session->activeCount())->toBe(0);
    \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $secondFailure);
    $session->close();
    $firstCompletions = runwireH2Completions($failures, 'a');
    $secondCompletions = runwireH2Completions($failures, 'b');
    expect($firstCompletions)->toHaveCount(1)
        ->and($secondCompletions)->toHaveCount(1);
}

it('rejects cross-origin requests, invalid continuation interleaving and unaccepted GOAWAY streams', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase03();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase03(): void
{
    $session = new Http2ClientMultiplexSession(3);
    $session->start();
    $session->receive(FrameWriter::settings());
    $failed = [];
    $request = static function (string $uri) use ($session, &$failed): array {
        return $session->request(
            new ClientRequest('GET', $uri),
            static function (): void {},
            static function (): void {},
            static function (?Throwable $error) use (&$failed): void { $failed[] = $error; },
        );
    };
    $request('https://example.test/one');
    expect(fn() => $request('https://another.test/other'))
        ->toThrow(InvalidArgumentException::class, 'verified origin');
    $request('https://example.test/two');
    $session->receive(new Frame(FrameType::HEADERS->value, 0, 1, ''));
    expect(fn() => $session->receive(new Frame(FrameType::DATA->value, 0, 3, 'x')))
        ->toThrow(RuntimeException::class, 'CONTINUATION');
    $session->receive(new Frame(FrameType::CONTINUATION->value, 0x4, 1, (new Encoder())->encode([[':status', '204']])));
    $session->receive(FrameWriter::goAway(1, ErrorCode::NO_ERROR));
    expect($failed)->toHaveCount(1)
        ->and($failed[0])->toBeInstanceOf(RuntimeException::class);
    expect(fn() => $request('https://example.test/three'))
        ->toThrow(RuntimeException::class, 'admission');
    $session->receive(new Frame(FrameType::DATA->value, 0x1, 1));
    expect($session->activeCount())->toBe(0);
}

it('bounds H2 stream admission before state allocation', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase04();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase04(): void
{
    expect(fn() => new Http2ClientMultiplexSession(0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Http2ClientMultiplexSession(33))->toThrow(InvalidArgumentException::class);
}

it('honors an independent peer SETTINGS concurrency limit across sequential streams', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase05();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase05(): void
{
    $session = new Http2ClientMultiplexSession(4);
    $session->start();
    $session->receive(FrameWriter::settings([\Infocyph\Runwire\Http\Http2\PeerSettings::MAX_CONCURRENT_STREAMS => 1]));
    $request = static function () use ($session): array {
        return $session->request(
            new ClientRequest('GET', 'https://example.test/limit'),
            static function (): void {},
            static function (): void {},
            static function (): void {},
        );
    };
    expect($request()['stream'])->toBe(1);
    expect(fn() => $request())->toThrow(RuntimeException::class, 'admission');
    $session->receive(new Frame(
        FrameType::HEADERS->value,
        0x5,
        1,
        (new Encoder())->encode([[':status', '204']]),
    ));
    expect($session->activeCount())->toBe(0)
        ->and($request()['stream'])->toBe(3);
}

it('drains 64 canceled H2 streams and peer resets without orphaning live requests', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase06();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase06(): void
{
    $session = new Http2ClientMultiplexSession(1);
    $session->start();
    $session->receive(FrameWriter::settings());
    $completed = 0;
    for ($index = 0; $index < 64; ++$index) {
        $exchange = $session->request(
            new ClientRequest('GET', 'https://example.test/churn/' . $index),
            static function (): void {},
            static function (): void {},
            static function (?Throwable $error) use (&$completed): void {
                \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
                ++$completed;
            },
        );
        $streamId = $exchange['stream'];
        $reset = (new FrameParser())->push($session->cancel($streamId));
        expect($reset)->toHaveCount(1)
            ->and($reset[0]->streamId)->toBe($streamId)
            ->and($reset[0]->knownType())->toBe(FrameType::RST_STREAM)
            ->and($session->activeCount())->toBe(0);
        expect($session->receive(FrameWriter::rstStream(
            $streamId,
            ErrorCode::CANCEL,
        )))->toBe('');
    }
    expect($completed)->toBe(64)
        ->and($session->activeCount())->toBe(0);
    $session->close();
    expect($completed)->toBe(64);
}

it('fails closed when a peer withholds H2 reset acknowledgments beyond the bounded tombstone budget', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase07();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase07(): void
{
    $session = new Http2ClientMultiplexSession(1);
    $session->start();
    $session->receive(FrameWriter::settings());
    $settled = 0;
    for ($index = 0; $index < 4; ++$index) {
        $request = $session->request(
            new ClientRequest('GET', 'https://example.test/pending/' . $index),
            static function (): void {},
            static function (): void {},
            static function (?Throwable $error) use (&$settled): void {
                \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
                ++$settled;
            },
        );
        $session->cancel($request['stream']);
    }
    $fifth = $session->request(
        new ClientRequest('GET', 'https://example.test/last'),
        static function (): void {},
        static function (): void {},
        static function (?Throwable $error) use (&$settled): void {
            \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
            ++$settled;
        },
    );
    expect(fn() => $session->cancel($fifth['stream']))
        ->toThrow(RuntimeException::class, 'tombstone budget');
    $session->close();
    expect($settled)->toBe(5)
        ->and($session->activeCount())->toBe(0);
}

it('terminates every pending H2 sibling even when one application completion observer throws', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase08();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase08(): void
{
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $first = 0;
    $second = 0;
    $session->request(
        new ClientRequest('GET', 'https://example.test/failing-observer'),
        static function (): void {},
        static function (): void {},
        static function (?Throwable $error) use (&$first): void {
            \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
            ++$first;
            throw new RuntimeException('application callback failure');
        },
    );
    $session->request(
        new ClientRequest('GET', 'https://example.test/healthy-observer'),
        static function (): void {},
        static function (): void {},
        static function (?Throwable $error) use (&$second): void {
            \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
            ++$second;
        },
    );
    expect(fn() => $session->close())->toThrow(RuntimeException::class, 'application callback failure');
    expect($first)->toBe(1)
        ->and($second)->toBe(1)
        ->and($session->activeCount())->toBe(0);
    $session->close();
    expect($first)->toBe(1)->and($second)->toBe(1);
}

it('discards late stream credit after cancellation and preserves sibling responses', function (): void {
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $ignore = static function (): void {};
    $canceled = $session->request(new ClientRequest('GET', 'https://example.test/canceled'), $ignore, $ignore, $ignore);
    $completed = [];
    $sibling = $session->request(
        new ClientRequest('GET', 'https://example.test/sibling'),
        $ignore,
        $ignore,
        static function (?Throwable $error) use (&$completed): void {
            $completed[] = $error;
        },
    );

    $streamId = $canceled['stream'];
    $session->cancel($streamId);
    $lateCredit = FrameWriter::windowUpdate($streamId, 16);
    expect($session->receive($lateCredit))->toBe('')
        ->and($session->receive(FrameWriter::rstStream($streamId, ErrorCode::CANCEL)))->toBe('')
        ->and($session->receive($lateCredit))->toBe('')
        ->and($session->activeCount())->toBe(1);
    expect(fn() => $session->receive(new Frame(FrameType::WINDOW_UPDATE->value, 0, $streamId, 'bad')))
        ->toThrow(RuntimeException::class, 'four bytes');
    expect(fn() => $session->receive(FrameWriter::windowUpdate($sibling['stream'] + 2, 16)))
        ->toThrow(RuntimeException::class, 'unknown client response stream');

    $headers = (new Encoder())->encode([[':status', '204']]);
    $session->receive(new Frame(FrameType::HEADERS->value, 0x5, $sibling['stream'], $headers));
    expect($completed)->toBe([null])->and($session->activeCount())->toBe(0);
});

it('validates peer RST and DATA framing even after a local H2 stream cancellation', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase09();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase09(): void
{
    $session = new Http2ClientMultiplexSession(1);
    $session->start();
    $session->receive(FrameWriter::settings());
    $request = $session->request(
        new ClientRequest('GET', 'https://example.test/canceled'),
        static function (): void {},
        static function (): void {},
        static function (): void {},
    );
    $streamId = $request['stream'];
    $session->cancel($streamId);
    expect(fn() => $session->receive(new Frame(FrameType::RST_STREAM->value, 0, $streamId, 'x')))
        ->toThrow(RuntimeException::class, 'four bytes');
    expect(fn() => $session->receive(new Frame(FrameType::RST_STREAM->value, 1, $streamId, pack('N', 8))))
        ->toThrow(RuntimeException::class, 'no flags');
    expect(fn() => $session->receive(new Frame(FrameType::DATA->value, 0x8, $streamId, 'bad')))
        ->toThrow(RuntimeException::class, 'padding exceeds payload length');
    $credit = (new FrameParser())->push($session->receive(new Frame(FrameType::DATA->value, 0x8, $streamId, "\x01x\0")));
    expect($credit)->toHaveCount(1)
        ->and($credit[0]->streamId)->toBe(0)
        ->and($credit[0]->payload)->toBe(pack('N', 3));
    expect($session->receive(new Frame(FrameType::RST_STREAM->value, 0, $streamId, pack('N', 8))))
        ->toBe('');
    $session->close();
    expect($session->activeCount())->toBe(0);
}

it('keeps valid HEAD metadata and ordinary body lengths distinct on multiplexed H2 streams', function (): void {
    runwireOwnedHttp2ClientMultiplexSessionTestCase10();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2ClientMultiplexSessionTestCase10(): void
{
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $completed = [];
    $body = '';
    foreach (['HEAD', 'GET'] as $method) {
        $session->request(new ClientRequest($method, 'https://example.test/metadata'),
            static function (): void {},
            static function ($bytes) use (&$body): void { $body .= $bytes; },
            static function ($error) use ($method, &$completed): void { $completed[$method] = $error; },
        );
    }
    $encoder = new Encoder();
    $session->receive(new Frame(FrameType::HEADERS->value, 0x5, 1, $encoder->encode([
        [':status', '200'], ['content-length', '123'],
    ])));
    $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 3, $encoder->encode([
        [':status', '200'], ['content-length', '2'],
    ])));
    expect($completed)->toBe(['HEAD' => null]);
    $session->receive(new Frame(FrameType::DATA->value, 0x1, 3, 'ok'));
    expect($completed)->toBe(['HEAD' => null, 'GET' => null])
        ->and($body)->toBe('ok')->and($session->activeCount())->toBe(0);
}

/**
 * @param array<string,list<?Throwable>> $completions
 * @return list<?Throwable>
 * @throws RuntimeException
 */
function runwireH2Completions(array $completions, string $key): array
{
    return $completions[$key] ?? throw new RuntimeException('HTTP/2 completion was not recorded: ' . $key);
}

it('does not reserve a multiplexed HTTP/2 stream for an unapproved PSR destination', function (): void {
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $policy = new ClientProtocolPolicy(ProtocolVersion::HTTP_2, [ProtocolVersion::HTTP_2]);
    $pending = PsrMessageBridge::outboundRequest(new Request('GET', 'https://example.test/unapproved'), $policy);
    $headers = static function (): void {};
    $body = static function (): void {};
    $complete = static function (): void {};

    expect(fn() => $session->request($pending, $headers, $body, $complete))
        ->toThrow(InvalidArgumentException::class, 'destination policy');
    expect($session->activeCount())->toBe(0);

    $direct = new ClientRequest('GET', 'https://example.test/allowed', protocol: $policy);
    $admitted = $session->request($direct, $headers, $body, $complete);
    expect($admitted['stream'])->toBe(1)
        ->and($session->activeCount())->toBe(1);
    $session->close();
});

it('continues accepted streams through graceful GOAWAY, PING and decreasing last stream IDs', function (): void {
    $session = new Http2ClientMultiplexSession(3);
    $session->start();
    $session->receive(FrameWriter::settings());
    $completed = [];
    $body = '';
    foreach ([1, 3, 5] as $id) {
        $session->request(
            new ClientRequest('GET', 'https://example.test/' . $id),
            static function (): void {},
            static function (string $bytes) use (&$body): void { $body .= $bytes; },
            static function (?Throwable $error) use ($id, &$completed): void { $completed[$id] = $error; },
        );
    }
    $session->receive(FrameWriter::goAway(5, ErrorCode::NO_ERROR));
    expect($session->ready())->toBeFalse()->and($session->activeCount())->toBe(3);
    $ping = new Frame(FrameType::PING->value, 0, 0, '12345678');
    expect($session->receive($ping))->toBe(FrameWriter::encode(new Frame(FrameType::PING->value, 1, 0, '12345678')));
    $session->receive(FrameWriter::goAway(1, ErrorCode::NO_ERROR));
    if (!array_key_exists(3, $completed) || !array_key_exists(5, $completed)) {
        throw new RuntimeException('Both refused HTTP/2 streams must settle.');
    }
    expect($session->activeCount())->toBe(1)
        ->and($completed[3])->toBeInstanceOf(RuntimeException::class)
        ->and($completed[5])->toBeInstanceOf(RuntimeException::class);
    $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 1, (new Encoder())->encode([[':status', '200']])));
    $session->receive(new Frame(FrameType::DATA->value, 0x1, 1, 'drained'));
    if (!array_key_exists(1, $completed)) {
        throw new RuntimeException('The accepted HTTP/2 stream must settle.');
    }
    expect($completed[1])->toBeNull()->and($body)->toBe('drained')->and($session->activeCount())->toBe(0);
    expect(fn() => $session->receive(FrameWriter::goAway(3, ErrorCode::NO_ERROR)))
        ->toThrow(RuntimeException::class, 'cannot increase');
});

it('does not restore stream credit when a body callback cancels its own stream', function (): void {
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $completed = [];
    $session->request(
        new ClientRequest('GET', 'https://example.test/cancel-in-body'),
        static function (): void {},
        static function () use ($session): void { $session->cancel(1); },
        static function (?Throwable $error) use (&$completed): void { $completed[] = $error; },
    );
    $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 1, (new Encoder())->encode([[':status', '200']])));
    $wire = $session->receive(new Frame(FrameType::DATA->value, 0, 1, 'chunk'));
    expect($wire)->toBe(FrameWriter::encode(FrameWriter::windowUpdate(0, 5)))
        ->and($session->activeCount())->toBe(0)
        ->and($completed)->toHaveCount(1)
        ->and($completed[0])->toBeInstanceOf(RuntimeException::class);
    $session->receive(new Frame(FrameType::DATA->value, 0x1, 1, 'late'));
    $session->close();
    expect($completed)->toHaveCount(1);
});

it('decodes late canceled H2 headers to preserve sibling HPACK state without publishing callbacks', function (bool $partial): void {
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $canceled = 0;
    $published = 0;
    $siblingHeader = '';
    $siblingDone = false;
    $session->request(
        new ClientRequest('GET', 'https://example.test/canceled'),
        static function () use (&$published): void { ++$published; },
        static function () use (&$published): void { ++$published; },
        static function (?Throwable $error) use (&$canceled): void {
            \PHPUnit\Framework\Assert::assertInstanceOf(RuntimeException::class, $error);
            ++$canceled;
        },
    );
    $session->request(
        new ClientRequest('GET', 'https://example.test/sibling'),
        static function (int $status, Headers $headers) use (&$siblingHeader): void {
            expect($status)->toBe(200);
            $siblingHeader = $headers->all('x-shared')[0] ?? '';
        },
        static function (): void {},
        static function (?Throwable $error) use (&$siblingDone): void {
            expect($error)->toBeNull();
            $siblingDone = true;
        },
    );
    $encoder = new Encoder();
    $fields = [[':status', '200'], ['x-shared', 'late-dynamic-entry']];
    $block = $encoder->encode($fields);
    if ($partial) {
        $session->receive(new Frame(FrameType::HEADERS->value, 0x1, 1, substr($block, 0, 1)));
        $session->cancel(1);
        $session->receive(new Frame(FrameType::CONTINUATION->value, 0x4, 1, substr($block, 1)));
    } else {
        $session->cancel(1);
        $session->receive(new Frame(FrameType::HEADERS->value, 0x5, 1, $block));
    }
    $indexed = $encoder->encode($fields);
    expect(strlen($indexed))->toBeLessThan(strlen($block));
    $session->receive(new Frame(FrameType::HEADERS->value, 0x5, 3, $indexed));
    expect($published)->toBe(0)
        ->and($canceled)->toBe(1)
        ->and($siblingHeader)->toBe('late-dynamic-entry')
        ->and($siblingDone)->toBeTrue()
        ->and($session->activeCount())->toBe(0);
})->with([false, true]);

it('settles all refused GOAWAY streams even when one completion throws', function (): void {
    $session = new Http2ClientMultiplexSession(3);
    $session->start();
    $session->receive(FrameWriter::settings());
    $completed = [];
    foreach ([1, 3, 5] as $id) {
        $session->request(
            new ClientRequest('GET', 'https://example.test/' . $id),
            static function (): void {},
            static function (): void {},
            static function (?Throwable $error) use ($id, &$completed): void {
                $completed[$id] = $error;
                if ($id === 3) {
                    throw new RuntimeException('consumer failed');
                }
            },
        );
    }
    expect(fn() => $session->receive(FrameWriter::goAway(1, ErrorCode::NO_ERROR)))
        ->toThrow(RuntimeException::class, 'consumer failed');
    expect(array_keys($completed))->toBe([3, 5])
        ->and($session->activeCount())->toBe(1);
    $session->close();
    expect(array_keys($completed))->toBe([3, 5, 1]);
});

it('rejects proxy credentials before serializing an HTTP2 origin request', function (): void {
    $session = new Http2ClientMultiplexSession();
    $session->start();
    $session->receive(FrameWriter::settings());
    $request = new ClientRequest('GET', 'https://example.test/', Headers::fromArray([
        'proxy-authorization' => 'Basic never-to-origin',
    ]));
    expect(fn() => $session->request(
        $request,
        static function (): void {},
        static function (): void {},
        static function (): void {},
    ))->toThrow(RuntimeException::class, 'forbidden connection-specific headers');
    expect($session->activeCount())->toBe(0);
    $session->close();
});

it('retires outbound admission after an unsent oversized HPACK block', function (): void {
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $callback = static function (): void {};
    $completed = [];
    $session->request(
        new ClientRequest('GET', 'https://example.test/accepted'),
        $callback,
        $callback,
        static function (?Throwable $error) use (&$completed): void {
            $completed[] = $error;
        },
    );
    $oversized = new ClientRequest('GET', 'https://example.test/large', Headers::fromArray([
        'x-large' => str_repeat('z', 32_768),
    ]));
    expect(fn() => $session->request($oversized, $callback, $callback, $callback))
        ->toThrow(RuntimeException::class, 'single-frame bound');
    expect($session->ready())->toBeFalse()
        ->and($session->activeCount())->toBe(1);
    expect(fn() => $session->request(
        new ClientRequest('GET', 'https://example.test/next'),
        $callback,
        $callback,
        $callback,
    ))->toThrow(RuntimeException::class, 'admission');
    $session->receive(new Frame(FrameType::HEADERS->value, 0x5, 1, (new Encoder())->encode([[':status', '200']])));
    expect($completed)->toBe([null])
        ->and($session->activeCount())->toBe(0);
    $session->close();
});

it('rejects nonzero content length before admitting bodyless HTTP2 requests', function (): void {
    $session = new Http2ClientMultiplexSession();
    $session->start();
    $session->receive(FrameWriter::settings());
    $callback = static function (): void {};
    foreach (['1', '-1', 'invalid'] as $length) {
        $request = new ClientRequest('GET', 'https://example.test/', Headers::fromArray(['content-length' => $length]));
        expect(fn() => $session->request($request, $callback, $callback, $callback))
            ->toThrow(InvalidArgumentException::class, 'without an upload body');
    }
    expect($session->activeCount())->toBe(0);
    $valid = new ClientRequest('GET', 'https://example.test/', Headers::fromArray(['content-length' => '0']));
    expect($session->request($valid, $callback, $callback, $callback)['stream'])->toBe(1);
    $session->close();
});

it('ignores unknown HTTP2 extension frames after SETTINGS without losing stream ownership', function (): void {
    $session = new Http2ClientMultiplexSession();
    $session->start();
    $extension = new Frame(0xF0, 0, 1, 'opaque');
    expect(fn() => $session->receive($extension))->toThrow(RuntimeException::class, 'first frame');
    $session->receive(FrameWriter::settings());
    $callback = static function (): void {};
    $session->request(new ClientRequest('GET', 'https://example.test/'), $callback, $callback, $callback);
    expect($session->receive($extension))->toBe('')
        ->and($session->receive(new Frame(0xF0, 0, 99, 'opaque')))->toBe('')
        ->and($session->activeCount())->toBe(1);
    $session->close();
});

it('credits complete padded DATA wire bytes and isolates terminal trailer consumer failure from its sibling', function (): void {
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $noop = static function (): void {};
    $encoder = new Encoder();
    $events = [];
    $errors = [];
    $observer = new ClientResponseBodyObserver(
        static function (string $bytes) use (&$events): void {
            $events[] = $bytes;
        },
        static function (Headers $trailers) use (&$events): void {
            $events[] = $trailers->first('x-end');
            throw new RuntimeException('Consumer rejected trailer.');
        },
    );
    $session->request(new ClientRequest('GET', 'https://example.test/a'), $noop, $observer, static function (?Throwable $error) use (&$errors, &$events): void {
        $events[] = 'complete';
        $errors[] = $error;
    });
    $session->request(new ClientRequest('GET', 'https://example.test/b'), $noop, $noop, static function (?Throwable $error) use (&$errors): void {
        $errors[] = $error;
    });
    $head = $encoder->encode([[':status', '200'], ['content-length', '1']]);
    $session->receive(new Frame(FrameType::HEADERS->value, 0x4, 1, $head));
    $credits = (new FrameParser())->push($session->receive(new Frame(FrameType::DATA->value, 0x8, 1, chr(2) . "a\0\0")));
    expect($credits)->toHaveCount(2)
        ->and($credits[0]->payload)->toBe(pack('N', 4))
        ->and($credits[1]->payload)->toBe(pack('N', 4));
    $session->receive(new Frame(FrameType::HEADERS->value, 0x5, 1, $encoder->encode([['x-end', 'yes']])));
    $session->receive(new Frame(FrameType::HEADERS->value, 0x5, 3, $encoder->encode([[':status', '204']])));
    expect($events)->toBe(['a', 'yes', 'complete'])
        ->and($errors[0])->toBeInstanceOf(RuntimeException::class)
        ->and($errors[1])->toBeNull()
        ->and($session->activeCount())->toBe(0);
    $session->close();
});

it('isolates a throwing H2 header or body consumer after validating its frame and retains sibling HPACK state', function (string $stage, bool $terminal): void {
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $failure = new \LogicException('application consumer failed');
    $errors = [];
    $noop = static function (): void {};
    $encoder = new Encoder();
    $session->request(new ClientRequest('GET', 'https://example.test/a'),
        static function () use ($stage, $failure): void {
            if ($stage === 'headers') {
                throw $failure;
            }
        },
        static function () use ($stage, $failure): void {
            if ($stage === 'body') {
                throw $failure;
            }
        },
        static function (?Throwable $error) use (&$errors): void {
            $errors[] = $error;
        },
    );
    $session->request(new ClientRequest('GET', 'https://example.test/b'), $noop, $noop,
        static function (?Throwable $error) use (&$errors): void {
            $errors[] = $error;
        },
    );
    $head = $encoder->encode([[':status', '200'], ['x-shared', 'dynamic value']]);
    $wire = $session->receive(new Frame(FrameType::HEADERS->value, $stage === 'headers' && $terminal ? 0x5 : 0x4, 1, $head));
    if ($stage === 'body') {
        $wire = $session->receive(new Frame(FrameType::DATA->value, $terminal ? 0x9 : 0x8, 1, "\x01a\0"));
    }
    $frames = (new FrameParser())->push($wire);
    $types = array_map(static fn(Frame $frame): ?FrameType => $frame->knownType(), $frames);
    expect($types)->toBe(match (true) {
        $stage === 'headers' && $terminal => [],
        $stage === 'headers' => [FrameType::RST_STREAM],
        $terminal => [FrameType::WINDOW_UPDATE],
        default => [FrameType::RST_STREAM, FrameType::WINDOW_UPDATE],
    })->and($errors)->toBe([$failure])
        ->and($session->activeCount())->toBe(1);
    if ($stage === 'body') {
        $credit = $frames[$terminal ? 0 : 1] ?? throw new RuntimeException('Missing connection receive credit.');
        expect($credit->streamId)->toBe(0)
            ->and($credit->payload)->toBe(pack('N', 3));
    }
    if (!$terminal) {
        $session->receive(new Frame(FrameType::HEADERS->value, 0x5, 1, $encoder->encode([['x-end', 'ignored']])));
    }
    $session->receive(new Frame(FrameType::HEADERS->value, 0x5, 3, $encoder->encode([[':status', '200'], ['x-shared', 'dynamic value']])));
    expect($errors)->toBe([$failure, null])
        ->and($session->activeCount())->toBe(0);
    $session->close();
})->with([
    ['headers', false],
    ['headers', true],
    ['body', false],
    ['body', true],
]);
