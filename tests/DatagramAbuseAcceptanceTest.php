<?php

declare(strict_types=1);

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Datagram;
use Infocyph\Runwire\Network\DatagramListener;
use Infocyph\Runwire\Network\DatagramOptions;

/**
 * @return resource
 * @throws \RuntimeException
 */
function abuseUdpClient(string $address)
{
    $errno = 0;
    $error = '';
    $client = stream_socket_client('udp://' . $address, $errno, $error, 1.0);
    if (!is_resource($client)) {
        throw new RuntimeException(sprintf('Unable to create UDP abuse client: %s (%d).', $error, $errno));
    }

    return $client;
}

it('rejects oversized inbound datagrams without dispatching application work', function (): void {
    $listener = DatagramListener::bind('127.0.0.1:0', new DatagramOptions(maxDatagramBytes: 4));
    $loop = new SelectLoop();
    $received = [];
    $listener->start($loop, static function (Datagram $datagram) use (&$received): void {
        $received[] = $datagram->payload;
    });

    $client = abuseUdpClient($listener->address());
    fwrite($client, '12345');
    fwrite($client, 'ok');
    $loop->delay(0.05, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();
    fclose($client);

    expect($received)->toBe(['ok'])
        ->and($listener->receivedDatagrams())->toBe(1)
        ->and($listener->rejectedDatagrams())->toBeGreaterThanOrEqual(1);

    $listener->close();
});

it('bounds receive work per event-loop callback during bursts', function (): void {
    $listener = DatagramListener::bind('127.0.0.1:0', new DatagramOptions(
        maxDatagramBytes: 64,
        receiveBatchSize: 2,
    ));
    $loop = new SelectLoop();
    $received = 0;
    $listener->start($loop, static function () use (&$received, $loop): void {
        ++$received;
        if ($received === 6) {
            $loop->stop();
        }
    });

    $client = abuseUdpClient($listener->address());
    for ($i = 0; $i < 6; ++$i) {
        fwrite($client, 'd' . $i);
    }
    $loop->delay(0.2, static function () use ($loop): void {
    $loop->stop();
});
    $loop->run();
    fclose($client);

    expect($received)->toBe(6)
        ->and($listener->receivedDatagrams())->toBe(6)
        ->and($listener->diagnostics()['receiveBatchLimitHits'])->toBe(3)
        ->and($listener->diagnostics()['kernelDroppedDatagrams'])->toBeNull();

    $listener->close();
});

it('closes a datagram listener when an application callback fails', function (): void {
    $listener = DatagramListener::bind('127.0.0.1:0');
    $loop = new SelectLoop();
    $listener->start($loop, static function (): void {
        throw new RuntimeException('intentional datagram callback failure');
    });

    $client = abuseUdpClient($listener->address());
    fwrite($client, 'boom');

    expect(fn() => $loop->run())
        ->toThrow(RuntimeException::class, 'intentional datagram callback failure');
    expect($listener->isClosed())->toBeTrue();

    fclose($client);
});

it('distinguishes application UDP rejections, local sends and unavailable kernel drop telemetry', function (): void {
    $listener = DatagramListener::bind('127.0.0.1:0', new DatagramOptions(maxDatagramBytes: 4));
    $peer = DatagramListener::bind('127.0.0.1:0');

    try {
        expect($listener->sendTo('large', $peer->address())->state->value)->toBe('rejected_limit')
            ->and($listener->sendTo('ok', $peer->address())->sent())->toBeTrue();
        $listener->close();
        expect($listener->sendTo('x', $peer->address())->state->value)->toBe('closed')
            ->and($listener->diagnostics())->toBe([
                'receivedDatagrams' => 0,
                'rejectedDatagrams' => 0,
                'receiveBatchLimitHits' => 0,
                'sendOutcomes' => ['rejected_limit' => 1, 'sent' => 1, 'closed' => 1],
                'kernelDroppedDatagrams' => null,
            ]);
    } finally {
        $listener->close();
        $peer->close();
    }
});
