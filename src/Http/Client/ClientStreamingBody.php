<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\RequestBodyInterface;
use LogicException;
use Throwable;
use WeakReference;

/** Allows one outbound request to consume an existing incremental HTTP body. */
final class ClientStreamingBody implements ClientBodyReadyInterface
{
    /** @var Closure(): void|null */
    private ?Closure $ready = null;

    private bool $subscribed = false;

    /** Bind the body to one outbound upload. The caller supplies the owning request cancellation. */
    public function __construct(private readonly RequestBodyInterface $body) {}

    /** Report whether the input reached EOF and its buffered bytes were consumed. */
    #[\Override]
    public function eof(): bool
    {
        return $this->body->eof();
    }

    /** Read at most the transport's current allowance from the input body. */
    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        return $this->body->read($maxBytes);
    }

    /**
     * Take over the body's data and end notifications for this single-use upload.
     * @param callable(): void $ready
     * @return Closure(): void
     * @throws \Throwable
     */
    #[\Override]
    public function subscribeReadable(callable $ready): Closure
    {
        if ($this->subscribed) {
            throw new LogicException('An HTTP body upload supports one transport subscription.');
        }
        $this->subscribed = true;
        $this->ready = $ready(...);
        $source = WeakReference::create($this);
        $notify = static function () use ($source): void {
            $source->get()?->signal();
        };

        try {
            $this->body->onData($notify);
            $this->body->onEnd($notify);
        } catch (Throwable $error) {
            $this->ready = null;

            throw $error;
        }

        return function (): void {
            $this->ready = null;
        };
    }

    /** Expose the source trailers after the final payload byte is consumed. */
    #[\Override]
    public function trailers(): ?Headers
    {
        return $this->eof() ? $this->body->trailers() : null;
    }

    private function signal(): void
    {
        $this->ready?->__invoke();
    }
}
