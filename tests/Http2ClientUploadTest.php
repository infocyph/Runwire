<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Closure;
use Infocyph\Runwire\Http\Client\ClientBodyReadyInterface;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http2ConnectedExchange;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientMultiplexSession;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientSession;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameParser;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Decoder;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\PeerSettings;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

final class Http2UploadProbe implements ClientBodyReadyInterface
{
    public int $reads = 0;

    /** @var Closure():void|null */
    private ?Closure $observer = null;

    /** Create a bounded test producer with optional deliberate allowance violation. */
    public function __construct(private string $bytes = '', private bool $finished = true, private readonly bool $overrun = false) {}

    #[\Override]
    public function eof(): bool
    {
        return $this->finished && $this->bytes === '';
    }

    public function observing(): bool
    {
        return $this->observer !== null;
    }

    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        ++$this->reads;
        $part = substr($this->bytes, 0, $this->overrun ? $maxBytes + 1 : $maxBytes);
        $this->bytes = substr($this->bytes, strlen($part));

        return $part;
    }

    public function release(string $bytes): void
    {
        $this->bytes = $bytes;
        $this->finished = true;
        $this->observer?->__invoke();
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

    #[\Override]
    public function trailers(): ?Headers
    {
        return Headers::fromArray(['x-upload-complete' => 'yes']);
    }
}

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

it('wakes a paused connected H2 upload and releases its source observer on close', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    Assert::assertIsArray($pair);
    [$socket, $peer] = $pair;
    stream_set_blocking($peer, false);
    $loop = new SelectLoop();
    $source = new Http2UploadProbe('', false);
    $connection = new Connection($loop, $socket, negotiatedProtocol: 'h2', encrypted: true);
    $noop = static function (): void {};
    $exchange = new Http2ConnectedExchange($loop, $connection, new ClientRequest('POST', 'https://example.test/upload', body: $source), $noop, $noop, $noop);
    $stop = $loop->delay(0.05, $loop->stop(...));
    $release = $loop->delay(0.01, static function () use ($source): void {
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
            ->and($source->observing())->toBeTrue();
    } finally {
        $loop->cancel($stop);
        $loop->cancel($release);
        $exchange->close();
        $connection->abort();
        fclose($peer);
    }
    expect($source->observing())->toBeFalse()
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});
