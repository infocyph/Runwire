<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;

/** @internal Dynamic physical slot ownership and deferred partition wakeup. */
final class HttpPoolPartition
{
    public int $connections = 0;

    /** @var Closure():void|null */
    private ?Closure $wake = null;

    /** Bind immutable route and quota identities. */
    public function __construct(public readonly string $key, public readonly string $tenant, public readonly string $origin) {}

    /** @param callable():void $wake */
    public function observe(callable $wake): void
    {
        $this->wake = $wake(...);
    }

    /** Stop retaining a successfully retired pool owner. */
    public function retire(): void
    {
        $this->wake = null;
    }

    /** Schedule the existing partition owner without synchronous admission. */
    public function wake(): void
    {
        $this->wake?->__invoke();
    }
}
