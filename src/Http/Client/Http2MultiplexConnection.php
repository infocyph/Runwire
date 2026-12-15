<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\Http\Client\Internal\ClientExchangeDeadline;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientMultiplexSession;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientRequestOwnershipTrait;
use Infocyph\Runwire\Http\Client\Internal\Http2ClientWritePumpTrait;
use Infocyph\Runwire\Http\Http2\FrameParser;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\Internal\VerifiedOutboundTlsPeers;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Experimental shared-socket HTTP/2 client transport on caller-verified TLS+h2.
 *
 * Does not dial sockets or pool across connections. Response callbacks own
 * only their stream; cancellation sends RST without terminating siblings.
 */
final class Http2MultiplexConnection
{
    use Http2ClientRequestOwnershipTrait;
    use Http2ClientWritePumpTrait;

    private readonly FrameParser $frames;

    private readonly Closure $readyCallback;

    private readonly Http2ClientMultiplexSession $session;

    /** @var Closure():void|null */
    private ?Closure $capacityObserver = null;

    private ?int $closeObserver = null;

    private bool $closing = false;

    private ?int $consumeHandle = null;

    private string $outgoing = '';

    private bool $ownsCallbacks = false;

    private bool $readyNotified = false;

    private bool $settled = false;

    private bool $started = false;

    /**
     * @param callable(Http2MultiplexConnection):void $onReady
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $connection,
        callable $onReady,
        int $maxConcurrentStreams = 16,
    ) {
        if ($connection->state() !== ConnectionState::OPEN
            || !$connection->isEncrypted()
            || $connection->negotiatedProtocol() !== 'h2') {
            throw new InvalidArgumentException('H2 multiplex transport requires an open verified TLS+h2 connection.');
        }
        $this->frames = new FrameParser();
        $this->readyCallback = Closure::fromCallable($onReady);
        $this->session = new Http2ClientMultiplexSession($maxConcurrentStreams);
    }

    /** Number of currently admitted responses across one established connection. */
    public function activeCount(): int
    {
        return $this->session->activeCount();
    }

    /** Return the number of currently admissible streams without allocating a stream. */
    public function availableStreamSlots(): int
    {
        return !$this->started || $this->settled || strlen($this->outgoing) > 240_000
            ? 0 : $this->session->availableStreamSlots();
    }

    /**
     * Cancel only the selected response, retaining unrelated stream owners.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    public function cancel(int $streamId): void
    {
        if ($this->isSettled()) {
            return;
        }

        try {
            $this->queue($this->session->cancel($streamId));
            $this->retireDrained();
            $this->pump();
        } finally {
            $this->capacityObserver?->__invoke();
        }
    }

    /**
     * Abort one owned socket and complete every pending stream exactly once.
     * @throws \Throwable
     */
    public function close(?Throwable $error = null): void
    {
        if ($this->closing) {
            return;
        }
        $first = !$this->settled;
        $this->settled = true;
        $this->closing = true;

        try {
            $this->retireTransport($first, $error);
        } finally {
            $this->closing = false;
        }
    }

    /** Return whether the protocol owner has retired. */
    public function closed(): bool
    {
        return $this->settled;
    }

    /** Whether a terminal native cleanup is currently executing. */
    public function closing(): bool
    {
        return $this->closing;
    }

    /**
     * @internal Install a pool-owned wakeup before starting the connection.
     * @param callable():void $observer
     * @throws \LogicException
     */
    public function observeCapacity(callable $observer): void
    {
        if ($this->started || $this->capacityObserver !== null) {
            throw new \LogicException('H2 capacity observer must be installed once before start.');
        }
        $this->capacityObserver = $observer(...);
    }

    /**
     * Admit one verified same-origin request after the peer SETTINGS arrived.
     *
     * @param callable(int,\Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Throwable):void $onComplete
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function request(
        ClientRequest $request,
        callable $onHeaders,
        callable $onBody,
        callable $onComplete,
    ): int {
        if ($this->availableStreamSlots() === 0) {
            throw new RuntimeException('H2 multiplex connection is not available for request admission.');
        }
        VerifiedOutboundTlsPeers::assertOrigin($this->connection, $request->uriForSend());
        $seconds = ClientExchangeDeadline::seconds($request, 'HTTP/2');
        $streamId = 0;
        $watchers = $this->watchAdmission($request, $seconds, $streamId);

        try {
            $result = $this->session->request(
                $request,
                $onHeaders,
                $onBody,
                function (?Throwable $error) use (&$streamId, $onComplete): void {
                    $failure = ConnectionCallbackDispatcher::retire(null, function () use (&$streamId): void {
                        $this->releaseRequest($streamId);
                    });
                    $onComplete($error ?? $failure);
                    if ($failure !== null) {
                        throw $failure;
                    }
                },
            );
        } catch (Throwable $error) {
            $this->rollbackAdmission($watchers, $error);
            ConnectionCallbackDispatcher::retire($error, $this->retireDrained(...));

            throw $error;
        }

        $streamId = $result['stream'];
        $this->requestWatchers[$streamId] = $watchers;

        try {
            $this->queue($result['wire']);
        } catch (Throwable $error) {
            // HPACK state has advanced; the transport cannot safely skip the block.
            $this->close($error);

            throw $error;
        }
        $this->attachUploadWakeup($streamId, $request);
        $this->pump();

        return $streamId;
    }

    /**
     * Resume temporarily starved upload production without polling.
     * @throws \Throwable
     */
    public function resumeUpload(?int $stream = null): void
    {
        if ($this->started && !$this->settled) {
            $this->session->resumeUpload($stream);
            $this->pump();
        }
    }

