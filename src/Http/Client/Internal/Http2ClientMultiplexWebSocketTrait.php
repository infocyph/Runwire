<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\ClientResponseBodyObserver;
use Infocyph\Runwire\Http\Headers;
use RuntimeException;
use Throwable;

/** @internal Extended CONNECT admission and half-close ownership for the multiplex session. */
trait Http2ClientMultiplexWebSocketTrait
{
    /** @var array<int, Http2WebSocketTunnel> */
    private array $tunnels = [];

    /** @var array<int,true> */
    private array $writtenTunnels = [];

    /**
     * Complete tunnels after the transport has queued their final upload frame.
     * @throws \Throwable
     */
    public function finishWrittenTunnels(): void
    {
        $written = $this->writtenTunnels;
        $this->writtenTunnels = [];
        foreach (array_keys($written) as $stream) {
            $this->finish($stream, null);
        }
    }

    /**
     * @param callable(int):void $reset
     * @param callable(int):void $releaseDeadline
     * @param callable(?Throwable):void $onComplete
     * @return array{stream:int,wire:string}
     * @throws \Throwable
     */
    public function openWebSocket(
        ClientRequest $request,
        Http2WebSocketTunnel $tunnel,
        ClientResponseBodyObserver $observer,
        callable $reset,
        callable $releaseDeadline,
        callable $onComplete,
    ): array {
        if (!$this->webSocketConnectAvailable() || $this->availableStreamSlots() === 0) {
            throw new RuntimeException('HTTP/2 peer has no available WebSocket CONNECT admission.');
        }
        [$authority, $path] = $this->requestTarget($request);
        $id = $this->lastStreamId + 2;
        $response = new Http2ClientResponseParser(streamId: $id, sharedDecoder: $this->decoder);
        $consumer = new Http2ResponseConsumer(
            static function (int $status, Headers $headers) use ($tunnel, $response, $id, $reset, $releaseDeadline): void {
                $tunnel->open($status, $headers, $response, static fn() => $reset($id), static fn() => $releaseDeadline($id));
            },
            $observer,
        );
        $wire = $this->handshake->webSocketRequestOnStream($id, $authority, $path, $request->headers);
        $this->authority = $authority;
        $this->lastStreamId = $id;
        $this->uploads->add($id, $tunnel->upload);
        $this->tunnels[$id] = $tunnel;
        $this->streams[$id] = [
            'response' => $response,
            'consumer' => $consumer,
            'headers' => $consumer->headers(...),
            'body' => $consumer->body(...),
            'complete' => $onComplete(...),
        ];

        return ['stream' => $id, 'wire' => $wire];
    }

    /** Report whether peer SETTINGS allow a WebSocket CONNECT. */
    public function webSocketConnectAvailable(): bool
    {
        return $this->ready() && $this->handshake->webSocketConnectAvailable();
    }

    /** @throws \Throwable */
    private function finishTunnelRead(int $stream): bool
    {
        $tunnel = $this->tunnels[$stream] ?? null;
        if ($tunnel === null) {
            return false;
        }
        if (!$tunnel->peerEnded()) {
            $tunnel->finishRead();
        }
        if (!$this->uploads->ownsStream($stream)) {
            $this->finish($stream, null);
        }

        return true;
    }

    private function markUploadEnded(int $stream): void
    {
        if (!$this->uploads->ownsStream($stream) && ($this->tunnels[$stream] ?? null)?->peerEnded() === true) {
            $this->writtenTunnels[$stream] = true;
        }
    }
}
