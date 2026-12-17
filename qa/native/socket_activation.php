<?php

declare(strict_types=1);

use Infocyph\Runwire\DatagramServer;
use Infocyph\Runwire\Exception\ListenerException;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Datagram;
use Infocyph\Runwire\Network\DatagramListener;
use Infocyph\Runwire\Network\SocketActivation;
use Infocyph\Runwire\Network\TcpListener;
use Infocyph\Runwire\Network\UnixListener;
use Infocyph\Runwire\Network\UnixListenerOptions;
use Infocyph\Runwire\Protocol\FramedConnection;
use Infocyph\Runwire\Protocol\LineCodec;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Server;
use Infocyph\Runwire\StreamServer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @throws \RuntimeException */
function checkActivation(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param callable():mixed $operation
 * @throws \RuntimeException
 */
function rejectActivation(callable $operation): void
{
    try {
        $operation();
    } catch (ListenerException) {
        return;
    }

    throw new RuntimeException('Invalid inherited socket activation was accepted.');
}

/**
 * @param list<string> $identities
 * @throws \RuntimeException
 */
function verifyExecIsolation(array $identities): void
{
    $code = <<<'PHP'
        $identities = explode("\n", stream_get_contents(STDIN));
        foreach (glob('/proc/self/fd/*') ?: [] as $file) {
            if (!is_link($file)) {
                continue;
            }
            $target = readlink($file);
            if (is_string($target) && in_array($target, $identities, true)) {
                exit(1);
            }
        }
        PHP;
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-n', '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not execute descriptor inheritance probe.');
    }
    fwrite($pipes[0], implode("\n", $identities));
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    checkActivation(proc_close($process) === 0, 'Activation descriptor leaked across exec.');
}

$arguments = $argv ?? [];
$mode = $arguments[1] ?? '';
if ($mode === 'unavailable') {
    checkActivation(!SocketActivation::supported(), 'Optional extension unexpectedly loaded.');
    rejectActivation(static fn() => SocketActivation::fromEnvironment(['tcp://127.0.0.1:1']));
    exit(0);
}
checkActivation(SocketActivation::supported(), 'Native socket activation extension is required for this lane.');
$family = (int) ($arguments[2] ?? 0) === 6 ? 6 : 4;
$host = $family === 6 ? '[::1]' : '127.0.0.1';
$tcpPort = (int) ($arguments[3] ?? 0);
$udpPort = (int) ($arguments[4] ?? 0);
$fixturePid = (int) ($arguments[5] ?? 0);
checkActivation($tcpPort > 0 && $tcpPort <= 65_535 && $udpPort > 0 && $udpPort <= 65_535 && $fixturePid > 1, 'Invalid fixture manifest.');
$expected = [
    'tcp://' . $host . ':' . $tcpPort,
    'udp://' . $host . ':' . $udpPort,
    'unix:///tmp/runwire-activation-' . $fixturePid . '-' . $family . '/service.sock',
];
if ($mode === 'duplicate') {
    $expected[1] = $expected[0];
}
if ($mode === 'reject' || $mode === 'duplicate') {
    rejectActivation(static fn() => SocketActivation::fromEnvironment($expected));
    exit(0);
}
$bad = [$expected[1], $expected[0], $expected[2]];
rejectActivation(static fn() => SocketActivation::fromEnvironment($bad));
rejectActivation(static fn() => SocketActivation::fromEnvironment(array_slice($expected, 0, 2)));
$activation = SocketActivation::fromEnvironment($expected);
if ($mode === 'runtime') {
    checkActivation(!function_exists('pcntl_fork'), 'Managed fixture needs the portable native runtime.');
    $runtime = Runtime::create(new RuntimeOptions(driver: RuntimeDriver::NATIVE));
    $runtime->listenActivated(Server::http(substr($expected[0], 6), static function (HttpRequest $request, ResponseWriterInterface $writer): void {
        unset($request);
        $writer->end('runtime-http');
    }), $activation, 0);
    $runtime->listenActivated(DatagramServer::udp(substr($expected[1], 6), static function (Datagram $packet, DatagramListener $listener) use ($runtime): void {
        checkActivation($listener->sendTo('runtime-udp', $packet->peerAddress)->sent(), 'Managed UDP reply failed.');
        $runtime->stop();
    }), $activation, 1);
    $runtime->listenActivated(StreamServer::unix(
        substr($expected[2], 7),
        static fn(): LineCodec => new LineCodec(),
        static function (string $frame, FramedConnection $connection): void {
            checkActivation($frame === 'hello', 'Managed Unix request differs.');
            $connection->send('runtime-unix');
        },
    )->withUnixOptions(new UnixListenerOptions(unlinkOnClose: false)), $activation, 2);
    $runtime->run();
    $activation->close();
    exit(0);
}
rejectActivation(static fn() => SocketActivation::fromEnvironment($expected));
rejectActivation(static fn() => UnixListener::fromActivation($activation, 0));
rejectActivation(static fn() => UnixListener::fromActivation($activation, 2, new UnixListenerOptions()));

$tcp = TcpListener::fromActivation($activation, 0);
$udp = DatagramListener::fromActivation($activation, 1);
$unix = UnixListener::fromActivation($activation, 2);
rejectActivation(static fn() => TcpListener::fromActivation($activation, 0));
$activation->close();
verifyExecIsolation(array_slice($arguments, 6));

$loop = new SelectLoop();
$echo = static function (Connection $connection): void {
    $connection->onData(static function (Connection $connection): void {
        $connection->write('echo:' . $connection->read());
        $connection->closeGracefully();
    });
};
$tcp->start($loop, $echo);
$unix->start($loop, $echo);
$udp->start($loop, static function (Datagram $packet, DatagramListener $listener): void {
    checkActivation($listener->sendTo('echo:' . $packet->payload, $packet->peerAddress)->sent(), 'UDP reply failed.');
});

$clients = [];
foreach ($expected as $endpoint) {
    $client = stream_socket_client($endpoint, $errno, $error, 1.0);
    if (!is_resource($client)) {
        throw new RuntimeException('Cannot connect to inherited endpoint: ' . $error);
    }
    checkActivation(fwrite($client, 'hello') === 5, 'Fixture request write failed.');
    stream_set_timeout($client, 1);
    $clients[] = $client;
}
$loop->delay(0.5, static function () use ($loop): void {
    $loop->stop();
});
$loop->run();
foreach ($clients as $index => $client) {
    $reply = $index === 1 ? fread($client, 10) : stream_get_contents($client);
    checkActivation($reply === 'echo:hello', 'Inherited listener exchange failed.');
    fclose($client);
}
$tcp->close();
$udp->close();
$unix->close();
checkActivation($tcp->isClosed() && $udp->isClosed() && $unix->isClosed(), 'Listener retirement failed.');
