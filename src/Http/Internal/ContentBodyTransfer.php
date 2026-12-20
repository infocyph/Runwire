<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Http\RequestBodyInterface;
use RuntimeException;
use Throwable;

/** @internal Pumps one selected representation through the scoped body reader. */
final class ContentBodyTransfer
{
    /**
     * Deliver bounded decoded chunks and return trailers after successful end of representation.
     * The caller owns application authorization and commits data only after this method succeeds.
     * @param callable(string): void $consume
     * @throws \Throwable
     */
    public static function consume(CoroutineScope $scope, RequestBodyInterface $body, ContentCoding $coding, HttpCompressionPolicy $policy, callable $consume): ?Headers
    {
        $scope->cancellation()->throwIfCancelled();
        $deliver = static function (string $part) use ($scope, $consume): void {
            $scope->cancellation()->throwIfCancelled();
            $consume($part);
            $scope->cancellation()->throwIfCancelled();
        };
        $decoder = match ($coding) {
            ContentCoding::GZIP => new GzipDecoder($deliver, $policy->maxDecodedBytes, $policy->maxDecodedTurnBytes, $policy),
            ContentCoding::BROTLI, ContentCoding::ZSTD => throw new RuntimeException('HTTP content coding has no bounded decoder.'),
            ContentCoding::IDENTITY => null,
        };

        $reader = new BodyReader($scope, $body);
        $remaining = min($policy->maxWireBytes, $policy->maxDecodedBytes);
        $chunkBytes = min(ContentEncoder::MAX_INPUT_SLICE, $policy->maxDecodedTurnBytes);

        try {
            while (($bytes = $reader->read($chunkBytes)) !== null) {
                if ($decoder !== null) {
                    $decoder->push($bytes);
                } else {
                    $remaining -= strlen($bytes);
                    if ($remaining < 0) {
                        throw new RuntimeException('Identity HTTP request exceeds the body byte budget.');
                    }
                    $deliver($bytes);
                }
                $scope->yieldNow();
            }
            $decoder?->finish();
        } catch (Throwable $error) {
            $decoder?->finish($error);

            throw $error;
        }

        return $body->trailers();
    }
}
