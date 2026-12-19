<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Internal\ContentBodyTransfer;

/** Explicitly consumes the current inbound HTTP representation inside its owning scope. */
final class HttpCompressedRequest
{
    /**
     * Deliver bounded decoded chunks and return trailers after successful end of representation.
     * The caller owns application authorization and commits data only after this method succeeds.
     * @param callable(string): void $consume
     * @throws \Throwable
     */
    public static function consume(CoroutineScope $scope, HttpRequest $request, HttpCompressionPolicy $policy, callable $consume): ?Headers
    {
        return ContentBodyTransfer::consume(
            $scope,
            $request->body,
            ContentCoding::fromHeaders($request->headers),
            $policy,
            $consume,
        );
    }
}
