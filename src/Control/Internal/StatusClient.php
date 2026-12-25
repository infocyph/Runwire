<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Control\Internal;

use Infocyph\Runwire\Control\ControlOptions;
use Infocyph\Runwire\Control\ControlServer;
use Infocyph\Runwire\Network\Internal\StreamWriter;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** Reads one bounded status response from a local control socket. @internal */
final class StatusClient
{
    private const int TIMEOUT_MICROSECONDS = 2_000_000;

    /**
     * @return array<array-key, mixed>
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public static function read(string $path): array
    {
        if (!str_starts_with($path, '/') || strlen($path) > 100 || preg_match('/[\x00-\x1f\x7f]/', $path) !== 0) {
            throw new InvalidArgumentException('The control socket must be an absolute Unix path of up to 100 bytes.');
        }

        $deadline = hrtime(true) + self::TIMEOUT_MICROSECONDS * 1_000;
        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $socket = self::connect($path);

            try {
                self::sendRequest($socket, $deadline);

                return self::decode(self::receive($socket, $deadline));
            } finally {
                fclose($socket);
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return resource
     * @throws \RuntimeException
     */
    private static function connect(string $path): mixed
    {
        $socket = stream_socket_client('unix://' . $path, timeout: self::TIMEOUT_MICROSECONDS / 1_000_000);
        if ($socket === false) {
            throw new RuntimeException('Cannot connect to the control socket.');
        }
        if (!stream_set_blocking($socket, false)) {
            fclose($socket);

            throw new RuntimeException('Cannot configure the control connection.');
        }

        return $socket;
    }

    /**
     * @return array<array-key, mixed>
     * @throws \RuntimeException
     */
    private static function decode(string $frame): array
    {
        try {
            $reply = json_decode($frame, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('The control socket returned invalid JSON.');
        }
        if (!is_array($reply) || ($reply['version'] ?? null) !== ControlServer::PROTOCOL_VERSION
            || ($reply['ok'] ?? null) !== true || !is_array($reply['data'] ?? null)) {
            throw new RuntimeException('The control socket did not return a successful status response.');
        }

        $status = $reply['data']['status'] ?? null;
        if (!is_array($status) || !is_string($status['runtime_id'] ?? null) || $status['runtime_id'] === ''
            || $status['runtime_id'] !== ($reply['runtime_id'] ?? null)
            || !is_array($status['workers'] ?? null) || !self::validHealth($status['health'] ?? null)) {
            throw new RuntimeException('The control socket returned an invalid status snapshot.');
        }

        return $status;
    }

    /**
     * @param resource $socket
     * @throws \RuntimeException
     */
    private static function receive(mixed $socket, int $deadline): string
    {
        $frame = '';
        do {
            self::waitFor($socket, $deadline, writing: false);
            $chunk = fgets($socket, 8_193);
            if ($chunk === false) {
                throw new RuntimeException('The control socket closed before sending a complete status response.');
            }
            $frame .= $chunk;
            if (strlen($frame) > ControlOptions::MAX_RESPONSE_BYTES + 1) {
                break;
            }
            if (str_ends_with($chunk, "\n")) {
                return $frame;
            }
        } while (strlen($frame) <= ControlOptions::MAX_RESPONSE_BYTES);

        throw new RuntimeException('The control response exceeded the size limit.');
    }

    /**
     * @param resource $socket
     * @throws \RuntimeException
     */
    private static function sendRequest(mixed $socket, int $deadline): void
    {
        $request = '{"version":' . ControlServer::PROTOCOL_VERSION . ',"action":"status"}' . "\n";
        do {
            self::waitFor($socket, $deadline, writing: true);
            $written = StreamWriter::write($socket, $request);
            if ($written === false) {
                throw new RuntimeException('Cannot send the status request.');
            }
            $request = substr($request, $written);
        } while ($request !== '');
    }

    private static function validHealth(mixed $health): bool
    {
        return is_array($health)
            && is_bool($health['live'] ?? null)
            && is_bool($health['ready'] ?? null)
            && is_bool($health['healthy'] ?? null)
            && is_bool($health['draining'] ?? null);
    }

    /**
     * @param resource $socket
     * @throws \RuntimeException
     */
    private static function waitFor(mixed $socket, int $deadline, bool $writing): void
    {
        $remaining = intdiv($deadline - hrtime(true), 1_000);
        if ($remaining <= 0) {
            throw new RuntimeException('The control request timed out.');
        }
        $read = $writing ? null : [$socket];
        $write = $writing ? [$socket] : null;
        $except = null;
        $result = stream_select($read, $write, $except, intdiv($remaining, 1_000_000), $remaining % 1_000_000);
        if ($result === false) {
            throw new RuntimeException('The control socket could not be polled.');
        }
        if ($result === 0) {
            throw new RuntimeException('The control request timed out.');
        }
    }
}