    /**
     * Claim the socket callbacks and publish the HTTP/2 preface exactly once.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    public function start(): void
    {
        if ($this->started || $this->settled || !$this->connection->isPoolIdleSafe()) {
            throw new InvalidArgumentException('H2 multiplex connection requires a fresh verified socket.');
        }
        $this->started = true;
        $this->queue($this->session->start());

        try {
            $this->connection->handoffCallbacks(
                $this,
                function (): void {
                    $this->consume();
                },
                function (): void {
                    $this->pump();
                },
                function (): void {
                    $this->close(new RuntimeException('HTTP/2 multiplex peer closed before response completion.'));
                },
            );
            if ($this->isSettled()) {
                return;
            }
            $this->ownsCallbacks = true;
            $this->closeObserver = $this->connection->registerCloseObserver(function (): void {
                $this->close(new RuntimeException('HTTP/2 multiplex transport was closed.'));
            });
            $this->pump();
        } catch (Throwable $error) {
            $this->close($error);
        }
    }

    /**
     * @throws \Throwable
     */
    private function consume(): void
    {
        if ($this->isSettled() || $this->consumeHandle !== null) {
            return;
        }

        try {
            for ($turn = 0; $turn < 8; ++$turn) {
                $bytes = $this->connection->receivedBytes() > 0
                    ? $this->connection->read(8_192)
                    : '';
                $this->processFrames($bytes);
                if ($this->isSettled()) {
                    return;
                }
                if ($this->connection->receivedBytes() === 0 && !$this->frames->hasCompleteFrame()) {
                    break;
                }
            }
            $this->pump();
            $this->scheduleConsume();
        } catch (Throwable $error) {
            $this->close($error);
        } finally {
            $this->capacityObserver?->__invoke();
        }
    }

    private function isSettled(): bool
    {
        return $this->settled;
    }

    private function notifyUnpressured(bool $pressured): void
    {
        if ($pressured && strlen($this->outgoing) <= 240_000) {
            $this->capacityObserver?->__invoke();
        }
    }

    /**
     * Dispatch frames and emit connection-ready callback after validated SETTINGS.
     * @throws \Throwable
     */
    private function processFrames(string $bytes): void
    {
        foreach ($this->frames->push($bytes, 32) as $frame) {
            $this->queue($this->session->receive($frame));
            if (!$this->readyNotified && $this->session->ready()) {
                $this->readyNotified = true;
                ($this->readyCallback)($this);
            }
            $this->retireDrained();
            if ($this->isSettled()) {
                return;
            }
        }
    }

    /** @throws \Throwable */
    private function pump(): void
    {
        $pressured = strlen($this->outgoing) > 240_000;

        try {
            $this->pumpTransport();
        } catch (Throwable $error) {
            $this->close($error);
        } finally {
            $this->notifyUnpressured($pressured);
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function queue(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }
        if (strlen($bytes) > 262_144 - strlen($this->outgoing)) {
            throw new RuntimeException('H2 multiplex transport control queue exceeded its memory budget.');
        }
        $this->outgoing .= $bytes;
    }

    /** @throws \Throwable */
    private function retireContinuations(): void
    {
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            function (): void {
                if ($this->consumeHandle !== null) {
                    $this->loop->cancel($this->consumeHandle);
                    $this->consumeHandle = null;
                }
            },
            function (): void {
                if ($this->pumpHandle !== null) {
                    $this->loop->cancel($this->pumpHandle);
                    $this->pumpHandle = null;
                }
            },
        );
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Retire a GOAWAY/draining connection after its last accepted response settles.
     * @throws \Throwable
     */
    private function retireDrained(): void
    {
        if (!$this->settled && $this->session->retiring() && $this->session->activeCount() === 0) {
            $this->close();
        }
    }

    /** @throws \Throwable */
    private function retireTransport(bool $first, ?Throwable $error): void
    {
        $failure = $first ? ConnectionCallbackDispatcher::retire(null, function () use ($error): void {
            $this->session->close($error);
        }) : null;
        foreach (array_keys($this->requestWatchers) as $streamId) {
            $failure = ConnectionCallbackDispatcher::retire($failure, function () use ($streamId): void {
                $this->releaseRequest($streamId);
            });
        }
        $failure = ConnectionCallbackDispatcher::retire(
            $failure,
            $this->retireContinuations(...),
            function (): void {
                if ($this->closeObserver !== null) {
                    $this->connection->unregisterCloseObserver($this->closeObserver);
                    $this->closeObserver = null;
                }
            },
            function (): void {
                if ($this->ownsCallbacks) {
                    $this->connection->releaseCallbacks($this);
                    $this->ownsCallbacks = false;
                }
            },
        );
        if ($first && $error instanceof ConnectionError && $this->outgoing === '' && $this->connection->pendingWriteBytes() === 0) {
            try {
                $this->connection->write(FrameWriter::encode(FrameWriter::goAway(0, $error->errorCode)));
            } catch (Throwable) {
                // Best effort only: preserve the protocol error and abort even if the peer is gone.
            }
        }

        $observer = $this->capacityObserver;
        $this->capacityObserver = null;
        $this->outgoing = '';
        $failure = ConnectionCallbackDispatcher::retire($failure, $this->connection->abort(...));
        if ($observer !== null) {
            $failure = ConnectionCallbackDispatcher::retire($failure, $observer);
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @throws \Throwable */
    private function scheduleConsume(): void
    {
        if ($this->isSettled() || ($this->connection->receivedBytes() === 0 && !$this->frames->hasCompleteFrame())) {
            return;
        }
        $this->consumeHandle = $this->loop->defer(function (int $handle): void {
            if ($this->consumeHandle === $handle) {
                $this->consumeHandle = null;
                $this->consume();
            }
        });
    }
}
