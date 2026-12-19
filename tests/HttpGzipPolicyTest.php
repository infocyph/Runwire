<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\HttpGzipPolicy;

it('enforces independently configured HTTP codec bounds', function (): void {
    $policy = new HttpGzipPolicy(minimumDecodedBytes: 1_200);
    expect($policy->minimumDecodedBytes)->toBe(1_200)
        ->and($policy->supportsGzip())->toBe(extension_loaded('zlib') && function_exists('inflate_init'))
        ->and(fn() => new HttpGzipPolicy(maxExpansionRatio: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new HttpGzipPolicy(maxWireBytes: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new HttpGzipPolicy(maxDecodedBytes: 4096, maxDecodedTurnBytes: 4097))->toThrow(InvalidArgumentException::class);
});
