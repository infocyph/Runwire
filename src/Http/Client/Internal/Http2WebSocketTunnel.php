<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Internal\Http2WebSocketTransport;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\WebSocket\Internal\WebSocketClientHandshake;
use Infocyph\Runwire\WebSocket\WebSocketOptions;
use Infocyph\Runwire\WebSocket\WebSocketSession;
use RuntimeException;
use Throwable;

/** @internal Own the handshake and the two bounded half-streams until terminal completion. */
final class Http2WebSocketTunnel
{
    public readonly Http2WebSocketUpload $upload;

    private readonly ClientReceiveFlow $flow;

    /** @var Closure(?Throwable):void */
    private readonly Closure $onComplete;

    /** @var Closure(WebSocketSession):void */
    private readonly Closure $onOpen;

    private ?Http2WebSocketTransport $transport = null;

    /**
     * @param list<string> $protocols
     * @param callable(WebSocketSession):void $onOpen
     * @param callable(?Throwable):void $onComplete
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly ?ByteBudget $budget,
        private readonly WebSocketOptions $options,
        private readonly array $protocols,
        callable $onOpen,
        callable $onComplete,
    ) {
        $this->flow = new ClientReceiveFlow();
        $this->upload = new Http2WebSocketUpload($loop, $budget);
        $this->onOpen = $onOpen(...);
        $this->onComplete = $onComplete(...);
    }

    /** Attach the same bounded receive owner used by HTTP pull responses. */
    public function bodyObserver(): ClientResponseBodyObserver
    {
        return new ClientResponseBodyObserver($this->flow->receive(...), static function (): void {}, flow: $this->flow);
    }

    /** @throws \Throwable */
    public function complete(?Throwable $error): void
    {
        $this->transport?->retire();
        $this->transport = null;
        $this->flow->body->cancel();
        $this->upload->retire();

        try {
            ($this->onComplete)($error);
        } catch (Throwable) {
            // The completion observer never owns the multiplex transport.
        }
    }

    /** @throws \Throwable */
    public function finishRead(): void
    {
        $this->flow->body->finish();
    }

    /** @throws \InvalidArgumentException */
    public function headers(Headers $headers): Headers
    {
        return WebSocketClientHandshake::extendedConnectHeaders($headers, $this->protocols, $this->options->compressionEnabled());
    }

    /**
     * @param callable(\Infocyph\Runwire\Network\Enum\CloseReason):void $reset
     * @param callable():void $releaseDeadline
     * @throws \Throwable
     */
    public function open(
        int $status,
        Headers $headers,
        Http2ClientResponseParser $parser,
        callable $reset,
        callable $releaseDeadline,
    ): void {
        if ($parser->done()) {
            throw new RuntimeException('HTTP/2 WebSocket CONNECT ended before opening the tunnel.');
        }
        [$subprotocol, $compression] = WebSocketClientHandshake::verifyExtendedConnect(
            $status,
            $headers,
            $this->protocols,
            $this->options->compressionEnabled(),
        );
        $parser->useDuplexBody();
        $releaseDeadline();
        $this->transport = Http2WebSocketTransport::outbound($this->flow->body, $this->upload, $this->budget, $reset);
        ($this->onOpen)(WebSocketSession::forOutboundHttp2(
            $this->loop,
            $this->transport,
            $this->options->withCompression($compression),
            $subprotocol,
        ));
    }

    /** Report whether the peer completed its DATA half-stream. */
    public function peerEnded(): bool
    {
        return $this->flow->body->ended();
    }
}
