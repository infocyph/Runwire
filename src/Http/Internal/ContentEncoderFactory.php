<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use LogicException;

/** @internal Activates the selected encoder once under the configured policy. */
final class ContentEncoderFactory
{
    /** @throws \Throwable */
    public static function open(ContentCoding $coding, HttpCompressionPolicy $policy): ContentEncoder
    {
        return match ($coding) {
            ContentCoding::GZIP => new GzipEncoder($policy->maxDecodedBytes, $policy->maxWireBytes, $policy->reserveContext($coding, true)),
            ContentCoding::BROTLI, ContentCoding::ZSTD => new ExtensionContentEncoder($coding, $policy),
            ContentCoding::IDENTITY => throw new LogicException('Identity HTTP representations do not have an encoder.'),
        };
    }
}
