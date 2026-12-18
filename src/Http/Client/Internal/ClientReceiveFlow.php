<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Closure;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Http\Http2\Internal\FramePayload;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use LogicException;
use RuntimeException;

/** @internal Shared bounded pull body and protocol-owned receive-credit boundary. */
final class ClientReceiveFlow
{
    private const int WINDOW = 65_535;

    public readonly StreamingRequestBody $body;

    /** @var (Closure(int):void)|null */
    private ?Closure $credit = null;

    private bool $inFrame = false;

    private int $pendingCredit = 0;

    /** @var (Closure():void)|null */
    private ?Closure $relief = null;

    private ?ProtocolVersion $version = null;

    private int $window = self::WINDOW;

    /** @throws \InvalidArgumentException */
    public function __construct()
    {
        $this->body = new StreamingRequestBody(32_768, 49_152, self::WINDOW, $this->relieved(...), $this->consumed(...));
    }

    /**
     * @param callable():void $relief
     * @throws \LogicException
     */
    public function attachH1(callable $relief): void
    {
        $this->bind(ProtocolVersion::HTTP_1_1);
        $this->relief = $relief(...);
    }

    /**
     * @param callable(int):void $credit
     * @throws \LogicException
     */
    public function attachH2(callable $credit): void
    {
        $this->bind(ProtocolVersion::HTTP_2);
        $this->credit = $credit(...);
    }

    /**
     * Reserve all wire DATA bytes before application delivery, including padding.
     * @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError
     * @throws \LogicException
     */
    public function beginFrame(Frame $frame): void
    {
        if ($this->credit === null || $this->inFrame) {
            throw new LogicException('HTTP/2 pull receive credit has no active frame owner.');
        }
        $bytes = strlen($frame->payload);
        if ($bytes > $this->window) {
            throw new ConnectionError(ErrorCode::FLOW_CONTROL_ERROR, 'HTTP/2 peer exceeded the pull response stream window.');
        }
        $this->window -= $bytes;
        $this->inFrame = true;
        if ($frame->hasFlag(0x8)) {
            $this->pendingCredit += FramePayload::paddedData($frame)[2];
        }
    }

    /** Return only stream credit justified by padding or actual application consumption. */
    public function finishFrame(bool $streamOpen): int
    {
        $this->inFrame = false;
        if (!$streamOpen) {
            $this->retire();

            return 0;
        }

        return $this->takeCredit();
    }

    /**
     * Publish validated response bytes within the shared bounded pull body.
     * @throws \RuntimeException
     */
    public function receive(string $bytes): void
    {
        if (strlen($bytes) > $this->body->capacity()) {
            throw new RuntimeException('HTTP pull response exceeded its receive buffer.');
        }
        $this->body->push($bytes);
    }

    /** Detach transport callbacks before terminal delivery; buffered bytes remain readable. */
    public function retire(): void
    {
        $this->credit = null;
        $this->relief = null;
        $this->inFrame = false;
        $this->pendingCredit = 0;
    }

    /**
     * Report the negotiated transport, not the request preference.
     * @throws \LogicException
     */
    public function version(): ProtocolVersion
    {
        return $this->version ?? throw new LogicException('HTTP pull response has no negotiated transport.');
    }

    /** @throws \LogicException */
    private function bind(ProtocolVersion $version): void
    {
        if ($this->version !== null) {
            throw new LogicException('HTTP pull response transport cannot be rebound.');
        }
        $this->version = $version;
    }

    private function consumed(int $bytes): void
    {
        if ($this->credit === null) {
            return;
        }
        $this->pendingCredit += $bytes;
        if (!$this->inFrame) {
            ($this->credit)($this->takeCredit());
        }
    }

    private function relieved(): void
    {
        $this->relief?->__invoke();
    }

    private function takeCredit(): int
    {
        $bytes = $this->pendingCredit;
        $this->pendingCredit = 0;
        $this->window += $bytes;

        return $bytes;
    }
}
