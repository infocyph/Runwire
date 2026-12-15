<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;

/**
 * Optional nonblocking producer readiness contract shared by H1 and H2.
 * Signal after new bytes or EOF become observable; never poll a starved source.
 */
interface ClientBodyReadyInterface extends ClientBodySourceInterface
{
    /**
     * Subscribe one active transport; return an idempotent nonthrowing unsubscribe.
     * A producer may signal synchronously at registration if already ready.
     * @param callable():void $ready
     * @return Closure():void
     */
    public function subscribeReadable(callable $ready): Closure;
}
