<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Closure;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Http1\Http1Connection;
use Infocyph\Runwire\Http\Http1\Http1Limits;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Metrics\Enum\ApplicationErrorClass;
use Infocyph\Runwire\Metrics\RuntimeMetrics;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;

/**
 * Attaches a negotiated native stream connection to HTTP/1.1 or HTTP/2 handling.
 */
final readonly class NativeHttpConnection
{
    private function __construct(
        private Http1Connection|Http2Connection $protocol,
        public ProtocolVersion $version,
    ) {}

    /**
     * @param callable(HttpRequest, ResponseWriterInterface): void $handler
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \LogicException
     * @throws \Throwable
     */
    public static function attach(
        LoopInterface $loop,
        Connection $connection,
        callable $handler,
        ?Http1Limits $http1Limits = null,
        ?Http2Limits $http2Limits = null,
        bool $http1TcpNoDelayDefault = true,
    ): ?self {
        $consumer = Closure::fromCallable($handler);
        $protocol = $connection->negotiatedProtocol();

        if ($protocol === 'h2') {
            return new self(
                new Http2Connection($loop, $connection, $http2Limits ?? new Http2Limits(), $consumer),
                ProtocolVersion::HTTP_2,
            );
        }

        if ($protocol === null || $protocol === '' || $protocol === 'http/1.1') {
            $connection->applyTcpNoDelayDefault($http1TcpNoDelayDefault);

            return new self(
                new Http1Connection($loop, $connection, $http1Limits ?? new Http1Limits(), $consumer),
                ProtocolVersion::HTTP_1_1,
            );
        }

        $connection->abort(CloseReason::PROTOCOL_ERROR);

        return null;
    }

    /**
     * Aggregate the existing native HTTP owners on explicit diagnostic reads.
     * @param array<int, self> $sessions
     * @param array<int, Connection> $connections
     * @return array<string, array<string, int>>
     * @internal
     */
    public static function pressureSummary(array $sessions, array $connections): array
    {
        $common = [
            'connections' => 0,
            'request_body_bytes' => 0,
            'pressured_request_bodies' => 0,
            'transport_read_bytes' => 0,
            'transport_write_bytes' => 0,
            'transport_read_pressured' => 0,
            'transport_write_pressured' => 0,
        ];
        $result = [
            'http1' => $common,
            'http2' => $common + [
                'response_stream_bytes' => 0,
                'pressured_response_streams' => 0,
                'flow_blocked_streams' => 0,
                'protocol_wire_bytes' => 0,
            ],
        ];
        foreach ($sessions as $id => $session) {
            $sample = $session->protocol->backpressureSnapshot();
            if ($sample === null) {
                continue;
            }
            $connection = $connections[$id];
            $key = $session->version === ProtocolVersion::HTTP_1_1 ? 'http1' : 'http2';
            $sample += [
                'connections' => 1,
                'transport_read_bytes' => $connection->receivedBytes(),
                'transport_write_bytes' => $connection->pendingWriteBytes(),
                'transport_read_pressured' => (int) $connection->isReadPressurePaused(),
                'transport_write_pressured' => (int) $connection->isWritePressured(),
            ];
            foreach ($sample as $name => $value) {
                $result[$key][$name] += min($value, PHP_INT_MAX - $result[$key][$name]);
            }
        }

        return $result;
    }

    /** @internal Configure the native upload ceiling before request admission. */
    public function configureUploadDeadline(RequestExecutionPolicy $policy): void
    {
        $this->protocol->configureUploadDeadline($policy);
    }

    /**
     * Begin graceful draining for the selected HTTP protocol.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function drain(): void
    {
        $this->protocol->drain();
    }

    /** @internal Reports accepted input whose request has not reached the application. */
    public function hasPendingRequestAdmission(): bool
    {
        return $this->protocol->hasPendingRequestAdmission();
    }

    /** @internal Attach the native stream error accounting owner. */
    public function observeErrors(RuntimeMetrics $metrics): void
    {
        if ($this->protocol instanceof Http2Connection) {
            $this->protocol->observeStreamErrors($metrics);
        }
    }

    /** @internal Record a connection failure once, without incrementing request failure totals. */
    public function recordConnectionFailure(RuntimeMetrics $metrics, Connection $connection): void
    {
        $failure = $this->protocol->connectionFailure() ?? ApplicationErrorClass::fromCloseReason($connection->closeReason());
        if ($failure !== null) {
            $metrics->recordError($failure);
        }
    }
}
