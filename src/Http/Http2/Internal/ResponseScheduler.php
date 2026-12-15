<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2\Internal;

use Closure;
use Infocyph\Runwire\Http\Enum\AdaptiveLoadState;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Limits;
use Infocyph\Runwire\Http\Http2\Http2ResponseWriter;
use Infocyph\Runwire\Http\Http2\PeerSettings;
use Infocyph\Runwire\Http\Internal\AdaptiveLoadSample;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\Internal\ByteQueue;
use Infocyph\Runwire\Network\WriteResult;
use LogicException;

/**
 * Schedules bounded HTTP/2 response frames across active streams.
 */
final class ResponseScheduler
{
    private const int ADAPTIVE_ACTIVE_STREAM_BASELINE = 32;

    private const int ADAPTIVE_QUEUE_BASELINE_BYTES = 262_144;

    private const int INITIAL_RESPONSE_WIRE_BYTES = 1_024;

    private const int OUTBOUND_FRAME_SIZE = 16_384;

    private const int WIRE_CHUNK_BYTES = self::OUTBOUND_FRAME_SIZE + 9;

    /** @var Closure(Http2Stream): void */
    private readonly Closure $activityCallback;

    private readonly AdaptiveResponseStrategy $adaptiveResponse;

    /** @var Closure(Http2Stream): void */
    private readonly Closure $cleanupClosed;

    /** @var Closure(): void */
    private readonly Closure $readyCallback;

    /** @var Closure(int): ?Http2Stream */
    private readonly Closure $streamLookup;

    private readonly ByteQueue $wireQueue;

    /** @var Closure(): int */
    private Closure $activeStreamCount;

    private ?LoopInterface $continuationLoop = null;

    private ?int $flushDeferred = null;

    /** @var array<int, true> */
    private array $flushQueue = [];

    private int $pendingStreamBytes = 0;

    /** @var array<int, true> */
    private array $pressuredStreams = [];

    private bool $transportPressured = false;

    /**
     * @param callable(int): ?Http2Stream $streamLookup
     * @param callable(Http2Stream): void $cleanupClosed
     * @param callable(): void $readyCallback
     * @param callable(Http2Stream): void $activityCallback
     * @throws \LogicException
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Http2Limits $limits,
        private readonly PeerSettings $peerSettings,
        private readonly Encoder $encoder,
        private readonly FlowController $flow,
        callable $streamLookup,
        callable $cleanupClosed,
        callable $readyCallback,
        callable $activityCallback,
        private readonly ?\Closure $outboundDataCredit = null,
    ) {
        $this->activeStreamCount = static fn(): int => 0;
        $lookupClosure = Closure::fromCallable($streamLookup);
        $this->streamLookup = $lookupClosure;
        $cleanupClosure = Closure::fromCallable($cleanupClosed);
        $this->cleanupClosed = $cleanupClosure;
        $readyClosure = Closure::fromCallable($readyCallback);
        $this->readyCallback = $readyClosure;
        $activityClosure = Closure::fromCallable($activityCallback);
        $this->activityCallback = $activityClosure;
        $this->adaptiveResponse = new AdaptiveResponseStrategy(policy: $limits->adaptive);
        $this->wireQueue = new ByteQueue($connection->bufferBudget());
        $connection->onDrain(fn() => $this->handleTransportDrain());
    }

    /**
     * Return the current HTTP/2 adaptive response state.
     */
    public function adaptiveState(): AdaptiveLoadState
    {
        return $this->adaptiveResponse->state();
    }

    /**
     * Clear all queued response and wire state.
     */
    public function cleanup(): void
    {
        $this->wireQueue->clear();
        $this->flushQueue = [];
        $this->pressuredStreams = [];
        $this->pendingStreamBytes = 0;
        $this->transportPressured = false;
        $this->cancelContinuation();
    }

    /**
     * Discard all pending output owned by a stream.
     */
    public function discardStream(Http2Stream $stream): void
    {
        $bytes = $stream->outbound->bytes();
        $this->pendingStreamBytes = max(0, $this->pendingStreamBytes - $bytes);
        unset($this->flushQueue[$stream->id], $this->pressuredStreams[$stream->id]);
    }

