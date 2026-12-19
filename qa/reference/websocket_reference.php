<?php

declare(strict_types=1);

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Http1\Http1Connection;
use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\ListenerOptions;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\Network\TlsOptions;
use Infocyph\Runwire\WebSocket\WebSocketClient;
use Infocyph\Runwire\WebSocket\WebSocketMessage;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use Infocyph\Runwire\WebSocket\WebSocketUpgrade;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const REFERENCE_SESSIONS = 12;

/** @throws RuntimeException */
function requireReference(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @throws RuntimeException */
function verifyReferenceLoop(SelectLoop $loop): void
{
    $diagnostics = $loop->diagnostics();
    requireReference(
        $diagnostics->readWatchers === 0
        && $diagnostics->writeWatchers === 0
        && $diagnostics->timersActive === 0
        && $diagnostics->deferredBacklog === 0,
        'Reference WebSocket loop retained native registrations or deferred callbacks.',
    );
}

function watchReferenceClose(WebSocketSession $session, SelectLoop $loop, int &$closed, ?string &$failure): void
{
    $session->onClose(static function (WebSocketSession $owner, int $code, string $reason) use ($loop, &$closed, &$failure): void {
        if (!$owner->isClosed() || $code !== 1000 || $reason !== 'reference done') {
            $failure = 'Independent WebSocket close handshake did not complete normally.';
        }
        ++$closed;
        fwrite(STDERR, sprintf('reference close %d', $closed) . PHP_EOL);
        if ($closed === REFERENCE_SESSIONS) {
            $loop->stop();
        }
    });
}

/** @throws Throwable */
function acceptReference(HttpRequest $request, ResponseWriterInterface $writer, SelectLoop $loop, int &$closed, int &$committed, ?string &$failure, bool $compression): void
{
    $session = WebSocketUpgrade::accept($request, $writer, subprotocol: 'reference', options: new WebSocketOptions()->withCompression($compression));
    if ($session === null || $session->compressionNegotiated() !== $compression) {
        throw new RuntimeException('Independent client upgrade failed.');
    }
    fwrite(STDERR, 'reference upgrade accepted' . PHP_EOL);
    $message = '';
    $session->onMessageChunk(static function (WebSocketSession $owner, string $bytes, bool $binary, bool $final) use (&$committed, &$failure, &$message, $compression): void {
        echoReferenceChunk($owner, $bytes, $binary, $final, $compression, $message, $committed, $failure);
    });
    watchReferenceClose($session, $loop, $closed, $failure);
}

/** @throws Throwable */
function echoReferenceChunk(WebSocketSession $owner, string $bytes, bool $binary, bool $final, bool $compression, string &$message, int &$committed, ?string &$failure): void
{
    if ($compression) {
        $message .= $bytes;
        if (!$final) {
            return;
        }
        $result = $owner->sendMessage(new WebSocketMessage($message, $binary), compressionEligible: true);
        $message = '';
    } else {
        $result = $owner->sendMessageFragment($bytes, $binary, $final);
    }
    if (!$result->accepted()) {
        $failure = 'Independent echo rejected a bounded fragment.';
        $owner->close(1011, 'echo rejected');

        return;
    }
    if ($final) {
        ++$committed;
    }
}

/** @throws Throwable */
function serveReference(SelectLoop $loop, ?TlsOptions $tls, bool $compression): void
{
    $listener = TcpListener::bind('127.0.0.1:0', new ListenerOptions(maxConnections: 32), tls: $tls);
    $closed = 0;
    $committed = 0;
    $failure = null;
    $watchdog = $loop->delay(30.0, $loop->stop(...));

    try {
        $listener->start($loop, static function (Connection $connection) use ($loop, &$closed, &$committed, &$failure, $compression): void {
            fwrite(STDERR, 'reference transport accepted' . PHP_EOL);
            new Http1Connection($loop, $connection, new Http1Limits(), static function (HttpRequest $request, ResponseWriterInterface $writer) use ($loop, &$closed, &$committed, &$failure, $compression): void {
                acceptReference($request, $writer, $loop, $closed, $committed, $failure, $compression);
            });
        });
        fwrite(STDOUT, $listener->address() . PHP_EOL);
        fflush(STDOUT);
        $loop->run();
        requireReference($failure === null && $closed === REFERENCE_SESSIONS && $committed === REFERENCE_SESSIONS * 2, $failure ?? 'Independent client churn was incomplete.');
    } finally {
        $loop->cancel($watchdog);
        $listener->abortConnections();
        $listener->close();
    }
    verifyReferenceLoop($loop);
    fwrite(STDOUT, sprintf('PASS %d %d', $closed, $committed) . PHP_EOL);
}

/** @throws Throwable */
function receiveReferenceClient(WebSocketSession $owner, string $bytes, bool $binary, bool $final, string &$received, int &$committed, ?string &$failure): void
{
    $received .= $bytes;
    if (!$final) {
        return;
    }
    if (!$binary || $received !== str_repeat('b', 16_384)) {
        $failure = 'Independent server returned invalid binary data.';
        $owner->close(1011, 'bad echo');

        return;
    }
    ++$committed;
    $owner->close(1000, 'reference done');
}

/** @throws Throwable */
function attachReferenceClient(?WebSocketSession $session, ?Throwable $error, SelectLoop $loop, int &$closed, int &$committed, ?string &$failure, bool $compression): void
{
    if ($session === null || $error !== null || $session->subprotocol() !== 'reference' || $session->compressionNegotiated() !== $compression) {
        $failure = $error?->getMessage() ?? 'Independent server upgrade failed.';
        $loop->stop();

        return;
    }
    $received = '';
    $session->onMessageChunk(static function (WebSocketSession $owner, string $bytes, bool $binary, bool $final) use (&$received, &$committed, &$failure): void {
        receiveReferenceClient($owner, $bytes, $binary, $final, $received, $committed, $failure);
    });
    watchReferenceClose($session, $loop, $closed, $failure);
    $accepted = $compression
        ? $session->sendMessage(new WebSocketMessage(str_repeat('b', 16_384), binary: true), compressionEligible: true)->accepted()
        : ($session->sendMessageFragment(str_repeat('b', 8192), true, false)->accepted()
            && $session->sendMessageFragment(str_repeat('b', 8192), true, true)->accepted());
    if (!$accepted) {
        $failure = 'Independent upload fragment rejected.';
        $session->close(1011, 'upload rejected');
    }
}

/** @throws Throwable */
function connectReference(SelectLoop $loop, string $uri, ?TlsClientOptions $tls, bool $compression): void
{
    $executor = new ProcessExecutor($loop, 1, 4);
    $numeric = new Dialer($loop);
    $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
    $closed = 0;
    $committed = 0;
    $failure = null;
    $watchdog = $loop->delay(30.0, $loop->stop(...));

    try {
        for ($index = 0; $index < REFERENCE_SESSIONS; ++$index) {
            WebSocketClient::connect(
                $loop,
                $dialer,
                $uri,
                static function (?WebSocketSession $session, ?Throwable $error) use ($loop, &$closed, &$committed, &$failure, $compression): void {
                    attachReferenceClient($session, $error, $loop, $closed, $committed, $failure, $compression);
                },
                ['reference'],
                new DialOptions(connectTimeoutSeconds: 5.0, tls: $tls),
                new WebSocketOptions()->withCompression($compression),
            );
        }
        $loop->run();
        requireReference($failure === null && $closed === REFERENCE_SESSIONS && $committed === REFERENCE_SESSIONS, $failure ?? 'Independent server churn was incomplete.');
    } finally {
        $loop->cancel($watchdog);
        $dialer->close();
        $numeric->close();
        $executor->close();
    }
    verifyReferenceLoop($loop);
    fwrite(STDOUT, sprintf('PASS %d %d', $closed, $committed) . PHP_EOL);
}

$loop = new SelectLoop();
$mode = $argv[1] ?? '';
$certificate = $argv[3] ?? '';
$compression = ($argv[5] ?? '') === 'deflate';
if ($mode === 'server') {
    serveReference($loop, $certificate === '' ? null : new TlsOptions($certificate, $argv[4] ?? '', alpnProtocols: ['http/1.1']), $compression);
} elseif ($mode === 'client') {
    $port = (int) ($argv[2] ?? '0');
    if ($port < 1 || $port > 65_535) {
        throw new InvalidArgumentException('Expected a local reference port.');
    }
    $uri = ($certificate === '' ? 'ws' : 'wss') . '://127.0.0.1:' . $port . '/reference';
    connectReference($loop, $uri, $certificate === '' ? null : new TlsClientOptions('127.0.0.1', caFile: $certificate, alpnProtocols: ['http/1.1']), $compression);
} else {
    throw new InvalidArgumentException('Expected independent reference server or client.');
}
