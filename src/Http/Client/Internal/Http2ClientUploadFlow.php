<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Client\ClientBodySourceInterface;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use InvalidArgumentException;
use Throwable;

/** @internal Connection and stream send credit, with bounded round-robin production. */
final class Http2ClientUploadFlow
{
    private const int MAX_WINDOW = 0x7FFF_FFFF;

    private int $connectionWindow = 65_535;

    private int $initialWindow = 65_535;

    /** @var array<int,Http2ClientUpload> */
    private array $uploads = [];

    /** Register the producer after its request head is encoded. */
    public function add(int $stream, ClientBodySourceInterface $source): void
    {
        $this->uploads[$stream] = new Http2ClientUpload($source, $this->initialWindow);
    }

    /**
     * Apply a WINDOW_UPDATE to the connection or a still-uploading stream.
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     */
    public function credit(Frame $frame): void
    {
        if (strlen($frame->payload) !== 4 || $frame->flags !== 0) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'Invalid HTTP/2 upload WINDOW_UPDATE.');
        }
        $decoded = unpack('Nincrement', $frame->payload);
        $increment = $decoded['increment'] ?? null;
        if (!is_int($increment) || ($increment &= self::MAX_WINDOW) === 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 upload WINDOW_UPDATE increment cannot be zero.');
        }
        if ($frame->streamId === 0) {
            $this->connectionWindow = self::increase($this->connectionWindow, $increment);

            return;
        }
        $upload = $this->uploads[$frame->streamId] ?? null;
        if ($upload !== null) {
            $upload->window = self::increase($upload->window, $increment);
        }
    }

    /**
     * SETTINGS can reduce live stream windows below zero; connection credit is unchanged.
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     */
    public function initialWindow(int $window): void
    {
        $delta = $window - $this->initialWindow;
        foreach ($this->uploads as $upload) {
            $upload->window = self::increase($upload->window, $delta);
        }
        $this->initialWindow = $window;
    }

    /**
     * Return one frame or isolated producer failure, rotating through live streams.
     * @return array{stream:int,wire:string,error:?Throwable}|null
     * @throws \Throwable
     */
    public function next(Http2ClientHandshake $handshake): ?array
    {
        foreach ($this->uploads as $stream => $upload) {
            if (!$this->ownsUpload($stream, $upload)) {
                continue;
            }
            $result = $this->produce($stream, $upload, $handshake);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /** Report whether this upload still owns its slot and final frame. */
    public function ownsStream(int $stream): bool
    {
        return isset($this->uploads[$stream]);
    }

    /** Whether a request body still owns pending production. */
    public function pending(): bool
    {
        return $this->uploads !== [];
    }

    /** Remove producer ownership when a request completes or is canceled. */
    public function remove(int $stream): bool
    {
        $active = isset($this->uploads[$stream]);
        unset($this->uploads[$stream]);

        return $active;
    }

    /** Wake one producer, or all producers for an explicit transport resume. */
    public function resume(?int $stream = null): void
    {
        if ($stream !== null) {
            ($this->uploads[$stream] ?? null)?->resume();

            return;
        }
        foreach ($this->uploads as $upload) {
            $upload->resume();
        }
    }

    /**
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     */
    private static function increase(int $window, int $delta): int
    {
        if ($delta > self::MAX_WINDOW - $window) {
            throw new ConnectionError(ErrorCode::FLOW_CONTROL_ERROR, 'HTTP/2 upload window overflow.');
        }

        return $window + $delta;
    }

    /**
     * @return array{stream:int,wire:string,error:?Throwable}
     * @throws \Throwable
     */
    private function finishUpload(int $stream, Http2ClientHandshake $handshake, ?\Infocyph\Runwire\Http\Headers $trailers): array
    {
        try {
            return ['stream' => $stream, 'wire' => $handshake->uploadEnd($stream, $trailers), 'error' => null];
        } catch (InvalidArgumentException $failure) {
            return ['stream' => $stream, 'wire' => '', 'error' => $failure];
        }
    }

    /** Re-read current membership after arbitrary producer callbacks. */
    private function ownsUpload(int $stream, Http2ClientUpload $upload): bool
    {
        return ($this->uploads[$stream] ?? null) === $upload;
    }

    /**
     * @return array{stream:int,wire:string,error:?Throwable}|null
     * @throws \Throwable
     */
    private function produce(int $stream, Http2ClientUpload $upload, Http2ClientHandshake $handshake): ?array
    {
        $failure = null;

        try {
            $part = $upload->next($this->connectionWindow);
        } catch (Throwable $failure) {
            $part = null;
        }

        if (!$this->ownsUpload($stream, $upload)) {
            return null;
        }
        unset($this->uploads[$stream]);
        if ($failure !== null) {
            return ['stream' => $stream, 'wire' => '', 'error' => $failure];
        }
        if ($part === null) {
            $this->uploads[$stream] = $upload;

            return null;
        }
        if ($part['final']) {
            return $this->finishUpload($stream, $handshake, $part['trailers']);
        }

        $length = strlen($part['bytes']);
        $upload->window -= $length;
        $this->connectionWindow -= $length;
        $this->uploads[$stream] = $upload;

        return ['stream' => $stream, 'wire' => FrameWriter::encode(new Frame(FrameType::DATA->value, 0, $stream, $part['bytes'])), 'error' => null];
    }
}
