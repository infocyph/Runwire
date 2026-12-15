<?php

declare(strict_types=1);

use Infocyph\Runwire\Exception\ListenerException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\TcpListener;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$mode = $argv[1] ?? '';
$files = [];
if ($mode === 'high') {
    for ($index = 0; $index < 1_100; ++$index) {
        $file = fopen('/dev/null', 'rb');
        if (!is_resource($file)) {
            throw new RuntimeException('Cannot establish the high-descriptor acceptance topology.');
        }
        $files[] = $file;
    }
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Cannot allocate the high-descriptor socket pair.');
    }
    [$reader, $writer] = $pair;
    stream_set_blocking($reader, false);
    $loop = new SelectLoop();
    $seen = '';
    $watcher = $loop->onReadable($reader, static function ($stream, int $id) use ($loop, &$seen): void {
        $seen = fread($stream, 1);
        $loop->cancel($id);
        $loop->stop();
    });
    $deadline = $loop->delay(1.0, $loop->stop(...));
    fwrite($writer, 'x');

    try {
        try {
            $loop->run();
            if ($seen !== 'x') {
                throw new RuntimeException('Native select did not deliver the high-descriptor readiness.');
            }
            fwrite(STDOUT, "Native select supports the exercised high-descriptor number.\n");
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(), 'native descriptor-set limit') || $seen !== '') {
                throw $error;
            }
            fwrite(STDOUT, "Native select rejected its actual descriptor-set limit before dispatch.\n");
        }
    } finally {
        $loop->cancel($watcher);
        $loop->cancel($deadline);
        fclose($reader);
        fclose($writer);
        foreach ($files as $file) {
            fclose($file);
        }
    }
    if ($loop->diagnostics()->readWatchers !== 0 || $loop->diagnostics()->timersActive !== 0) {
        throw new RuntimeException('High-descriptor acceptance retained reactor handles.');
    }

    exit(0);
}

if ($mode !== 'exhausted') {
    throw new InvalidArgumentException('Expected high or exhausted descriptor acceptance mode.');
}

// Load the normal listener and its exception before deliberately exhausting
// this disposable CI process's descriptors; autoload must not be the failure.
TcpListener::bind('127.0.0.1:0')->close();
class_exists(ListenerException::class);
$exhausted = false;
set_error_handler(static fn(int $severity, string $message): bool => $severity === E_WARNING
    && (str_contains($message, 'Too many open files') || str_contains($message, 'Unable to connect')));

try {
    for ($index = 0; $index < 128; ++$index) {
        $file = fopen('/dev/null', 'rb');
        if ($file === false) {
            $exhausted = true;

            break;
        }
        $files[] = $file;
    }
    if (!$exhausted) {
        throw new RuntimeException('The bounded descriptor exhaustion fixture did not reach its soft limit.');
    }

    try {
        TcpListener::bind('127.0.0.1:0');

        throw new RuntimeException('A listener unexpectedly bound after descriptor exhaustion.');
    } catch (ListenerException $error) {
        if (!str_contains($error->getMessage(), 'Unable to bind TCP listener')) {
            throw $error;
        }
    }
} finally {
    restore_error_handler();
    foreach ($files as $file) {
        fclose($file);
    }
}

$listener = TcpListener::bind('127.0.0.1:0');
$listener->close();
fwrite(STDOUT, "Descriptor exhaustion rejected listener admission and released capacity allowed recovery.\n");
