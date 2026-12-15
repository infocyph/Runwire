<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Infocyph\Runwire\Http\Enum\HttpFeatureSupport;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeCapabilities;

/**
 * Immutable HTTP transport features derived from the resolved runtime.
 * Host-dependent features require actual host observation; they are not native guarantees.
 */
final readonly class HttpTransportCapabilities
{
    /** Create a conservative transport feature snapshot. */
    public function __construct(
        public HttpFeatureSupport $requestStreaming = HttpFeatureSupport::UNAVAILABLE,
        public HttpFeatureSupport $responseStreaming = HttpFeatureSupport::UNAVAILABLE,
        public HttpFeatureSupport $responseBackpressure = HttpFeatureSupport::UNAVAILABLE,
        public HttpFeatureSupport $requestTrailers = HttpFeatureSupport::UNAVAILABLE,
        public HttpFeatureSupport $responseTrailers = HttpFeatureSupport::UNAVAILABLE,
        public HttpFeatureSupport $informationalResponses = HttpFeatureSupport::UNAVAILABLE,
        public HttpFeatureSupport $disconnectObservation = HttpFeatureSupport::UNAVAILABLE,
    ) {}

    /**
     * Derive capability from the actual adapter, not an inferred edge HTTP version.
     */
    public static function fromRuntime(RuntimeCapabilities $runtime): self
    {
        if (!$runtime->supportsHttp1 && !$runtime->supportsHttp2) {
            return new self();
        }
        if ($runtime->driver === RuntimeDriver::NATIVE) {
            return $runtime->ownsHttp1Wire || $runtime->ownsHttp2Wire
                ? new self(
                    requestStreaming: HttpFeatureSupport::AVAILABLE,
                    responseStreaming: HttpFeatureSupport::AVAILABLE,
                    responseBackpressure: HttpFeatureSupport::AVAILABLE,
                    requestTrailers: HttpFeatureSupport::AVAILABLE,
                    informationalResponses: HttpFeatureSupport::AVAILABLE,
                    disconnectObservation: HttpFeatureSupport::AVAILABLE,
                )
                : new self();
        }

        return match ($runtime->driver) {
            RuntimeDriver::FPM, RuntimeDriver::FRANKENPHP, RuntimeDriver::ROADRUNNER, RuntimeDriver::SWOOLE => new self(
                responseStreaming: HttpFeatureSupport::HOST_DEPENDENT,
                disconnectObservation: HttpFeatureSupport::HOST_DEPENDENT,
            ),
            default => new self(),
        };
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'request_streaming' => $this->requestStreaming->value,
            'response_streaming' => $this->responseStreaming->value,
            'response_backpressure' => $this->responseBackpressure->value,
            'request_trailers' => $this->requestTrailers->value,
            'response_trailers' => $this->responseTrailers->value,
            'informational_responses' => $this->informationalResponses->value,
            'disconnect_observation' => $this->disconnectObservation->value,
        ];
    }
}
