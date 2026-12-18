<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Client\ClientRedirectRetryPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Internal\RetryAfterPolicy;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\RequestDeadline;

it('admits only bounded unambiguous Retry-After values under a finite total deadline', function (string $value, ?int $expected, bool $duplicate = false): void {
    $request = new ClientRequest('GET', 'https://example.test/', deadline: RequestDeadline::afterSeconds(60.0, hrtime(true)));
    expect(RetryAfterPolicy::seconds($request, new ClientRedirectRetryPolicy(), null, 0, 30, 503, Headers::fromArray(['retry-after' => $duplicate ? [$value, $value] : [$value]]), 1_700_000_000))
        ->toBe($expected);
})->with([
    ['0', 0],
    ['005', 5],
    ['Tue, 14 Nov 2023 22:13:25 GMT', 5],
    ['Tue, 14 Nov 2023 22:13:15 GMT', 0],
    ['Wed, 14 Nov 2023 22:13:25 GMT', null],
    ['31', null],
    ['999999999999999999999', null],
    ['1', null, true],
    ['-1', null],
    ['1.5', null],
]);

it('does not retry unsafe, disabled, exhausted or unlimited-deadline requests', function (): void {
    $policy = new ClientRedirectRetryPolicy();
    $headers = Headers::fromArray(['retry-after' => '0']);
    $deadline = RequestDeadline::afterSeconds(1.0, hrtime(true));
    $get = new ClientRequest('GET', 'https://example.test/', deadline: $deadline);
    $post = new ClientRequest('POST', 'https://example.test/', deadline: $deadline);
    $unlimited = new ClientRequest('GET', 'https://example.test/');
    expect(RetryAfterPolicy::seconds($get, $policy, null, 0, null, 503, $headers, time()))->toBeNull()
        ->and(RetryAfterPolicy::seconds($post, $policy, null, 0, 10, 503, $headers, time()))->toBeNull()
        ->and(RetryAfterPolicy::seconds($unlimited, $policy, null, 0, 10, 503, $headers, time()))->toBeNull()
        ->and(RetryAfterPolicy::seconds($unlimited, $policy, new DialOptions(deadline: $deadline), 0, 10, 503, $headers, time()))->toBeNull()
        ->and(RetryAfterPolicy::seconds($get, $policy, null, 1, 10, 503, $headers, time()))->toBeNull()
        ->and(RetryAfterPolicy::seconds($get, $policy, null, 0, 10, 200, $headers, time()))->toBeNull()
        ->and(RetryAfterPolicy::seconds($get, $policy, null, 0, 10, 429, Headers::fromArray(['retry-after' => '2']), time()))->toBeNull();
});