    /**
     * Flush schedulable response data to the transport.
     * @throws \Throwable
     */
    public function flush(): void
    {
        if ($this->flushDeferred !== null || !$this->canFlush(0)) {
            return;
        }

        $frames = 0;
        $stalled = 0;
        while ($this->canFlush($frames)) {
            if (!$this->flushNextStream($frames, $stalled)) {
                break;
            }
        }

        if ($frames === $this->limits->maxFramesPerFlush) {
            $this->scheduleContinuation();
        }
        $this->relieveStreams();
    }

    /**
     * Send one control frame through the transport scheduler.
     * @throws \OverflowException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function sendControl(Frame $frame): WriteResult
    {
        return $this->sendFrame($frame);
    }

    /**
     * Replace the active-stream count source after request-stream ownership is initialized.
     *
     * @internal
     */
    public function setActiveStreamCount(callable $activeStreamCount): void
    {
        /** @var Closure(): int $activeCountClosure */
        $activeCountClosure = Closure::fromCallable($activeStreamCount);
        $this->activeStreamCount = $activeCountClosure;
    }

    /**
     * Bind the connection owner for bounded deferred flush continuation.
     * @internal
     * @throws \LogicException
     */
    public function setContinuationLoop(LoopInterface $loop): void
    {
        if ($this->continuationLoop !== null && $this->continuationLoop !== $loop) {
            throw new LogicException('HTTP/2 response scheduler loop cannot be replaced.');
        }
        $this->continuationLoop = $loop;
    }

    /**
     * Determine whether transport backpressure is active.
     */
    public function transportPressured(): bool
    {
        return $this->transportPressured;
    }

    /**
     * Determine whether no encoded wire data remains queued.
     */
    public function wireIdle(): bool
    {
        return $this->wireQueue->isEmpty();
    }

