<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpGzipPolicy;
use Infocyph\Runwire\Http\HttpGzipRequest;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\StreamingRequestBody;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use PHPUnit\Framework\Assert;
use RuntimeException;

it('keeps identity available and fails an explicit gzip requirement without native functions', function (): void {
    $script = <<<'PHP_CASE'
require $argv[1];

use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpGzipPolicy;

$policy = new HttpGzipPolicy(minimumDecodedBytes: 0);
if ($policy->supportsGzip() || $policy->selectResponse(Headers::fromArray(['accept-encoding' => 'gzip']), true) !== ContentCoding::IDENTITY) {
    exit(2);
}
if ($policy->selectResponse(Headers::fromArray(['accept-encoding' => 'gzip, identity;q=0']), true) !== null) {
    exit(3);
}
try {
    $policy->requireGzip();
    exit(4);
} catch (RuntimeException) {
    echo 'optional-gzip-unavailable';
}
PHP_CASE;
    $process = proc_open(
        [PHP_BINARY, '-d', 'disable_functions=inflate_init', '-r', $script, dirname(__DIR__) . '/vendor/autoload.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    Assert::assertIsResource($process);
    try {
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
    }
    expect($status)->toBe(0)
        ->and($output)->toBe('optional-gzip-unavailable')
        ->and($errors)->toBe('');
});

it('releases codec capacity when the request scope cancels mid-member', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $body = new StreamingRequestBody(8, 32, 256, static function (): void {});
    $request = new HttpRequest(
        'POST', '/upload', ProtocolVersion::HTTP_2, Headers::fromArray(['content-encoding' => 'gzip']), $body,
    );
    $gzip = gzencode('streamed data');
    Assert::assertIsString($gzip);
    $body->push(substr($gzip, 0, 11));
    $policy = new HttpGzipPolicy(maxConcurrentContexts: 1);
    $timer = $loop->delay(0.01, static function () use ($request, $policy): void {
        try {
            expect(fn() => $policy->reserveContext())->toThrow(RuntimeException::class, 'no free codec capacity');
        } finally {
            $request->context->cancel(CancellationReason::HOST_CANCELLED);
        }
    });

    try {
        expect(static fn() => $runtime->runRequest(
            $request->context,
            static fn(CoroutineScope $scope): ?Headers => HttpGzipRequest::consume($scope, $request, $policy, static function (): void {}),
        ))->toThrow(CancelledException::class);
    } finally {
        $loop->cancel($timer);
    }
    $release = $policy->reserveContext();
    $release();
    $release();
    expect($loop->diagnostics()->timersActive)->toBe(0);
});
