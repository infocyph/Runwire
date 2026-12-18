<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\DialOptions;
use InvalidArgumentException;

/** Explicit dispatcher for the automatic H2 pool and existing outbound paths. */
final readonly class PooledHttpDispatcher
{
    /** Bind fixed H2 pool policy without mutating the legacy dispatcher. */
    public function __construct(
        private HttpOutboundDispatcher $dispatcher,
        private PooledHttp2Session $h2Pool,
    ) {}

    /**
     * Route strict H2 through its pool; other requests retain the original dispatcher contract.
     * @param callable(int,\Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?\Throwable):void $completion
     * @throws \Throwable
     */
    public function send(
        ClientRequest $request,
        callable $onHeaders,
        callable $onBody,
        callable $completion,
        ?DialOptions $options = null,
    ): OutboundHttpHandle {
        if ($request->protocol->preferred !== ProtocolVersion::HTTP_2
            || $request->protocol->allowedVersions !== [ProtocolVersion::HTTP_2]) {
            return $this->dispatcher->send($request, $onHeaders, $onBody, $completion, $options);
        }
        if ($options !== null) {
            throw new InvalidArgumentException('An H2 pool requires fixed session policy.');
        }

        return $this->h2Pool->send($request, $onHeaders, $onBody, $completion);
    }

    /** Verify that a coroutine pull owner uses this dispatcher's reactor. */
    public function usesLoop(LoopInterface $loop): bool
    {
        return $this->dispatcher->usesLoop($loop);
    }
}
