<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use RuntimeException;
use Throwable;
use WeakReference;

/** @internal Bounded HTTP/1 upgrade state; ownership transfers exactly once to WebSocketSession. */
final class WebSocketClientUpgrade
{
    private ?int $closeObserver = null;

    /** @var Closure(?WebSocketSession, ?Throwable): void|null */
    private ?Closure $completion;

    private string $head = '';

    private bool $settled = false;

    private bool $started = false;

    private ?CancellationSubscription $subscription = null;

    private ?int $timer = null;

    /**
     * @param array{wire:string,key:string,secure:bool,host:string,port:int} $request
     * @param list<string> $subprotocols
     * @param callable(?WebSocketSession, ?Throwable):void $completion
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connection $connection,
        private readonly array $request,
        private readonly array $subprotocols,
        private readonly WebSocketOptions $options,
        private readonly DialOptions $dialOptions,
        callable $completion,
    ) {
        $this->completion = Closure::fromCallable($completion);
    }

    /**
     * Begin the bounded outbound upgrade and transfer callbacks on success.
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function start(): void
    {
        if ($this->started || $this->settled) {
            return;
        }
        $this->started = true;

        try {
            $this->watchUpgrade();
            if ($this->isSettled()) {
                return;
            }
            $this->connection->onEof(function (): void {
                $this->fail(new RuntimeException('WebSocket peer ended its upgrade response.'));
            });
            if ($this->isSettled()) {
                return;
            }
            if (!$this->connection->write($this->request['wire'])->accepted()) {
                $this->fail(new RuntimeException('WebSocket upgrade could not be queued without overflow.'));

                return;
            }
            $this->connection->onData(function (): void {
                $this->consume();
            });
        } catch (Throwable $error) {
            if ($this->isSettled()) {
                throw $error;
            }
            $this->fail($error);
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function consume(): void
    {
        if ($this->settled) {
            return;
        }
        // Bound each read to the remaining header allowance plus a small
        // probe. Leave any coalesced WebSocket frames in the connection buffer
        // for the session after the upgrade ownership handoff.
        $remaining = 8_192 - strlen($this->head);
        $this->head .= $this->connection->read(max(1, $remaining + 1));
        $end = strpos($this->head, "\r\n\r\n");
        if ($end === false) {
            if (strlen($this->head) > 8_192) {
                $this->fail(new RuntimeException('WebSocket upgrade response header exceeds 8 KiB.'));
            }

            return;
        }
        if ($end + 4 > 8_192) {
            $this->fail(new RuntimeException('WebSocket upgrade response header exceeds 8 KiB.'));

            return;
        }

        try {
            [$selected, $compression] = WebSocketClientHandshake::verifyNegotiation(
                substr($this->head, 0, $end + 4),
                $this->request['key'],
                $this->subprotocols,
                $this->options->compressionEnabled(),
            );
            $session = new WebSocketSession(
                $this->loop,
                $this->connection,
                $this->options->withCompression($compression),
                $selected,
                substr($this->head, $end + 4),
                clientMode: true,
            );
        } catch (Throwable $error) {
            $this->fail($error);

            return;
        }
        $this->finish($session, null);
    }

    /**
     * @throws \Throwable
     */
    private function fail(Throwable $error): void
    {
        $this->finish(null, $error);
    }

    /**
     * @throws \Throwable
     */
    private function finish(?WebSocketSession $session, ?Throwable $error): void
    {
        if ($this->settled) {
            return;
        }
        $this->settled = true;
        $completion = $this->completion;
        $this->completion = null;
        $this->head = '';
        $failure = ConnectionCallbackDispatcher::retire(
            $error,
            $this->retireTimer(...),
            function (): void {
                $this->subscription?->unsubscribe();
                $this->subscription = null;
            },
            function (): void {
                if ($this->closeObserver !== null) {
                    $this->connection->unregisterCloseObserver($this->closeObserver);
                    $this->closeObserver = null;
                }
            },
        );
        if ($failure !== null) {
            $failure = ConnectionCallbackDispatcher::retire($failure, $this->connection->abort(...));
            $session = null;
        }
        $completion?->__invoke($session, $failure);
    }

    private function isSettled(): bool
    {
        return $this->settled;
    }

    /** @throws \Throwable */
    private function retireTimer(): void
    {
        $timer = $this->timer;
        if ($timer === null) {
            return;
        }

        try {
            $this->loop->cancel($timer);
        } catch (Throwable $failure) {
            try {
                $this->loop->cancel($timer);
            } catch (Throwable) {
                throw $failure;
            }
        }
        $this->timer = null;
    }

    private function settledAfterCancellationRegistration(): bool
    {
        return $this->isSettled();
    }

    /** @throws \Throwable */
    private function watchUpgrade(): void
    {
        $this->dialOptions->cancellation?->throwIfCancelled();
        $deadline = $this->dialOptions->deadline?->remainingSeconds();
        $tokenDeadline = $this->dialOptions->cancellation?->deadline()->remainingSeconds();
        $timeout = min($this->dialOptions->connectTimeoutSeconds, $deadline ?? INF, $tokenDeadline ?? INF);
        if ($timeout <= 0) {
            throw new RuntimeException('WebSocket upgrade deadline already expired.');
        }

        $owner = WeakReference::create($this);
        $this->timer = $this->loop->delay($timeout, static function () use ($owner): void {
            $upgrade = $owner->get();
            if ($upgrade instanceof self) {
                $upgrade->timer = null;
                $upgrade->fail(new RuntimeException('WebSocket upgrade timed out.'));
            }
        });
        $this->closeObserver = $this->connection->registerCloseObserver(function (): void {
            $this->fail(new RuntimeException('WebSocket peer closed before completing HTTP upgrade.'));
        });
        if ($this->isSettled()) {
            return;
        }

        $subscription = $this->dialOptions->cancellation?->onCancel(function (CancellationToken $token): void {
            $this->fail(new CancelledException($token->reason() ?? CancellationReason::HOST_CANCELLED));
        });
        if ($this->settledAfterCancellationRegistration()) {
            $subscription?->unsubscribe();
        } else {
            $this->subscription = $subscription;
        }
    }
}
