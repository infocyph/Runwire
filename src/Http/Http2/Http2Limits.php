<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2;

use Infocyph\Runwire\Http\AdaptiveProtocolPolicy;
use Infocyph\Runwire\Http\Enum\AdaptivePolicyMode;
use Infocyph\Runwire\Http\Internal\ExtendedConnectMetadata;
use InvalidArgumentException;

/**
 * Defines bounded resource, flow-control, buffering, and timeout limits for HTTP/2.
 */
final readonly class Http2Limits
{
    private ExtendedConnectMetadata $webSocketConnect;

    /**
     * Create and validate HTTP/2 connection limits.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public int $maxInboundFrameSize = 16_384,
        public int $maxHeaderBlockBytes = 65_536,
        public int $maxContinuationFrames = 32,
        public int $maxHeaderListBytes = 65_536,
        public int $maxHeaderCount = 100,
        public int $maxDynamicTableBytes = 4_096,
        public int $maxConcurrentStreams = 100,
        public int $maxStreamsPerConnection = 10_000,
        public int $maxBodyBytes = 16_777_216,
        public int $maxPendingBodyBytesPerStream = 65_535,
        public int $bodyLowWatermarkBytes = 16_384,
        public int $bodyHighWatermarkBytes = 49_152,
        public int $maxPendingResponseBytesPerStream = 1_048_576,
        public int $responseLowWatermarkBytes = 262_144,
        public int $responseHighWatermarkBytes = 786_432,
        public int $maxPendingResponseBytesPerConnection = 8_388_608,
        public int $maxWireQueueBytes = 1_048_576,
        public int $maxFramesPerTurn = 128,
        public int $maxFramesPerFlush = 128,
        public int $maxControlFramesPerSecond = 1_000,
        public float $headerBlockTimeoutSeconds = 10.0,
        public float $streamIdleTimeoutSeconds = 60.0,
        public float $drainTimeoutSeconds = 30.0,
        public AdaptiveProtocolPolicy $adaptive = new AdaptiveProtocolPolicy(
            mode: AdaptivePolicyMode::FIXED,
            lowWatermarkBasisPoints: 1_000,
            highWatermarkBasisPoints: 3_000,
        ),
    ) {
        $this->webSocketConnect = new ExtendedConnectMetadata();
        if ($maxInboundFrameSize < 16_384 || $maxInboundFrameSize > 0xFF_FFFF) {
            throw new InvalidArgumentException('HTTP/2 maximum inbound frame size must be between 16384 and 16777215.');
        }
        foreach ([
            'maxHeaderBlockBytes' => $maxHeaderBlockBytes,
            'maxContinuationFrames' => $maxContinuationFrames,
            'maxHeaderListBytes' => $maxHeaderListBytes,
            'maxHeaderCount' => $maxHeaderCount,
            'maxDynamicTableBytes' => $maxDynamicTableBytes,
            'maxConcurrentStreams' => $maxConcurrentStreams,
            'maxStreamsPerConnection' => $maxStreamsPerConnection,
            'maxBodyBytes' => $maxBodyBytes,
            'maxPendingBodyBytesPerStream' => $maxPendingBodyBytesPerStream,
            'maxPendingResponseBytesPerStream' => $maxPendingResponseBytesPerStream,
            'maxPendingResponseBytesPerConnection' => $maxPendingResponseBytesPerConnection,
            'maxWireQueueBytes' => $maxWireQueueBytes,
            'maxFramesPerTurn' => $maxFramesPerTurn,
            'maxFramesPerFlush' => $maxFramesPerFlush,
            'maxControlFramesPerSecond' => $maxControlFramesPerSecond,
        ] as $name => $value) {
            if ($value <= 0) {
                throw new InvalidArgumentException(sprintf('%s must be positive.', $name));
            }
        }
        self::validateWatermarks($bodyLowWatermarkBytes, $bodyHighWatermarkBytes, $maxPendingBodyBytesPerStream, 'body');
        self::validateWatermarks($responseLowWatermarkBytes, $responseHighWatermarkBytes, $maxPendingResponseBytesPerStream, 'response');
        if ($maxPendingResponseBytesPerStream > $maxPendingResponseBytesPerConnection) {
            throw new InvalidArgumentException('Per-stream pending response limit cannot exceed the connection aggregate limit.');
        }
        foreach ([
            'headerBlockTimeoutSeconds' => $headerBlockTimeoutSeconds,
            'streamIdleTimeoutSeconds' => $streamIdleTimeoutSeconds,
            'drainTimeoutSeconds' => $drainTimeoutSeconds,
        ] as $name => $value) {
            if (!is_finite($value) || $value <= 0) {
                throw new InvalidArgumentException(sprintf('%s must be finite and positive.', $name));
            }
        }
    }

    /**
     * Return the initial inbound stream receive window.
     */
    public function initialReceiveWindow(): int
    {
        return min(0x7FFF_FFFF, $this->maxPendingBodyBytesPerStream);
    }

    /** Return whether RFC 8441 is explicitly enabled for these limits. */
    public function webSocketConnectEnabled(): bool
    {
        return $this->webSocketConnect->value !== null;
    }

    /**
     * Return an immutable opt-in configuration without changing existing constructors.
     * @throws \InvalidArgumentException
     */
    public function withWebSocketConnect(): self
    {
        if ($this->webSocketConnectEnabled()) {
            return $this;
        }
        $limits = new self(
            $this->maxInboundFrameSize,
            $this->maxHeaderBlockBytes,
            $this->maxContinuationFrames,
            $this->maxHeaderListBytes,
            $this->maxHeaderCount,
            $this->maxDynamicTableBytes,
            $this->maxConcurrentStreams,
            $this->maxStreamsPerConnection,
            $this->maxBodyBytes,
            $this->maxPendingBodyBytesPerStream,
            $this->bodyLowWatermarkBytes,
            $this->bodyHighWatermarkBytes,
            $this->maxPendingResponseBytesPerStream,
            $this->responseLowWatermarkBytes,
            $this->responseHighWatermarkBytes,
            $this->maxPendingResponseBytesPerConnection,
            $this->maxWireQueueBytes,
            $this->maxFramesPerTurn,
            $this->maxFramesPerFlush,
            $this->maxControlFramesPerSecond,
            $this->headerBlockTimeoutSeconds,
            $this->streamIdleTimeoutSeconds,
            $this->drainTimeoutSeconds,
            $this->adaptive,
        );
        $limits->webSocketConnect->value = 'websocket';

        return $limits;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validateWatermarks(int $low, int $high, int $maximum, string $kind): void
    {
        if ($low < 0 || $low >= $high || $high > $maximum) {
            throw new InvalidArgumentException(sprintf(
                'HTTP/2 %s watermarks must satisfy 0 <= low < high <= max pending %s bytes.',
                $kind,
                $kind,
            ));
        }
    }
}
