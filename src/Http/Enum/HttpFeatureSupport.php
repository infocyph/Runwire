<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Enum;

/** Availability of a transport feature, without asserting host wire ownership. */
enum HttpFeatureSupport: string
{
    case AVAILABLE = 'available';

    case HOST_DEPENDENT = 'host_dependent';

    case UNAVAILABLE = 'unavailable';
}
