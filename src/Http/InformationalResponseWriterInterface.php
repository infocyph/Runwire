<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Infocyph\Runwire\Network\WriteResult;

/**
 * Optional native response capability for provisional metadata before the final head.
 */
interface InformationalResponseWriterInterface extends ResponseWriterInterface
{
    /**
     * Send a bounded 1xx response other than a protocol switch.
     * The final response remains unstarted; a rejected write may be retried.
     */
    public function informational(int $status, ?Headers $headers = null): WriteResult;
}
