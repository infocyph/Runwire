<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Enum\AdaptiveLoadState;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\Http2\Internal\AdaptiveResponseStrategy;
use Infocyph\Runwire\Http\Http2\Internal\FlowController;
use Infocyph\Runwire\Http\Http2\Internal\Http2Stream;
use Infocyph\Runwire\Http\Http2\Internal\ResponseScheduler;
use Infocyph\Runwire\Http\Http2\PeerSettings;
use Infocyph\Runwire\Http\Internal\AdaptiveLoadSample;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use InvalidArgumentException;

it('adapts HTTP2 initial-response wire intent from sustained protocol load', function (): void {
    runwireOwnedHttp2AdaptiveResponseStrategyTestCase01();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2AdaptiveResponseStrategyTestCase01(): void
{
    $strategy = new AdaptiveResponseStrategy();
    $low = new AdaptiveLoadSample(false, 0, 0);

    expect($strategy->wireLimit($low))->toBe(1_024);
    $strategy->wireLimit($low);
    expect($strategy->wireLimit($low))->toBe(1_024)
        ->and($strategy->state())->toBe(AdaptiveLoadState::LATENCY);

    $throughputStrategy = new AdaptiveResponseStrategy();
    $high = AdaptiveLoadSample::fromCounters(
        pressured: false,
        queuedBytes: 0,
        queueCapacityBytes: 262_144,
        activeWork: 32,
        activeCapacity: 32,
    );
    foreach (range(1, 3) as $_) {
        $limit = $throughputStrategy->wireLimit($high);
    }

    expect($throughputStrategy->state())->toBe(AdaptiveLoadState::THROUGHPUT)
        ->and($limit)->toBe(256);
}

it('keeps HTTP2 adaptive budgets ordered and bounded', function (): void {
    runwireOwnedHttp2AdaptiveResponseStrategyTestCase02();
});

/**
 * @throws \Throwable
 */
function runwireOwnedHttp2AdaptiveResponseStrategyTestCase02(): void
{
    expect(fn() => new AdaptiveResponseStrategy(
        latencyWireBytes: 512,
        balancedWireBytes: 768,
        throughputWireBytes: 256,
    ))->toThrow(InvalidArgumentException::class);
}

it('does not notify a sibling twice when a drain observer reenters the H2 scheduler', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    \PHPUnit\Framework\Assert::assertIsArray($pair);
    \PHPUnit\Framework\Assert::assertCount(2, $pair);
    [$socket, $peer] = $pair;
    $loop = new SelectLoop();
    $connection = new Connection($loop, $socket);
    $noop = static function (): void {};
    $first = new Http2Stream(1, new StreamingRequestBody(0, 1, 8, $noop), 0, 65_535);
    $second = new Http2Stream(3, new StreamingRequestBody(0, 1, 8, $noop), 0, 65_535);
    $first->open(true);
    $second->open(true);
    $scheduler = new ResponseScheduler(
        $connection,
        new Http2Limits(responseLowWatermarkBytes: 0, responseHighWatermarkBytes: 2),
        new PeerSettings(),
        new Encoder(),
        new FlowController(),
        static fn(int $id): ?Http2Stream => match ($id) {
            1 => $first,
            3 => $second,
            default => null,
        },
        $noop,
        $noop,
        $noop,
    );
    $writer = $scheduler->writer($first, 'GET', $noop);
    $sibling = $scheduler->writer($second, 'GET', $noop);
    $calls = [];
    $writer->onDrain(static function () use ($writer, &$calls): void {
        $calls[] = 1;
        $writer->write('x');
    });
    $sibling->onDrain(static function () use (&$calls): void {
        $calls[] = 3;
    });

    try {
        expect($writer->write('aa')->pressured())->toBeTrue()
            ->and($sibling->write('bb')->pressured())->toBeTrue();
        $first->sendWindow = 16;
        $second->sendWindow = 16;
        $scheduler->flush();
        expect($calls)->toBe([1, 3])
            ->and($first->outbound->bytes())->toBe(0)
            ->and($second->outbound->bytes())->toBe(0);
    } finally {
        $connection->abort();
        fclose($peer);
    }
});
