<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Client\ClientStreamingBody;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use LogicException;

it('streams a received body into one outbound source without another buffer', function (): void {
    $relieved = 0;
    $body = new StreamingRequestBody(2, 4, 8, static function () use (&$relieved): void {
        ++$relieved;
    });
    $source = new ClientStreamingBody($body);
    $ready = 0;
    $unsubscribe = $source->subscribeReadable(static function () use (&$ready): void {
        ++$ready;
    });

    expect($source->read(2))->toBe('')
        ->and($ready)->toBe(0)
        ->and($source->eof())->toBeFalse();
    expect($body->push('abcdef'))->toBeFalse()
        ->and($ready)->toBe(1)
        ->and($source->read(2))->toBe('ab')
        ->and($source->read(3))->toBe('cde')
        ->and($relieved)->toBe(1);

    $body->finish(Headers::fromArray(['x-checksum' => 'complete']));
    expect($ready)->toBe(2)
        ->and($source->trailers())->toBeNull()
        ->and($source->read(2))->toBe('f')
        ->and($source->eof())->toBeTrue()
        ->and($source->trailers()?->first('x-checksum'))->toBe('complete');

    $unsubscribe();
    $unsubscribe();
    expect(fn() => $source->subscribeReadable(static function (): void {}))->toThrow(LogicException::class);
});

it('revokes body wakeups before an accepted producer is retired', function (): void {
    $body = new StreamingRequestBody(2, 4, 8, static function (): void {});
    $source = new ClientStreamingBody($body);
    $ready = 0;
    $unsubscribe = $source->subscribeReadable(static function () use (&$ready): void {
        ++$ready;
    });

    $unsubscribe();
    $body->push('late');
    $body->finish();

    expect($ready)->toBe(0);
});
