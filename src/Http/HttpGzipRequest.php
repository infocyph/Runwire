<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Internal\BodyReader;
use Infocyph\Runwire\Http\Internal\GzipDecoder;
use RuntimeException;
use Throwable;

/** Explicitly consumes the current inbound HTTP representation inside its owning scope. */
final class HttpGzipRequest
{
    /**
     * Deliver bounded decoded chunks and return trailers after successful end of representation.
     * The caller owns application authorization and commits data only after this method succeeds.
     * @param callable(string): void $consume
     * @throws \Throwable
     */
    public static function consume(CoroutineScope $scope, HttpRequest $request, HttpGzipPolicy $policy, callable $consume): ?Headers
    {
        $coding = ContentCoding::fromHeaders($request->headers);
        $decoder = null;
        if ($coding === ContentCoding::GZIP) {
            $decoder = new GzipDecoder($consume(...), $policy->maxDecodedBytes, $policy->maxDecodedTurnBytes, $policy);
        }

        $reader = new BodyReader($scope, $request->body);
        $remaining = min($policy->maxWireBytes, $policy->maxDecodedBytes);
        $chunkBytes = min(GzipDecoder::MAX_WIRE_TURN_BYTES, $policy->maxDecodedTurnBytes);

        try {
            while (($bytes = $reader->read($chunkBytes)) !== null) {
                if ($decoder !== null) {
                    $decoder->push($bytes);
                } else {
                    $remaining -= strlen($bytes);
                    if ($remaining < 0) {
                        throw new RuntimeException('Identity HTTP request exceeds the body byte budget.');
                    }
                    $consume($bytes);
                }
                $scope->yieldNow();
            }
            $decoder?->finish();
        } catch (Throwable $error) {
            $decoder?->finish($error);

            throw $error;
        }

        return $request->body->trailers();
    }
}
