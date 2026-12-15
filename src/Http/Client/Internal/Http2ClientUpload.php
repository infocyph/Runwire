<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\Client\ClientBodySourceInterface;
use Infocyph\Runwire\Http\Headers;
use RuntimeException;

/** @internal Bounded upload producer and its current peer stream send credit. */
final class Http2ClientUpload
{
    private const int MAX_BODY_BYTES = 16_777_216;

    private int $sent = 0;

    private bool $starved = false;

    /** Construct an upload at the current peer stream window. */
    public function __construct(private readonly ClientBodySourceInterface $source, public int $window) {}

    /**
     * Produce one bounded chunk. Null means no progress, EOF alone commits the end.
     * @return array{bytes:string,final:bool,trailers:?Headers}|null
     * @throws \RuntimeException
     */
    public function next(int $credit): ?array
    {
        if ($this->starved) {
            return null;
        }
        if ($this->source->eof()) {
            return ['bytes' => '', 'final' => true, 'trailers' => $this->source->trailers()];
        }
        $allowance = min(8_192, $credit, $this->window);
        if ($allowance <= 0) {
            return null;
        }
        $remaining = self::MAX_BODY_BYTES - $this->sent;
        $bytes = $this->source->read(min($allowance, max(1, $remaining)));
        $length = strlen($bytes);
        if ($length > min($allowance, $remaining)) {
            throw new RuntimeException('HTTP/2 upload exceeds its byte or flow-control allowance.');
        }
        if ($bytes === '') {
            return $this->emptyRead();
        }
        $this->sent += $length;

        return ['bytes' => $bytes, 'final' => false, 'trailers' => null];
    }

    /** Reenable reads after an explicit producer notification. */
    public function resume(): void
    {
        $this->starved = false;
    }

    /** @return array{bytes:string,final:bool,trailers:?Headers}|null */
    private function emptyRead(): ?array
    {
        if ($this->source->eof()) {
            return ['bytes' => '', 'final' => true, 'trailers' => $this->source->trailers()];
        }
        $this->starved = true;

        return null;
    }
}
