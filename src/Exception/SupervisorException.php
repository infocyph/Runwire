<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Exception;

use Infocyph\Runwire\Supervisor\Enum\WorkerExitReason;
use RuntimeException;
use Throwable;

/**
 * Reports supervisor lifecycle or worker-management failures.
 */
final class SupervisorException extends RuntimeException
{
    /**
     * Create a supervisor failure with optional typed worker failure metadata.
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?WorkerExitReason $reason = null,
        public readonly ?string $group = null,
        public readonly ?int $slot = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
