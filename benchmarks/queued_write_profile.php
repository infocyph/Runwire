<?php

declare(strict_types=1);

use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\ConnectionLimits;

require dirname(__DIR__) . '/vendor/autoload.php';

$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($listener === false) {
    throw new RuntimeException('Cannot bind queue profile: ' . $error);
}
$address = stream_socket_get_name($listener, false);
if ($address === false) {
    throw new RuntimeException('Cannot identify queue profile address.');
}
fwrite(STDOUT, $address . PHP_EOL);
fflush(STDOUT);

try {
    for ($i = 0; $i < 128; ++$i) {
        $stream = stream_socket_accept($listener, 10.0);
        if ($stream === false) {
            throw new RuntimeException('Queue profile peer did not connect.');
        }
        stream_set_timeout($stream, 5);
        if (fread($stream, 1) !== 'r') {
            fclose($stream);

            throw new RuntimeException('Queue profile peer did not send request.');
        }
        $loop = new SelectLoop();
        $connection = new Connection($loop, $stream, new ConnectionLimits(maxWriteBytesPerTick: 16));
        $connection->onClose(static function () use ($loop): void {
            $loop->stop();
        });
        $watchdog = $loop->delay(5.0, $loop->stop(...));

        try {
            if (!$connection->write(str_repeat('x', 20))->accepted()) {
                throw new RuntimeException('Initial profile write rejected.');
            }
            for ($chunk = 0; $chunk < 32; ++$chunk) {
                if (!$connection->write('abc')->accepted()) {
                    throw new RuntimeException('Profile queued write rejected.');
                }
            }
            if ($connection->pendingWriteBytes() === 0) {
                throw new RuntimeException('Profile did not exercise queued writes.');
            }
            $connection->closeGracefully();
            $loop->run();
            if ($connection->bytesWritten() !== 116 || $connection->pendingWriteBytes() !== 0) {
                throw new RuntimeException('Profile queued bytes were not completely drained.');
            }
        } finally {
            $loop->cancel($watchdog);
            $connection->abort();
        }
    }
} finally {
    fclose($listener);
}
fwrite(STDOUT, "verified 128 responses\n");
