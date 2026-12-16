<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;

/** @internal Native host coroutine DNS boundary. */
interface SwooleDnsBackendInterface
{
    /**
     * Resolve one address family using the host's nonblocking API.
     * @return array<mixed>|false
     */
    public function addresses(string $host, int $family): array|false;

    /** Start a host coroutine without enabling global runtime hooks. */
    public function start(Closure $callback): bool;
}
