<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Enum;

/**
 * Selects the delay progression for a worker restart policy.
 */
enum RestartBackoffMode: string
{
    case EXPONENTIAL = 'exponential';

    case LINEAR = 'linear';
}
