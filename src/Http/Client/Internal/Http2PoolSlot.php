<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Client\Http2MultiplexConnection;
use Infocyph\Runwire\Network\Connection;

/** @internal One physical H2 reservation, including the dial and peer SETTINGS phase. */
final class Http2PoolSlot
{
    public ?Connection $connection = null;

    public ?int $dial = null;

    public ?Http2MultiplexConnection $mux = null;

    public bool $ready = false;

    public bool $retiring = false;

    public ?int $timer = null;
}
