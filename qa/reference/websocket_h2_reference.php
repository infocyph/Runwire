<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\TlsOptions;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use Infocyph\Runwire\WebSocket\WebSocketUpgrade;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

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
