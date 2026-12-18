<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2\Internal;

use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Metrics\Enum\ApplicationErrorClass;
use RuntimeException;

/**
 * Reports a stream-scoped HTTP/2 protocol failure.
 */
final class StreamError extends RuntimeException
{
    private ?ApplicationErrorClass $classification = null;

    /**
     * Create a stream error with its stream ID and HTTP/2 error code.
     */
    public function __construct(
        public readonly int $streamId,
        public readonly ErrorCode $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    /** Create a typed stream deadline failure without inspecting diagnostic text. */
    public static function timeout(int $streamId, string $message): self
    {
        $error = new self($streamId, ErrorCode::CANCEL, $message);
        $error->classification = ApplicationErrorClass::DEADLINE_EXCEEDED;

        return $error;
    }

    /** Return the fixed metric classification independently of peer diagnostics. */
    public function classification(): ApplicationErrorClass
    {
        return $this->classification ?? ApplicationErrorClass::fromHttp2Failure($this->errorCode);
    }
}
