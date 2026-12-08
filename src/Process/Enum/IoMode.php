<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Process\Enum;

/**
 * Selects how a child-process output stream is handled.
 */
enum IoMode: string
{
    case CAPTURE = 'capture';

    case CAPTURE_AND_STREAM = 'capture_and_stream';

    case INHERIT = 'inherit';

    case NULL = 'null';

    case STREAM = 'stream';
}
