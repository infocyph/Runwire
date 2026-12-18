<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Metrics\Enum;

use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;

/**
 * Classifies application and transport failures for runtime metrics.
 */
enum ApplicationErrorClass: string
{
    case BOOT_FAILURE = 'boot_failure';

    case CLIENT_CANCELLED = 'client_cancelled';

    case DEADLINE_EXCEEDED = 'deadline_exceeded';

    case HANDLER_EXCEPTION = 'handler_exception';

    case OVERLOAD_REJECTION = 'overload_rejection';

    case PROTOCOL_ERROR = 'protocol_error';

    case RESETTER_FAILURE = 'resetter_failure';

    case TRANSPORT_ERROR = 'transport_error';

    case WARMUP_FAILURE = 'warmup_failure';

    /** Map the first terminal cancellation reason to the fixed metric taxonomy. */
    public static function fromCancellation(?CancellationReason $reason): ?self
    {
        return match ($reason) {
            CancellationReason::DEADLINE_EXCEEDED => self::DEADLINE_EXCEEDED,
            CancellationReason::SCOPE_FAILED => self::HANDLER_EXCEPTION,
            CancellationReason::TRANSPORT_CANCELLED => self::CLIENT_CANCELLED,
            CancellationReason::HOST_CANCELLED, CancellationReason::WORKER_SHUTDOWN => self::TRANSPORT_ERROR,
            null => null,
        };
    }

    /** Map a native connection termination without treating normal retirement as a failure. */
    public static function fromCloseReason(?CloseReason $reason): ?self
    {
        return match ($reason) {
            CloseReason::PROTOCOL_ERROR => self::PROTOCOL_ERROR,
            CloseReason::READ_ERROR, CloseReason::WRITE_ERROR, CloseReason::TLS_UNVERIFIED_EOF => self::TRANSPORT_ERROR,
            default => null,
        };
    }

    /** Classify a native HTTP/1 rejection, not an arbitrary application response. */
    public static function fromHttp1Failure(int $status): self
    {
        return match ($status) {
            408 => self::DEADLINE_EXCEEDED,
            413, 503 => self::OVERLOAD_REJECTION,
            default => self::PROTOCOL_ERROR,
        };
    }

    /** Classify a locally generated HTTP/2 protocol failure. */
    public static function fromHttp2Failure(ErrorCode $code): self
    {
        return match ($code) {
            ErrorCode::SETTINGS_TIMEOUT => self::DEADLINE_EXCEEDED,
            ErrorCode::CANCEL, ErrorCode::REFUSED_STREAM, ErrorCode::ENHANCE_YOUR_CALM => self::OVERLOAD_REJECTION,
            ErrorCode::INTERNAL_ERROR => self::TRANSPORT_ERROR,
            default => self::PROTOCOL_ERROR,
        };
    }
}
