<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Client\ClientDestinationPolicy;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Http2MultiplexConnection;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\Network\TlsOptions;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use Infocyph\Runwire\WebSocket\WebSocketUpgrade;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/benchmarks/cli_local_paths.php';

/** @throws \Throwable */
function exerciseOutboundWebSocket(WebSocketSession $session, bool $compression, string $payload, string &$echo): void
{
    if ($session->subprotocol() !== 'reference' || $session->compressionNegotiated() !== $compression) {
        throw new RuntimeException('Unexpected outbound WebSocket negotiation.');
    }
    $session->onMessage(static function (WebSocketSession $stream, WebSocketMessage $message) use (&$echo): void {
        $echo = $message->data;
        $stream->close();
    });
    $result = $compression ? $session->sendCompressedText($payload) : $session->sendText($payload);
    if (!$result->accepted()) {
        throw new RuntimeException('Outbound WebSocket rejected the test message.');
    }
}

/**
 * @param array<string,?Throwable> $completed
 * @throws \RuntimeException
 */
function verifyOutboundWebSocket(?Http2MultiplexConnection $owner, array $completed, string $sibling, string $echo, string $payload): void
{
    if ($echo !== $payload || $sibling !== 'sibling' || count($completed) !== 2
        || $completed['http'] !== null || $completed['websocket'] !== null || $owner?->activeCount() !== 0) {
        throw new RuntimeException('Outbound WebSocket or sibling response did not complete.', previous: $completed['websocket'] ?? $completed['http'] ?? null);
    }
}

/** @throws \Throwable */
function qualifyOutboundWebSocket(string $certificate, string $port, bool $compress): void
{
    $webSocketUri = runwireBenchmarkLoopbackEndpoint($port, '/echo');
    $siblingUri = runwireBenchmarkLoopbackEndpoint($port, '/sibling');
    $endpoint = runwireBenchmarkLoopbackEndpoint($port);
    $policy = new ClientProtocolPolicy(destinationPolicy: new ClientDestinationPolicy([$webSocketUri, $siblingUri]));
    $loop = new SelectLoop();
    $dialer = new Dialer($loop);
    $watchdog = $loop->delay(6.0, $loop->stop(...));
    $owner = null;
    $sibling = '';
    $echo = '';
    $completed = [];
    $record = static function (string $kind, ?Throwable $error) use (&$completed, $loop): void {
        $completed[$kind] = $error;
        if (count($completed) === 2) {
            $loop->stop();
        }
    };
    $payload = str_repeat('independent outbound echo ', 128);
    $dialer->connect(
        $endpoint,
        static function (?Connection $connection, ?Throwable $failure) use (
            $loop,
            $webSocketUri,
            $siblingUri,
            $policy,
            $compress,
            $record,
            $payload,
            &$owner,
            &$sibling,
            &$echo,
        ): void {
            if ($connection === null || $failure !== null) {
                throw new RuntimeException('Independent WebSocket TLS dial failed.', previous: $failure);
            }
            $owner = new Http2MultiplexConnection(
                $loop,
                $connection,
                static function (Http2MultiplexConnection $transport) use (
                    $webSocketUri,
                    $siblingUri,
                    $policy,
                    $compress,
                    $record,
                    $payload,
                    &$sibling,
                    &$echo,
                ): void {
                    $transport->openWebSocket(
                        new ClientRequest('CONNECT', $webSocketUri, protocol: $policy),
                        static function (WebSocketSession $session) use ($compress, &$echo, $payload): void {
                            exerciseOutboundWebSocket($session, $compress, $payload, $echo);
                        },
                        static fn(?Throwable $error) => $record('websocket', $error),
                        ['reference'],
                        new WebSocketOptions()->withCompression($compress),
                    );
                    $transport->request(
                        new ClientRequest('GET', $siblingUri, protocol: $policy),
                        static function (): void {},
                        static function (string $bytes) use (&$sibling): void {
                            $sibling .= $bytes;
                        },
                        static fn(?Throwable $error) => $record('http', $error),
                    );
                },
            );
            $owner->start();
        },
        new DialOptions(tls: new TlsClientOptions('localhost', caFile: $certificate, alpnProtocols: ['h2'])),
    );

    try {
        $loop->run();
        verifyOutboundWebSocket($owner, $completed, $sibling, $echo, $payload);
    } finally {
        $owner?->close();
        $dialer->close();
        $loop->cancel($watchdog);
    }
    fwrite(STDOUT, "PASS outbound h2 websocket\n");
}

if (($argv[1] ?? null) === 'outbound') {
    qualifyOutboundWebSocket($argv[2] ?? '', $argv[3] ?? '', ($argv[4] ?? '') === 'deflate');

    return;
}

$loop = new SelectLoop();
$listener = TcpListener::bind('127.0.0.1:0', tls: new TlsOptions($argv[1] ?? '', $argv[2] ?? '', alpnProtocols: ['h2']));
$watchdog = $loop->delay(15.0, $loop->stop(...));
$closes = [];
$messages = 0;

try {
    $listener->start($loop, static function (Connection $connection) use ($loop, &$closes, &$messages): void {
        new Http2Connection(
            $loop,
            $connection,
            new Http2Limits(
                responseLowWatermarkBytes: 1_024,
                responseHighWatermarkBytes: 4_096,
            )->withWebSocketConnect(),
            static function (HttpRequest $request, ResponseWriterInterface $writer) use ($loop, &$closes, &$messages): void {
                if ($request->target === '/sibling') {
                    $writer->end('sibling');

                    return;
                }
                if ($request->target === '/finish') {
                    $writer->end('finished');
                    $loop->delay(0.2, $loop->stop(...));

                    return;
                }
                $session = WebSocketUpgrade::accept(
                    $request,
                    $writer,
                    static fn(string $origin): bool => $origin === 'https://localhost',
                    'reference',
                    new WebSocketOptions()->withCompression(true),
                );
                $session?->onMessage(static function (WebSocketSession $owner, WebSocketMessage $message) use (&$messages): void {
                    $result = $owner->sendMessage($message, compressionEligible: true);
                    if (!$result->accepted()) {
                        throw new RuntimeException('Extended CONNECT echo rejected.');
                    }
                    ++$messages;
                })->onClose(static function (WebSocketSession $owner, int $code) use (&$closes): void {
                    if (!$owner->isClosed()) {
                        throw new RuntimeException('Extended CONNECT close observed before retirement.');
                    }
                    $closes[] = $code;
                });
            },
        );
    });
    fwrite(STDOUT, $listener->address() . PHP_EOL);
    fflush(STDOUT);
    $loop->run();
} finally {
    $loop->cancel($watchdog);
    $listener->abortConnections();
    $listener->close();
}
sort($closes);
$diagnostics = $loop->diagnostics();
if ($messages !== 3 || $closes !== [1000, 1006] || $diagnostics->readWatchers !== 0
    || $diagnostics->writeWatchers !== 0 || $diagnostics->timersActive !== 0 || $diagnostics->deferredBacklog !== 0) {
    throw new RuntimeException('Extended CONNECT independent peer did not retire all stream owners.');
}
fwrite(STDOUT, 'PASS h2 websocket' . PHP_EOL);
