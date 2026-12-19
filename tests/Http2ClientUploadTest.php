<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientStreamingBody;
use Infocyph\Runwire\Http\Client\Http2ConnectedExchange;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientMultiplexSession;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientSession;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameParser;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\PeerSettings;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

it('streams H2 request DATA under signed stream credit and commits HPACK trailers once', function (): void {
    $source = new Http2UploadProbe('abcdef');
    $noop = static function (): void {};
    $session = new Http2ClientSession(new ClientRequest('POST', 'https://example.test/upload', body: $source), $noop, $noop);
    $session->start();
    $frames = new FrameParser();
    $decoder = new Decoder();
    $head = $frames->push($session->receive(FrameWriter::settings([PeerSettings::INITIAL_WINDOW_SIZE => 3])));
    expect($head)->toHaveCount(2)
        ->and($head[1]->hasFlag(0x1))->toBeFalse()
        ->and($decoder->decode($head[1]->payload))->toContain([':method', 'POST']);
    expect($frames->push($session->nextUpload())[0]->payload)->toBe('abc')
        ->and($session->nextUpload())->toBe('')
        ->and($source->reads)->toBe(1);
    $session->receive(FrameWriter::settings([PeerSettings::INITIAL_WINDOW_SIZE => 1]));
    $session->receive(FrameWriter::windowUpdate(1, 2));
    expect($session->nextUpload())->toBe('');
    $session->receive(FrameWriter::windowUpdate(1, 3));
    expect($frames->push($session->nextUpload())[0]->payload)->toBe('def');
    $final = $frames->push($session->nextUpload())[0];
    expect($final->knownType())->toBe(FrameType::HEADERS)
        ->and($final->hasFlag(0x1))->toBeTrue()
        ->and($decoder->decode($final->payload))->toBe([['x-upload-complete', 'yes']])
        ->and($session->nextUpload())->toBe('');
});

it('does not read starved H2 sources again until an explicit wakeup and isolates producer overflow', function (): void {
    $session = new Http2ClientMultiplexSession(3);
    $session->start();
    $session->receive(FrameWriter::settings([PeerSettings::INITIAL_WINDOW_SIZE => 4]));
    $noop = static function (): void {};
    $paused = new Http2UploadProbe('', false);
    $bad = new Http2UploadProbe('abcdef', overrun: true);
    $good = new Http2UploadProbe('okay');
    $errors = [];
    foreach ([$paused, $bad, $good] as $index => $body) {
        $session->request(new ClientRequest('POST', 'https://example.test/upload', body: $body), $noop, $noop,
            static function (?Throwable $error) use (&$errors, $index): void {
                $errors[$index] = $error;
            });
    }
    $parser = new FrameParser();
    $reset = $parser->push($session->nextUpload())[0];
    expect($reset->streamId)->toBe(3)
        ->and($reset->knownType())->toBe(FrameType::RST_STREAM)
        ->and($errors[1])->toBeInstanceOf(RuntimeException::class);
    $data = $parser->push($session->nextUpload())[0];
    expect($data->streamId)->toBe(5)
        ->and($data->payload)->toBe('okay');
    $session->nextUpload();
    expect($session->nextUpload())->toBe('')
        ->and($paused->reads)->toBe(1);
    $paused->release('next');
    $session->resumeUpload(1);
    expect($parser->push($session->nextUpload())[0]->payload)->toBe('next');
    $session->close();
});

it('does not consume additional producer bytes while the shared H2 connection window is exhausted', function (): void {
    $session = new Http2ClientMultiplexSession();
    $session->start();
    $session->receive(FrameWriter::settings([PeerSettings::INITIAL_WINDOW_SIZE => 100_000]));
    $source = new Http2UploadProbe(str_repeat('x', 70_000));
    $noop = static function (): void {};
    $session->request(new ClientRequest('POST', 'https://example.test/upload', body: $source), $noop, $noop, $noop);
    $parser = new FrameParser();
    $sent = 0;
    for ($i = 0; $i < 8; ++$i) {
        $sent += strlen($parser->push($session->nextUpload())[0]->payload);
    }
    expect($sent)->toBe(65_535)
        ->and($source->reads)->toBe(8)
        ->and($session->nextUpload())->toBe('');
    $session->receive(FrameWriter::windowUpdate(1, 10_000));
    expect($session->nextUpload())->toBe('')
        ->and($source->reads)->toBe(8);
    $session->receive(FrameWriter::windowUpdate(0, 10_000));
    expect(strlen($parser->push($session->nextUpload())[0]->payload))->toBe(4_465);
    $session->close();
});

