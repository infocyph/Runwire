<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2;

use Closure;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Http\Http2\Internal\ControlFrameBudget;
use Infocyph\Runwire\Http\Http2\Internal\FlowController;
use Infocyph\Runwire\Http\Http2\Internal\Http2Stream;
use Infocyph\Runwire\Http\Http2\Internal\RequestStreamProcessor;
use Infocyph\Runwire\Http\Http2\Internal\ResponseScheduler;
use Infocyph\Runwire\Http\Http2\Internal\StreamError;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Metrics\Enum\ApplicationErrorClass;
use Infocyph\Runwire\Metrics\RuntimeMetrics;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use RuntimeException;
use Throwable;

/**
 * Manages one native HTTP/2 server connection and its stream lifecycle.
 */
final class Http2Connection
{
    public const string CLIENT_PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    private readonly ControlFrameBudget $controlBudget;

    private readonly Encoder $encoder;

    private readonly FlowController $flow;

    private readonly ResponseScheduler $output;

    private readonly FrameParser $parser;

    private readonly PeerSettings $peerSettings;

    private readonly RequestStreamProcessor $requests;

    private bool $closed = false;

    private ?ApplicationErrorClass $connectionFailure = null;

    private bool $draining = false;

    private ?int $drainTimer = null;

    private bool $errorClosePending = false;

    private ?RuntimeMetrics $errorMetrics = null;

    private bool $firstFrame = true;

    private ?int $parserDeferred = null;

    private string $preface = '';

    private bool $prefaceComplete = false;

    private bool $settingsAcked = false;

    private ?int $settingsAckTimer = null;

    /**
     * @param callable(HttpRequest, Http2ResponseWriter): void $handler
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $connection,
        private readonly Http2Limits $limits,
        callable $handler,
    ) {
        $handlerClosure = Closure::fromCallable($handler);
        $this->parser = new FrameParser($limits->maxInboundFrameSize, $connection->bufferBudget());
        $this->peerSettings = new PeerSettings();
        $this->encoder = new Encoder($limits->maxDynamicTableBytes);
        $this->flow = new FlowController();
        $this->controlBudget = new ControlFrameBudget($loop, $limits->maxControlFramesPerSecond);

        $this->output = self::createOutput($this);
        $this->output->setContinuationLoop($loop);
        $this->requests = self::createRequests($this, $handlerClosure);
        $this->output->setActiveStreamCount(fn(): int => $this->requests->count());
        $connection->onData(fn() => $this->pump());
        $connection->onEof(fn() => $this->handleEof());
        $connection->onClose(fn() => $this->cleanup());

        if ($this->closed) {
            return;
        }
        $this->armSettingsAckTimer();
        $this->output->sendControl(FrameWriter::settings(PeerSettings::local($limits)));
        $window = min($limits->initialReceiveWindow(), $connection->bufferBudget()?->limit() ?? PHP_INT_MAX);
        foreach ($this->flow->creditReceive(null, $window - 65_535) as $frame) {
            if (!$this->output->sendControl($frame)->accepted()) {
                $connection->abort();

                break;
            }
        }
    }

    /**
     * Return the number of active request streams.
     */
    public function activeStreams(): int
    {
        return $this->requests->count();
    }

    /**
     * Read live stream pressure without adding per-frame instrumentation.
     * @return array<string, int>|null
     * @internal
     */
    public function backpressureSnapshot(): ?array
    {
        if ($this->closed) {
            return null;
        }

        $sample = [
            'request_body_bytes' => 0,
            'pressured_request_bodies' => 0,
            'response_stream_bytes' => 0,
            'pressured_response_streams' => 0,
            'flow_blocked_streams' => 0,
            'protocol_wire_bytes' => $this->output->queuedWireBytes(),
        ];
        foreach ($this->requests->streams() as $stream) {
            $queued = $stream->outbound->bytes();
            $sample['request_body_bytes'] += $stream->body->bufferedBytes();
            $sample['pressured_request_bodies'] += (int) $stream->body->pressured();
            $sample['response_stream_bytes'] += $queued;
            $sample['pressured_response_streams'] += (int) $stream->writePressured;
            $sample['flow_blocked_streams'] += (int) ($queued > 0 && $this->flow->availableSend($stream) === 0);
        }

        return $sample;
    }

    /** @internal Configure the native upload ceiling before request admission. */
    public function configureUploadDeadline(RequestExecutionPolicy $policy): void
    {
        $this->requests->configureUploadDeadline($policy);
    }

    /** @internal Return the specific native protocol failure, if any. */
    public function connectionFailure(): ?ApplicationErrorClass
    {
        return $this->connectionFailure;
    }

