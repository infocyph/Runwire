<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;

/**
 * Client-facing connected and unconnected UDP API.
 *
 * Reuses the exact DatagramListener nonblocking watcher and boundary engine.
 */
final class DatagramClient
{
    private ?LoopInterface $deadlineLoop = null;

    private ?int $deadlineTimer = null;

    private function __construct(private readonly DatagramListener $socket) {}

    /**
     * Bind an unconnected UDP client, accepting any remote peer via sendTo().
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    public static function bind(string $address, ?DatagramOptions $options = null): self
    {
        return new self(DatagramListener::bind($address, $options));
    }

    /**
     * Open a connected UDP client at an explicitly numeric destination.
     * @throws \Infocyph\Runwire\Exception\ListenerException
     */
    public static function connect(string $remote, ?DatagramOptions $options = null): self
    {
        return new self(DatagramListener::connect($remote, $options));
    }

    /** Return local UDP endpoint metadata. */
    public function address(): string
    {
        return $this->socket->address();
    }

    /**
     * Release the underlying socket and any loop watchers idempotently.
     * @throws \Throwable
     */
    public function close(): void
    {
        $failure = ConnectionCallbackDispatcher::retire(
            null,
            function (): void {
                if ($this->deadlineLoop !== null && $this->deadlineTimer !== null) {
                    $this->deadlineLoop->cancel($this->deadlineTimer);
                }
                $this->deadlineTimer = null;
                $this->deadlineLoop = null;
            },
            $this->socket->close(...),
        );
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Return the optional connected destination. */
    public function connectedPeer(): ?string
    {
        return $this->socket->connectedPeer();
    }

    /**
     * Observable UDP pressure, not a measurement of network or kernel loss.
     * @return array{receivedDatagrams:int,rejectedDatagrams:int,receiveBatchLimitHits:int,sendOutcomes:array<string,int>,kernelDroppedDatagrams:null}
     */
    public function diagnostics(): array
    {
        return $this->socket->diagnostics();
    }

    /** Return whether this client has released its single owned UDP socket. */
    public function isClosed(): bool
    {
        return $this->socket->isClosed();
    }

    /** Return accepted datagrams, excluding truncated payloads. */
    public function receivedDatagrams(): int
    {
        return $this->socket->receivedDatagrams();
    }

    /**
     * Await one bounded UDP response or a deadline, then close owned watchers.
     *
     * @param callable(Datagram,self):void $onDatagram
     * @param callable(self):void $onTimeout
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function receiveOnce(
        LoopInterface $loop,
        float $seconds,
        callable $onDatagram,
        callable $onTimeout,
    ): void {
        if (!is_finite($seconds) || $seconds <= 0) {
            throw new \InvalidArgumentException('UDP receive deadline must be finite and positive.');
        }
        $this->start($loop, function (Datagram $packet) use ($onDatagram): void {
            $this->close();
            $onDatagram($packet, $this);
        });
        $this->deadlineLoop = $loop;

        try {
            $this->deadlineTimer = $loop->delay($seconds, function () use ($onTimeout): void {
                $this->close();
                $onTimeout($this);
            });
        } catch (\Throwable $error) {
            try {
                $this->close();
            } finally {
                throw $error;
            }
        }
    }

    /** Return datagrams rejected by invalid metadata or size limits. */
    public function rejectedDatagrams(): int
    {
        return $this->socket->rejectedDatagrams();
    }

    /**
     * Send one datagram to the connected destination.
     * @throws \LogicException
     */
    public function send(string $payload): DatagramWriteResult
    {
        return $this->socket->send($payload);
    }

    /** Send one bounded datagram to a specific peer without connecting. */
    public function sendTo(string $payload, string $peer): DatagramWriteResult
    {
        return $this->socket->sendTo($payload, $peer);
    }

    /**
     * Register one bounded receive callback on the shared datagram engine.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function start(LoopInterface $loop, callable $completion): void
    {
        $this->socket->start($loop, function (Datagram $datagram) use ($completion): void {
            $completion($datagram, $this);
        });
    }
}
