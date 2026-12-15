<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;
use Infocyph\Runwire\Http\Client\ClientBodyReadyInterface;

/** @internal Revokes a producer's transport consumer before external unsubscription. */
final class ClientUploadWakeup
{
    /** @var Closure():void|null */
    private ?Closure $consumer;

    /** @var Closure():void|null */
    private ?Closure $unsubscribe = null;

    /** @param Closure():void $consumer */
    public function __construct(Closure $consumer)
    {
        $this->consumer = $consumer;
    }

    /** Retire the callback even if the producer violates its nonthrowing contract. */
    public function close(): void
    {
        $this->consumer = null;
        $unsubscribe = $this->unsubscribe;
        $this->unsubscribe = null;
        $unsubscribe?->__invoke();
    }

    /** Register after the transport has published this owner. */
    public function start(ClientBodyReadyInterface $source): void
    {
        $unsubscribe = $source->subscribeReadable(function (): void {
            $this->consumer?->__invoke();
        });
        if ($this->consumer === null) {
            $unsubscribe();

            return;
        }
        $this->unsubscribe = $unsubscribe;
    }
}
