<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Infocyph\Runwire\Exception\ListenerException;
use ReflectionExtension;
use Throwable;

/** Explicit single-owner service-manager socket activation, without environment auto-discovery. */
final class SocketActivation
{
    private int $transferred = 0;

    /**
     * @param list<string> $expected
     * @param array<int, resource> $sockets
     */
    private function __construct(
        private readonly array $expected,
        private array $sockets,
        private readonly int $ownerPid,
    ) {}

    /** Prevent duplicating descriptor ownership. */
    private function __clone(): void {}

    /**
     * Adopt the entire ordered LISTEN_FDS manifest before starting workers or children.
     * @param list<string> $expected Canonical tcp://, tls://, udp:// or unix:// bound endpoints.
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    public static function fromEnvironment(array $expected): self
    {
        $pid = getmypid();
        if ($pid === false || !self::supported()) {
            throw new ListenerException('Socket activation requires the optional Linux Runwire native capability.');
        }

        try {
            $entrypoint = new ReflectionExtension('runwire_native')->getFunctions()['runwire_native_activation_take'] ?? null;
            if ($entrypoint === null) {
                throw new ListenerException('Native socket activation entrypoint is unavailable.');
            }
            $streams = $entrypoint->invoke($expected);
        } catch (Throwable $error) {
            throw new ListenerException('Unable to adopt inherited listener descriptors.', previous: $error);
        }
        if (!is_array($streams) || !array_is_list($streams) || count($streams) !== count($expected)) {
            throw new ListenerException('Native socket activation returned an invalid ownership manifest.');
        }
        $sockets = [];
        foreach ($streams as $stream) {
            if (!is_resource($stream) || get_resource_type($stream) !== 'stream' || !stream_set_blocking($stream, false)) {
                throw new ListenerException('Native socket activation returned an unusable stream.');
            }
            $sockets[] = $stream;
        }

        return new self($expected, $sockets, $pid);
    }

    /** Verify that the optional native activation entrypoint is actually available. */
    public static function supported(): bool
    {
        return PHP_OS_FAMILY === 'Linux' && PHP_SAPI === 'cli' && !PHP_ZTS
            && extension_loaded('runwire_native') && function_exists('runwire_native_activation_take');
    }

    /** Retire all sockets that have not yet been transferred to a listener. */
    public function close(): void
    {
        foreach ($this->sockets as $index => $socket) {
            unset($this->sockets[$index]);
            fclose($socket);
        }
    }

    /**
     * Report descriptor ownership without exposing endpoints or process IDs.
     * @return array{owner:bool,unclaimed:int,transferred:int,retired:int}
     */
    public function diagnostics(): array
    {
        $unclaimed = count($this->sockets);

        return [
            'owner' => getmypid() === $this->ownerPid,
            'unclaimed' => $unclaimed,
            'transferred' => $this->transferred,
            'retired' => count($this->expected) - $unclaimed - $this->transferred,
        ];
    }

    /** @internal Verify a still-unclaimed socket against its exact configured endpoint. */
    public function matches(int $index, string $endpoint): bool
    {
        return getmypid() === $this->ownerPid && isset($this->sockets[$index]) && ($this->expected[$index] ?? null) === $endpoint;
    }

    /**
     * @internal Transfer exactly one socket and its verified bound address.
     * @return array{resource,string}
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    public function take(int $index, string $scheme): array
    {
        $socket = $this->sockets[$index] ?? null;
        $endpoint = $this->expected[$index] ?? '';
        $prefix = $scheme . '://';
        if (getmypid() !== $this->ownerPid || !is_resource($socket) || !str_starts_with($endpoint, $prefix)) {
            throw new ListenerException('Inherited socket index has the wrong transport or has already been transferred.');
        }
        $bound = stream_socket_get_name($socket, false);
        if (!is_string($bound) || $bound !== substr($endpoint, strlen($prefix))) {
            throw new ListenerException('Inherited socket address changed after native adoption.');
        }
        unset($this->sockets[$index]);
        ++$this->transferred;

        return [$socket, $bound];
    }
}