    /**
     * Begin graceful HTTP/2 connection draining.
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function drain(): void
    {
        if ($this->closed || $this->draining) {
            return;
        }

        $this->draining = true;
        $this->requests->setDraining(true);

        try {
            $this->armDrainTimer();
            if (!$this->output->sendControl(FrameWriter::goAway($this->requests->lastAcceptedStreamId(), ErrorCode::NO_ERROR))->accepted()) {
                throw new RuntimeException('HTTP/2 GOAWAY could not be admitted.');
            }
            $this->requests->drainWebSockets();
            $this->finishDrainIfReady();
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, $this->connection->abort(...));

            throw $error;
        }
    }

    /** @internal Reports an accepted header block awaiting request dispatch. */
    public function hasPendingRequestAdmission(): bool
    {
        return $this->requests->hasOpenHeaderBlock();
    }

    /**
     * Return the greatest client-initiated stream ID observed.
     */
    public function lastClientStreamId(): int
    {
        return $this->requests->lastClientStreamId();
    }

    /** @internal Observe stream-scoped failures on their existing terminal path. */
    public function observeStreamErrors(RuntimeMetrics $metrics): void
    {
        $this->errorMetrics = $metrics;
    }

    /**
     * @throws \LogicException
     */
    private static function createOutput(self $owner): ResponseScheduler
    {
        return new ResponseScheduler(
            connection: $owner->connection,
            limits: $owner->limits,
            peerSettings: $owner->peerSettings,
            encoder: $owner->encoder,
            flow: $owner->flow,
            streamLookup: $owner->requestStream(...),
            cleanupClosed: $owner->cleanupClosed(...),
            readyCallback: $owner->handleOutputReady(...),
            activityCallback: $owner->touch(...),
            outboundDataCredit: $owner->controlBudget->creditOutboundData(...),
        );
    }