it('rotates simultaneously writable H2 producers and preserves sibling credit after cancellation', function (): void {
    $session = new Http2ClientMultiplexSession();
    $session->start();
    $session->receive(FrameWriter::settings([PeerSettings::INITIAL_WINDOW_SIZE => 16_384]));
    $noop = static function (): void {};
    $first = new Http2UploadProbe(str_repeat('a', 24_576));
    $second = new Http2UploadProbe(str_repeat('b', 24_576));
    foreach ([$first, $second] as $body) {
        $session->request(new ClientRequest('POST', 'https://example.test/upload', body: $body), $noop, $noop, $noop);
    }
    $parser = new FrameParser();
    for ($i = 0; $i < 4; ++$i) {
        $frame = $parser->push($session->nextUpload())[0];
        expect($frame->knownType())->toBe(FrameType::DATA)
            ->and($frame->streamId)->toBe($i % 2 === 0 ? 1 : 3)
            ->and(strlen($frame->payload))->toBe(8_192);
    }
    expect($session->nextUpload())->toBe('')
        ->and($first->reads)->toBe(2)
        ->and($second->reads)->toBe(2);
    $session->cancel(1);
    $session->receive(FrameWriter::windowUpdate(3, 8_192));
    $frame = $parser->push($session->nextUpload())[0];
    expect($frame->streamId)->toBe(3)
        ->and($frame->payload)->toBe(str_repeat('b', 8_192))
        ->and($first->reads)->toBe(2);
    $session->close();
});

it('wakes a paused connected H2 upload and releases its source observer on close', function (bool $shared): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $source = new Http2UploadProbe('', false);
    $bodySource = $shared ? new StreamingRequestBody(2, 4, 64, static function (): void {}) : null;
    $upload = $bodySource === null ? $source : new ClientStreamingBody($bodySource);
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    $noop = static function (): void {};
    $exchange = new Http2ConnectedExchange($loop, $connection, new ClientRequest('POST', 'https://example.test/upload', body: $upload), $noop, $noop, $noop);
    $stop = $loop->delay(0.05, $loop->stop(...));
    $release = $loop->delay(0.01, static function () use ($source, $bodySource): void {
        if ($bodySource !== null) {
            $bodySource->push('ready');
            $bodySource->finish();

            return;
        }
        $source->release('ready');
    });

    try {
        $exchange->start();
        fwrite($peer, FrameWriter::encode(FrameWriter::settings()));
        $loop->run();
        $wire = stream_get_contents($peer);
        Assert::assertIsString($wire);
        expect(str_starts_with($wire, Http2Connection::CLIENT_PREFACE))->toBeTrue();
        $frames = (new FrameParser())->push(substr($wire, strlen(Http2Connection::CLIENT_PREFACE)));
        $data = array_find($frames, static fn(Frame $frame): bool => $frame->knownType() === FrameType::DATA);
        Assert::assertNotNull($data);
        expect($data->payload)->toBe('ready')
            ->and($bodySource?->eof() ?? true)->toBeTrue()
            ->and($source->observing())->toBe(!$shared);
    } finally {
        $loop->cancel($stop);
        $loop->cancel($release);
        $exchange->close();
        $connection->abort();
        fclose($peer);
    }
    expect($source->observing())->toBeFalse()
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with([true, false]);

it('never publishes producer data or failures after a reentrant H2 stream cancellation', function (bool $throw): void {
    $session = new Http2ClientMultiplexSession(2);
    $session->start();
    $session->receive(FrameWriter::settings());
    $source = new Http2UploadProbe('discard');
    $sibling = new Http2UploadProbe('keep');
    $completed = [];
    $reset = '';
    $noop = static function (): void {};
    $session->request(new ClientRequest('POST', 'https://example.test/first', body: $source), $noop, $noop,
        static function (?Throwable $error) use (&$completed): void {
            $completed[] = $error;
        });
    $session->request(new ClientRequest('POST', 'https://example.test/second', body: $sibling), $noop, $noop, $noop);
    $source->onRead(static function () use ($session, &$reset, $throw): void {
        $reset = $session->cancel(1);
        if ($throw) {
            throw new RuntimeException('Late producer failure.');
        }
    });
    $parser = new FrameParser();
    $next = $parser->push($session->nextUpload());
    expect($parser->push($reset)[0]->knownType())->toBe(FrameType::RST_STREAM)
        ->and($completed)->toHaveCount(1)
        ->and($completed[0])->toBeInstanceOf(RuntimeException::class)
        ->and($source->reads)->toBe(1)
        ->and($next)->toHaveCount(1)
        ->and($next[0]->streamId)->toBe(3)
        ->and($next[0]->payload)->toBe('keep')
        ->and($session->activeCount())->toBe(1);
    $session->close();
})->with([false, true]);
