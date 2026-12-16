<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use ReflectionException;
use ReflectionMethod;
use RuntimeException;

/** @internal Binds the installed host's native DNS and coroutine APIs. */
final readonly class NativeSwooleDnsBackend implements SwooleDnsBackendInterface
{
    private Closure $create;

    private Closure $getAddrInfo;

    /**
     * Refuse hosts without both native operations; never fall back to blocking DNS.
     * @throws \Infocyph\Runwire\Exception\RuntimeUnavailableException
     */
    public function __construct()
    {
        foreach (['OpenSwoole', 'Swoole'] as $family) {
            $coroutine = $family . '\\Coroutine';
            $system = $coroutine . '\\System';
            if (!extension_loaded(strtolower($family)) || !class_exists($coroutine) || !class_exists($system)) {
                continue;
            }

            try {
                $create = new ReflectionMethod($coroutine, 'create')->getClosure();
                $getAddrInfo = new ReflectionMethod($system, 'getaddrinfo')->getClosure();
            } catch (ReflectionException) {
                continue;
            }
            $this->create = $create;
            $this->getAddrInfo = $getAddrInfo;

            return;
        }

        throw new RuntimeUnavailableException('Native coroutine DNS is unavailable on this host.');
    }

    /**
     * Resolve one family via the extension's asynchronous system resolver.
     * @return array<mixed>|false
     * @throws \RuntimeException
     */
    #[\Override]
    public function addresses(string $host, int $family): array|false
    {
        $result = ($this->getAddrInfo)($host, $family, STREAM_SOCK_STREAM, STREAM_IPPROTO_TCP, '', -1.0);

        if (!is_array($result) && $result !== false) {
            throw new RuntimeException('Native DNS returned an invalid result.');
        }

        return $result;
    }

    /** Start a native coroutine; a rejected creation is not an admitted job. */
    #[\Override]
    public function start(Closure $callback): bool
    {
        $id = ($this->create)($callback);

        return is_int($id) && $id >= 0;
    }
}
