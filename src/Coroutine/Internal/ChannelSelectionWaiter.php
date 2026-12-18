<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Internal;

use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Coroutine\Deferred;

/** @internal A single channel case sharing the selection's committed result. */
final readonly class ChannelSelectionWaiter
{
    /** Create one case sharing its selector's committed result and cancellation token. */
    public function __construct(
        public Deferred $deferred,
        public CancellationToken $cancellation,
        public int $index,
        public mixed $value,
    ) {}
}