    /**
     * @param Closure(HttpRequest, Http2ResponseWriter): void $handler
     * @throws \InvalidArgumentException
     */
    private static function createRequests(self $owner, Closure $handler): RequestStreamProcessor
    {
        return new RequestStreamProcessor(
            loop: $owner->loop,
            connection: $owner->connection,
            limits: $owner->limits,
            peerSettings: $owner->peerSettings,
            flow: $owner->flow,
            output: $owner->output,
            handler: $handler,
            connectionFailure: $owner->failConnection(...),
            rotationRequested: $owner->drain(...),
            streamFailure: $owner->handleStreamError(...),
            streamRemoved: $owner->finishDrainIfReady(...),
        );
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     */
    private function acceptSettingsAck(Frame $frame): void
    {
        if ($frame->payload !== '') {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 SETTINGS ACK must have an empty payload.');
        }
        $this->settingsAcked = true;
        $this->cancelTimer($this->settingsAckTimer);
        $this->settingsAckTimer = null;
    }

    private function armDrainTimer(): void
    {
        $this->drainTimer = $this->loop->delay($this->limits->drainTimeoutSeconds, function (): void {
            $this->drainTimer = null;
            if (!$this->closed) {
                $this->closed = true;
                $this->connection->abort(CloseReason::LOCAL_ABORT);
            }
        });
    }

    private function armSettingsAckTimer(): void
    {
        $this->settingsAckTimer = $this->loop->delay($this->limits->headerBlockTimeoutSeconds, function (): void {
            $this->settingsAckTimer = null;
            if (!$this->closed && !$this->settingsAcked) {
                $this->failConnection(ErrorCode::SETTINGS_TIMEOUT);
            }
        });
    }

    private function cancelRuntimeTimers(): void
    {
        $this->cancelTimer($this->settingsAckTimer);
        $this->cancelTimer($this->drainTimer);
        $this->cancelTimer($this->parserDeferred);
        $this->settingsAckTimer = null;
        $this->drainTimer = null;
        $this->parserDeferred = null;
    }

    private function cancelTimer(?int $timer): void
    {
        if ($timer !== null) {
            $this->loop->cancel($timer);
        }
    }

    /** @throws \Throwable */
    private function cleanup(): void
    {
        $this->closed = true;
        $failure = ConnectionCallbackDispatcher::retire(null, $this->cancelRuntimeTimers(...), $this->requests->cleanup(...), $this->output->cleanup(...));
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @throws \Throwable */
    private function cleanupClosed(Http2Stream $stream): void
    {
        $this->requests->cleanupIfClosed($stream);
    }

    /**
     * @throws \Throwable
     */
    private function consumePreface(string $data): string
    {
        if ($this->prefaceComplete) {
            return $data;
        }

        $need = strlen(self::CLIENT_PREFACE) - strlen($this->preface);
        $take = min($need, strlen($data));
        $this->preface .= substr($data, 0, $take);
        if (!str_starts_with(self::CLIENT_PREFACE, $this->preface)) {
            $this->closed = true;
            $this->connection->abort(CloseReason::PROTOCOL_ERROR);

            return '';
        }
        if (strlen($this->preface) < strlen(self::CLIENT_PREFACE)) {
            return '';
        }

        $this->prefaceComplete = true;

        return substr($data, $take);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function failConnection(ErrorCode $code): void
    {
        if ($this->closed) {
            return;
        }

        $this->connectionFailure = ApplicationErrorClass::fromHttp2Failure($code);
        $this->closed = true;
        $this->cancelRuntimeTimers();
        $this->requests->cleanup();

        if (!$this->prefaceComplete) {
            $this->connection->abort(CloseReason::PROTOCOL_ERROR);

            return;
        }

        $result = $this->output->sendControl(FrameWriter::goAway(
            $this->requests->lastAcceptedStreamId(),
            $code,
            $code->name,
        ));
        if ($result->state === WriteState::CLOSED) {
            $this->connection->abort(CloseReason::PROTOCOL_ERROR);

            return;
        }
        if ($this->output->wireIdle()) {
            $this->connection->closeGracefully();

            return;
        }

        $this->errorClosePending = true;
    }

    /**
     * @throws \Throwable
     */
    private function finishDrainIfReady(): void
    {
        if (!$this->draining || $this->closed || $this->requests->count() !== 0 || $this->requests->hasOpenHeaderBlock() || !$this->output->wireIdle()) {
            return;
        }

        $this->cancelTimer($this->drainTimer);
        $this->drainTimer = null;
        $this->connection->closeGracefully();
    }

    /** @throws \Throwable */
    private function handleEof(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->cleanup();
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Throwable
     */
    private function handleGoAway(Frame $frame): void
    {
        if ($frame->streamId !== 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 GOAWAY must use stream zero.');
        }
        if (strlen($frame->payload) < 8) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 GOAWAY payload must contain at least eight bytes.');
        }
        $this->drain();
    }

    /**
     * @throws \Throwable
     */
    private function handleOutputReady(): void
    {
        if ($this->errorClosePending && $this->output->wireIdle()) {
            $this->errorClosePending = false;
            $this->connection->closeGracefully();

            return;
        }
        $this->finishDrainIfReady();
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function handlePing(Frame $frame): void
    {
        if ($frame->streamId !== 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 PING must use stream zero.');
        }
        if (strlen($frame->payload) !== 8) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 PING payload must contain exactly eight bytes.');
        }
        if (!$frame->hasFlag(0x1)) {
            $this->output->sendControl(new Frame(FrameType::PING->value, 0x1, 0, $frame->payload));
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     */
    private function handlePriority(Frame $frame): void
    {
        if ($frame->streamId === 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 PRIORITY requires a non-zero stream.');
        }
        if (strlen($frame->payload) !== 5) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 PRIORITY payload must contain exactly five bytes.');
        }

        /** @var array{1: int}|false $decoded */
        $decoded = unpack('N', substr($frame->payload, 0, 4));
        if ($decoded === false) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'Unable to decode HTTP/2 PRIORITY dependency.');
        }
        $dependency = $decoded[1] & 0x7FFF_FFFF;
        if ($dependency === $frame->streamId) {
            throw new StreamError($frame->streamId, ErrorCode::PROTOCOL_ERROR, 'HTTP/2 stream cannot depend on itself.');
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Throwable
     */
    private function handleReset(Frame $frame): void
    {
        if ($frame->streamId === 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 RST_STREAM requires a non-zero stream.');
        }
        if (strlen($frame->payload) !== 4) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 RST_STREAM payload must contain exactly four bytes.');
        }

        $stream = $this->requests->stream($frame->streamId);
        if ($stream === null) {
            if ($frame->streamId > $this->requests->lastClientStreamId()) {
                throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM received for an idle stream.');
            }

            return;
        }
        $this->requests->reset($stream);
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function handleSettings(Frame $frame): void
    {
        if ($frame->streamId !== 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 SETTINGS must use stream zero.');
        }
        if ($frame->hasFlag(0x1)) {
            $this->acceptSettingsAck($frame);

            return;
        }

        $delta = $this->peerSettings->apply($frame->payload);
        $this->flow->applyInitialWindowDelta($this->requests->streams(), $delta);
        $this->encoder->setPeerMaxDynamicTableBytes(min(
            $this->peerSettings->headerTableSize,
            $this->limits->maxDynamicTableBytes,
        ));
        $this->output->sendControl(FrameWriter::settings(ack: true));
        $this->output->flush();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function handleStreamError(StreamError $error): void
    {
        if ($this->closed) {
            return;
        }

        $this->errorMetrics?->recordError($error->classification());
        $this->output->sendControl(FrameWriter::rstStream($error->streamId, $error->errorCode));
        $stream = $this->requests->stream($error->streamId);
        if ($stream !== null) {
            $this->requests->reset($stream);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \Infocyph\Runwire\Http\Http2\Internal\StreamError
     * @throws \Throwable
     */
    private function handleWindowUpdate(Frame $frame): void
    {
        if (strlen($frame->payload) !== 4) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 WINDOW_UPDATE payload must be four bytes.');
        }

        /** @var array{1: int}|false $decoded */
        $decoded = unpack('N', $frame->payload);
        if ($decoded === false) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'Unable to decode HTTP/2 WINDOW_UPDATE payload.');
        }
        $increment = $decoded[1] & 0x7FFF_FFFF;
        if ($frame->streamId === 0) {
            $this->flow->updateConnectionSend($increment);
            $this->output->flush();

            return;
        }

        $stream = $this->requests->stream($frame->streamId);
        if ($stream === null) {
            if ($frame->streamId > $this->requests->lastClientStreamId()) {
                throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'WINDOW_UPDATE received for an idle stream.');
            }

            return;
        }
        $this->flow->updateStreamSend($stream, $increment);
        $this->output->flush();
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function processBufferedFrames(string $data): void
    {
        foreach ($this->parser->push($data, $this->limits->maxFramesPerTurn) as $frame) {
            if ($this->closed) {
                return;
            }
            $this->processFrameSafely($frame);
        }

        if ($this->closed || !$this->parser->hasCompleteFrame() || $this->parserDeferred !== null) {
            return;
        }

        $this->parserDeferred = $this->loop->defer(function (int $handle): void {
            if ($this->parserDeferred !== $handle) {
                return;
            }
            $this->parserDeferred = null;
            $this->pump();
        });
    }

    private function processFrame(Frame $frame): void
    {
        match ($frame->knownType()) {
            FrameType::DATA => $this->requests->handleData($frame),
            FrameType::HEADERS => $this->requests->handleHeaders($frame),
            FrameType::PRIORITY => $this->handlePriority($frame),
            FrameType::RST_STREAM => $this->handleReset($frame),
            FrameType::SETTINGS => $this->handleSettings($frame),
            FrameType::PUSH_PROMISE => throw new ConnectionError(
                ErrorCode::PROTOCOL_ERROR,
                'Clients cannot send PUSH_PROMISE to an HTTP/2 server.',
            ),
            FrameType::PING => $this->handlePing($frame),
            FrameType::GOAWAY => $this->handleGoAway($frame),
            FrameType::WINDOW_UPDATE => $this->handleWindowUpdate($frame),
            FrameType::CONTINUATION => $this->requests->handleContinuation($frame),
            null => null,
        };
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function processFrameSafely(Frame $frame): void
    {
        try {
            if ($this->requests->hasOpenHeaderBlock() && $frame->knownType() !== FrameType::CONTINUATION) {
                throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 header block was interrupted before END_HEADERS.');
            }
            if ($this->firstFrame) {
                $this->validateFirstFrame($frame);
                $this->firstFrame = false;
            }

            $this->controlBudget->consume($frame->knownType());
            $this->processFrame($frame);
        } catch (StreamError $error) {
            $this->handleStreamError($error);
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function pump(): void
    {
        if ($this->closed) {
            return;
        }

        try {
            $data = $this->consumePreface($this->connection->read());
            if (!$this->prefaceComplete) {
                return;
            }

            $this->processBufferedFrames($data);
        } catch (ConnectionError $error) {
            $this->failConnection($error->errorCode);
        } catch (Throwable) {
            $this->failConnection(ErrorCode::INTERNAL_ERROR);
        }
    }

    private function requestStream(int $id): ?Http2Stream
    {
        return $this->requests->stream($id);
    }

    private function touch(Http2Stream $stream): void
    {
        if ($stream->localOpen() || $stream->remoteOpen()) {
            $this->requests->touch($stream);
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     */
    private function validateFirstFrame(Frame $frame): void
    {
        if ($frame->knownType() !== FrameType::SETTINGS || $frame->streamId !== 0 || $frame->hasFlag(0x1)) {
            throw new ConnectionError(
                ErrorCode::PROTOCOL_ERROR,
                'First peer HTTP/2 frame must be non-ACK SETTINGS on stream zero.',
            );
        }
    }
}
