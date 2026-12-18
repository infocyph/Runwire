<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket;

use Infocyph\Runwire\WebSocket\Internal\WebSocketCompressionSelection;
use Infocyph\Runwire\WebSocket\Internal\WebSocketDeflate;
use InvalidArgumentException;

/**
 * Defines bounded WebSocket frame, message, fairness, heartbeat, and close policies.
 */
final readonly class WebSocketOptions
{
    private WebSocketCompressionSelection $compression;

    /**
     * Create and validate native WebSocket limits.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public int $maxFramePayloadBytes = 65_536,
        public int $maxMessageBytes = 1_048_576,
        public int $maxBufferedBytes = 1_048_576,
        public int $maxReadBytesPerTurn = 262_144,
        public int $maxFramesPerTurn = 128,
        public float $heartbeatIntervalSeconds = 30.0,
        public float $idleTimeoutSeconds = 60.0,
        public float $closeTimeoutSeconds = 5.0,
    ) {
        $this->compression = new WebSocketCompressionSelection();
        self::validateIntegerLimits(
            $maxFramePayloadBytes,
            $maxMessageBytes,
            $maxBufferedBytes,
            $maxReadBytesPerTurn,
            $maxFramesPerTurn,
        );
        self::validateTimeouts(
            $heartbeatIntervalSeconds,
            $idleTimeoutSeconds,
            $closeTimeoutSeconds,
        );
    }

    /** Whether the explicitly selected native compression profile is enabled. */
    public function compressionEnabled(): bool
    {
        return $this->compression->enabled;
    }

    /**
     * Retain every transport limit while selecting the negotiated compression state.
     * @throws \InvalidArgumentException
     */
    public function withCompression(bool $enabled): self
    {
        if ($enabled === $this->compressionEnabled()) {
            return $this;
        }

        if ($enabled && !WebSocketDeflate::supported()) {
            throw new InvalidArgumentException('WebSocket deflate requires the optional native zlib capability.');
        }
        $options = new self(
            $this->maxFramePayloadBytes,
            $this->maxMessageBytes,
            $this->maxBufferedBytes,
            $this->maxReadBytesPerTurn,
            $this->maxFramesPerTurn,
            $this->heartbeatIntervalSeconds,
            $this->idleTimeoutSeconds,
            $this->closeTimeoutSeconds,
        );
        $options->compression->enabled = $enabled;

        return $options;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validateIntegerLimits(
        int $maxFramePayloadBytes,
        int $maxMessageBytes,
        int $maxBufferedBytes,
        int $maxReadBytesPerTurn,
        int $maxFramesPerTurn,
    ): void {
        foreach ([
            'maxFramePayloadBytes' => $maxFramePayloadBytes,
            'maxMessageBytes' => $maxMessageBytes,
            'maxBufferedBytes' => $maxBufferedBytes,
            'maxReadBytesPerTurn' => $maxReadBytesPerTurn,
            'maxFramesPerTurn' => $maxFramesPerTurn,
        ] as $name => $value) {
            if ($value <= 0) {
                throw new InvalidArgumentException(sprintf('%s must be positive.', $name));
            }
        }
        if ($maxFramePayloadBytes > 1_048_576) {
            throw new InvalidArgumentException('WebSocket frame payload limit cannot exceed 1 MiB.');
        }
        if ($maxMessageBytes < $maxFramePayloadBytes || $maxMessageBytes > 16_777_216) {
            throw new InvalidArgumentException('WebSocket message limit must be between the frame limit and 16 MiB.');
        }
        if ($maxBufferedBytes < $maxFramePayloadBytes + 14 || $maxBufferedBytes > 16_777_216) {
            throw new InvalidArgumentException('WebSocket buffered-byte limit must cover one frame and cannot exceed 16 MiB.');
        }
        if ($maxReadBytesPerTurn > 1_048_576) {
            throw new InvalidArgumentException('WebSocket read work per turn cannot exceed 1 MiB.');
        }
        if ($maxFramesPerTurn > 1_024) {
            throw new InvalidArgumentException('WebSocket frame work per turn cannot exceed 1024 frames.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validateTimeouts(
        float $heartbeatIntervalSeconds,
        float $idleTimeoutSeconds,
        float $closeTimeoutSeconds,
    ): void {
        foreach ([
            'heartbeatIntervalSeconds' => $heartbeatIntervalSeconds,
            'idleTimeoutSeconds' => $idleTimeoutSeconds,
            'closeTimeoutSeconds' => $closeTimeoutSeconds,
        ] as $name => $seconds) {
            if (!is_finite($seconds) || $seconds <= 0.0) {
                throw new InvalidArgumentException(sprintf('%s must be finite and positive.', $name));
            }
        }
        if ($heartbeatIntervalSeconds >= $idleTimeoutSeconds) {
            throw new InvalidArgumentException('WebSocket heartbeat interval must be lower than the idle timeout.');
        }
        if ($closeTimeoutSeconds > 30.0) {
            throw new InvalidArgumentException('WebSocket close timeout cannot exceed 30 seconds.');
        }
    }
}