    /**
     * Create a response writer bound to an HTTP/2 stream.
     */
    public function writer(Http2Stream $stream, string $method, callable $onEnd): Http2ResponseWriter
    {
        return new Http2ResponseWriter(
            $method,
            fn(int $status, array $headers) => $this->sendHeaders($stream, $status, $headers),
            fn(string $data, bool $end) => $this->queueData($stream, $data, $end),
            function (Closure $callback) use ($stream): void {
                $stream->drainCallback = $callback;
            },
            $onEnd,
            fn(array $headers, string $data): ?WriteResult => $this->sendInitialResponse($stream, $headers, $data),
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function adaptiveInitialResponseWireLimit(): int
    {
        $queueCapacity = max(1, min(
            self::ADAPTIVE_QUEUE_BASELINE_BYTES,
            $this->limits->maxPendingResponseBytesPerConnection,
        ));
        $activeCapacity = max(1, min(
            self::ADAPTIVE_ACTIVE_STREAM_BASELINE,
            $this->limits->maxConcurrentStreams,
        ));
        $sample = AdaptiveLoadSample::fromCounters(
            pressured: $this->transportPressured
                || !$this->wireQueue->isEmpty()
                || $this->pressuredStreams !== [],
            queuedBytes: $this->pendingStreamBytes + $this->wireQueue->bytes(),
            queueCapacityBytes: $queueCapacity,
            activeWork: ($this->activeStreamCount)(),
            activeCapacity: $activeCapacity,
        );

        return min(self::INITIAL_RESPONSE_WIRE_BYTES, $this->adaptiveResponse->wireLimit($sample));
    }

    private function blocked(): bool
    {
        return $this->transportPressured || !$this->wireQueue->isEmpty();
    }

    private function cancelContinuation(): void
    {
        $handle = $this->flushDeferred;
        $this->flushDeferred = null;
        if ($handle !== null) {
            $this->continuationLoop?->cancel($handle);
        }
    }

    private function canFlush(int $frames): bool
    {
        return $this->flushQueue !== []
            && $frames < $this->limits->maxFramesPerFlush
            && !$this->blocked();
    }

    private function closedResult(): WriteResult
    {
        return new WriteResult(WriteState::CLOSED, 0);
    }

    /**
     * @throws \LogicException
     */
    private function completeInitialResponse(
        Http2Stream $stream,
        int $dataBytes,
        WriteResult $result,
    ): WriteResult {
        if ($dataBytes > 0) {
            $this->flow->consumeSend($stream, $dataBytes);
        }
        if ($result->pressured()) {
            $this->transportPressured = true;
        }

        $stream->localEnd();
        $callback = $stream->remoteOpen() ? $this->activityCallback : $this->cleanupClosed;
        $callback($stream);

        return new WriteResult(
            $result->pressured() ? WriteState::PRESSURED : WriteState::ACCEPTED,
            0,
        );
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @throws \InvalidArgumentException
     */
    private function encodeInitialResponse(Http2Stream $stream, array $headers, string $data): string
    {
        $dataBytes = strlen($data);
        $block = $this->encoder->encode($headers);
        $wire = FrameWriter::encode(new Frame(
            FrameType::HEADERS->value,
            $dataBytes === 0 ? 0x5 : 0x4,
            $stream->id,
            $block,
        ));
        if ($dataBytes > 0) {
            $wire .= FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, $stream->id, $data));
        }

        return $wire;
    }

    private function fitsResponseLimits(Http2Stream $stream, int $bytes): bool
    {
        if ($bytes > $this->limits->maxPendingResponseBytesPerStream - $stream->outbound->bytes()) {
            return false;
        }

        return $bytes <= min(
            $this->limits->maxPendingResponseBytesPerConnection
                - $this->pendingStreamBytes
                - $this->wireQueue->bytes(),
            $stream->outbound->budgetAvailable(),
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function flushEnd(Http2Stream $stream): bool
    {
        if (!$stream->endPending) {
            return false;
        }
        $result = $this->sendFrame(new Frame(FrameType::DATA->value, 0x1, $stream->id));
        if (!$result->accepted()) {
            return false;
        }
        $stream->endPending = false;
        $stream->localEnd();
        ($this->cleanupClosed)($stream);

        return true;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function flushNextStream(int &$frames, int &$stalled): bool
    {
        $stream = $this->nextStream();
        if ($stream === null) {
            return true;
        }
        $progress = $this->flushOne($stream);
        if (!$stream->outbound->isEmpty() || $stream->endPending) {
            $this->flushQueue[$stream->id] = true;
        }
        if ($progress) {
            ++$frames;
            $stalled = 0;

            return true;
        }

        return ++$stalled < count($this->flushQueue) + 1;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function flushOne(Http2Stream $stream): bool
    {
        if ($stream->outbound->isEmpty()) {
            return $this->flushEnd($stream);
        }
        $available = min(
            $this->flow->availableSend($stream),
            $this->peerSettings->maxFrameSize,
            self::OUTBOUND_FRAME_SIZE,
        );
        if ($available <= 0) {
            return false;
        }

        $chunk = $stream->outbound->front($available);
        $end = $stream->endPending && strlen($chunk) === $stream->outbound->bytes();
        $result = $this->sendFrame(new Frame(FrameType::DATA->value, $end ? 0x1 : 0, $stream->id, $chunk));
        if (!$result->accepted()) {
            return false;
        }

        $bytes = strlen($chunk);
        $stream->outbound->discard($bytes);
        $this->pendingStreamBytes -= $bytes;
        $this->flow->consumeSend($stream, $bytes);
        ($this->outboundDataCredit)?->__invoke($bytes);
        if ($end) {
            $stream->endPending = false;
            $stream->localEnd();
            ($this->cleanupClosed)($stream);
        }

        return true;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function flushWireChunk(): bool
    {
        $chunk = $this->wireQueue->front(min(self::WIRE_CHUNK_BYTES, $this->wireQueue->bytes()));
        $result = $this->connection->write($chunk);
        if (!$result->accepted()) {
            $this->transportPressured = true;

            return false;
        }
        $this->wireQueue->discard(strlen($chunk));
        if ($result->pressured()) {
            $this->transportPressured = true;

            return false;
        }

        return true;
    }

    /**
     * @throws \Throwable
     */
    private function handleTransportDrain(): void
    {
        $this->transportPressured = false;
        while (!$this->wireQueue->isEmpty()) {
            if (!$this->flushWireChunk()) {
                return;
            }
        }
        $this->flush();
        $this->relieveStreams();
        ($this->readyCallback)();
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return list<Frame>|null
     * @throws \InvalidArgumentException
     */
    private function headerFrames(Http2Stream $stream, array $headers): ?array
    {
        $bytes = $this->headerListBytes($headers);
        $peerLimit = $this->peerSettings->maxHeaderListSize ?? PHP_INT_MAX;
        if ($bytes > min($peerLimit, $this->limits->maxHeaderListBytes)) {
            return null;
        }

        $block = $this->encoder->encode($headers);
        if (strlen($block) > $this->limits->maxHeaderBlockBytes) {
            return null;
        }

        $frameSize = max(1, min($this->peerSettings->maxFrameSize, self::OUTBOUND_FRAME_SIZE));
        $chunks = str_split($block, $frameSize) ?: [''];
        $frames = [];
        $type = FrameType::HEADERS;
        foreach ($chunks as $index => $chunk) {
            $last = $index === count($chunks) - 1;
            $frames[] = new Frame($type->value, $last ? 0x4 : 0, $stream->id, $chunk);
            $type = FrameType::CONTINUATION;
        }

        return $frames;
    }

    /** @param list<array{0: string, 1: string}> $headers */
    private function headerListBytes(array $headers): int
    {
        $bytes = 0;
        foreach ($headers as [$name, $value]) {
            $bytes += 32 + strlen($name) + strlen($value);
        }

        return $bytes;
    }

    private function initialResponseAvailable(Http2Stream $stream): bool
    {
        return !$this->blocked()
            && $this->flushQueue === []
            && $stream->outbound->isEmpty()
            && !$stream->endPending;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function initialResponseIntent(
        Http2Stream $stream,
        int $headerBytes,
        int $dataBytes,
    ): ?int {
        $wireLimit = $this->adaptiveInitialResponseWireLimit();
        if (!$this->initialResponseAvailable($stream)) {
            return null;
        }

        $wireIntentBytes = $headerBytes + $dataBytes + ($dataBytes === 0 ? 9 : 18);
        if ($headerBytes > $this->limits->maxHeaderBlockBytes
            || $wireIntentBytes > $wireLimit
            || $wireIntentBytes > $this->connection->availableWriteBytes()) {
            return null;
        }
        if ($dataBytes === 0) {
            return $wireIntentBytes;
        }
        if (!$this->fitsResponseLimits($stream, $dataBytes)) {
            return null;
        }

        $available = min(
            $this->flow->availableSend($stream),
            $this->peerSettings->maxFrameSize,
            self::OUTBOUND_FRAME_SIZE,
        );

        return $dataBytes <= $available ? $wireIntentBytes : null;
    }

    private function nextStream(): ?Http2Stream
    {
        $streamId = array_key_first($this->flushQueue);
        if ($streamId === null) {
            return null;
        }
        unset($this->flushQueue[$streamId]);
        $stream = ($this->streamLookup)($streamId);

        return $stream instanceof Http2Stream && $stream->localOpen() ? $stream : null;
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function queueData(Http2Stream $stream, string $data, bool $end): WriteResult
    {
        if (!$stream->localOpen()) {
            return $this->closedResult();
        }
        if (!$this->fitsResponseLimits($stream, strlen($data))) {
            return new WriteResult(WriteState::REJECTED_LIMIT, $stream->outbound->bytes());
        }

        if ($data !== '') {
            $stream->outbound->append($data);
            $this->pendingStreamBytes += strlen($data);
        }
        $stream->endPending = $stream->endPending || $end;
        if ($data !== '' || $end) {
            $this->flushQueue[$stream->id] = true;
        }
        $this->flush();
        ($this->activityCallback)($stream);

        return $this->streamWriteResult($stream);
    }

    /**
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function queueWire(string $wire): WriteResult
    {
        if (strlen($wire) > min(
            $this->limits->maxWireQueueBytes - $this->wireQueue->bytes(),
            $this->wireQueue->budgetAvailable(),
        )) {
            $this->connection->abort(CloseReason::WRITE_ERROR);

            return $this->closedResult();
        }
        $this->wireQueue->append($wire);
        $this->transportPressured = true;

        return new WriteResult(WriteState::PRESSURED, $this->wireQueue->bytes());
    }

    private function relieveStream(int $streamId): void
    {
        $stream = ($this->streamLookup)($streamId);
        if (!$stream instanceof Http2Stream) {
            unset($this->pressuredStreams[$streamId]);

            return;
        }
        if ($stream->outbound->bytes() > $this->limits->responseLowWatermarkBytes) {
            return;
        }
        $stream->writePressured = false;
        unset($this->pressuredStreams[$streamId]);
        ($stream->drainCallback)?->__invoke();
    }

    private function relieveStreams(): void
    {
        if ($this->blocked()) {
            return;
        }
        foreach (array_keys($this->pressuredStreams) as $streamId) {
            $this->relieveStream($streamId);
        }
    }

    /**
     * @throws \Throwable
     */
    private function scheduleContinuation(): void
    {
        if (!$this->canFlush(0)) {
            return;
        }
        $this->flushDeferred ??= $this->continuationLoop?->defer(function (int $handle): void {
            if ($this->flushDeferred !== $handle) {
                return;
            }
            $this->flushDeferred = null;
            $this->flush();
        });
    }

    /**
     * @throws \OverflowException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function sendFrame(Frame $frame): WriteResult
    {
        $wire = FrameWriter::encode($frame);
        if (!$this->wireQueue->isEmpty()) {
            return $this->queueWire($wire);
        }
        $result = $this->connection->write($wire);
        if ($result->state === WriteState::REJECTED_LIMIT) {
            return $this->queueWire($wire);
        }
        if ($result->pressured()) {
            $this->transportPressured = true;
        }

        return $result;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @throws \LogicException
     * @throws \Throwable
     */
    private function sendHeaders(Http2Stream $stream, int $status, array $headers): WriteResult
    {
        if (!$stream->localOpen()) {
            return $this->closedResult();
        }
        if (($headers[0] ?? null) !== [':status', (string) $status]) {
            throw new LogicException('HTTP/2 response status pseudo-header is inconsistent.');
        }

        $frames = $this->headerFrames($stream, $headers);
        if ($frames === null) {
            return new WriteResult(WriteState::REJECTED_LIMIT, $stream->outbound->bytes());
        }

        $pressured = false;
        foreach ($frames as $frame) {
            $result = $this->sendFrame($frame);
            if (!$result->accepted()) {
                return $result;
            }
            $pressured = $pressured || $result->pressured();
        }

        ($this->activityCallback)($stream);

        return new WriteResult(
            $pressured ? WriteState::PRESSURED : WriteState::ACCEPTED,
            $stream->outbound->bytes(),
        );
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    private function sendInitialResponse(Http2Stream $stream, array $headers, string $data): ?WriteResult
    {
        if (!$stream->localOpen()) {
            return $this->closedResult();
        }

        $headerBytes = $this->headerListBytes($headers);
        $peerLimit = $this->peerSettings->maxHeaderListSize ?? PHP_INT_MAX;
        if ($headerBytes > min($peerLimit, $this->limits->maxHeaderListBytes)) {
            return new WriteResult(WriteState::REJECTED_LIMIT, $stream->outbound->bytes());
        }

        $dataBytes = strlen($data);
        $wireIntentBytes = $this->initialResponseIntent($stream, $headerBytes, $dataBytes);
        if ($wireIntentBytes === null) {
            return null;
        }

        $wire = $this->encodeInitialResponse($stream, $headers, $data);
        if (strlen($wire) > $wireIntentBytes) {
            throw new LogicException('HTTP/2 one-shot wire encoding exceeded its conservative bound.');
        }

        $result = $this->connection->write($wire);
        if (!$result->accepted()) {
            return $result;
        }

        return $this->completeInitialResponse($stream, $dataBytes, $result);
    }

    private function streamWriteResult(Http2Stream $stream): WriteResult
    {
        $pressured = $stream->outbound->bytes() >= $this->limits->responseHighWatermarkBytes
            || $this->transportPressured
            || !$this->wireQueue->isEmpty();
        if ($pressured) {
            $stream->writePressured = true;
            $this->pressuredStreams[$stream->id] = true;
        }

        return new WriteResult(
            $pressured ? WriteState::PRESSURED : WriteState::ACCEPTED,
            $stream->outbound->bytes(),
        );
    }
}
