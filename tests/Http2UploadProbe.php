<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Closure;
use Infocyph\Runwire\Http\Client\ClientBodyReadyInterface;
use Infocyph\Runwire\Http\Headers;

final class Http2UploadProbe implements ClientBodyReadyInterface
{
    public int $reads = 0;

    /** @var Closure():void|null */
    private ?Closure $observer = null;

    /** @var Closure():void|null */
    private ?Closure $readCallback = null;

    /** Create a bounded test producer with optional deliberate allowance violation. */
    public function __construct(private string $bytes = '', private bool $finished = true, private readonly bool $overrun = false) {}

    #[\Override]
    public function eof(): bool
    {
        return $this->finished && $this->bytes === '';
    }

    public function observing(): bool
    {
        return $this->observer !== null;
    }

    /** @param callable():void $callback */
    public function onRead(callable $callback): void
    {
        $this->readCallback = $callback(...);
    }

    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        ++$this->reads;
        $this->readCallback?->__invoke();
        $part = substr($this->bytes, 0, $this->overrun ? $maxBytes + 1 : $maxBytes);
        $this->bytes = substr($this->bytes, strlen($part));

        return $part;
    }

    public function release(string $bytes): void
    {
        $this->bytes = $bytes;
        $this->finished = true;
        $this->observer?->__invoke();
    }

    /** @return Closure():void */
    #[\Override]
    public function subscribeReadable(callable $ready): Closure
    {
        $this->observer = $ready(...);

        return function (): void {
            $this->observer = null;
        };
    }

    /** @throws \InvalidArgumentException */
    #[\Override]
    public function trailers(): Headers
    {
        return Headers::fromArray(['x-upload-complete' => 'yes']);
    }
}
