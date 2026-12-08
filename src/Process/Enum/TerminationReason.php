<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Enum;

/**
 * Identifies why a child process stopped running.
 */
enum TerminationReason: string
{
    case CANCELLED = 'cancelled';

    case EXITED = 'exited';

    case HEARTBEAT_LOST = 'heartbeat_lost';

    case IDLE_TIMEOUT = 'idle_timeout';

    case INTERRUPTED = 'interrupted';

    case OUTPUT_LIMIT = 'output_limit';

    case TIMEOUT = 'timeout';
}
