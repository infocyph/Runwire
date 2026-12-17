<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

/** @internal Private construction state of an immutable WebSocket options value. */
final class WebSocketCompressionSelection
{
    public bool $enabled = false;
}
