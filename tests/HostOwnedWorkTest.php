<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use LogicException;

/** @throws \OverflowException */
function hostOwnedWorkRequest(string $target): HttpRequest
{
    return new HttpRequest('GET', $target, ProtocolVersion::HTTP_1_1, new Headers(), new BufferedRequestBody(''));
}

/**
 * @param list<string> $chunks
 * @throws \InvalidArgumentException
 */
function hostOwnedWorkWriter(array &$chunks): ResponseWriterInterface
{
    return new CallbackResponseWriter(
        static function (): void {},
        static function (string $chunk) use (&$chunks): void {
            $chunks[] = $chunk;
        },
        static function (): void {},
        1_024,
    );
}

it('fences a synchronous host worker when owned work survives the request callback', function (): void {
    $request = hostOwnedWorkRequest('/escaped-work');
    $cleaned = 0;
    $chunks = [];
    $application = new RuntimeApplication(
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $request->context->beginOwnedWork();
            $writer->end('response');
        },
        requestCleanup: static function () use (&$cleaned): void {
            ++$cleaned;
        },
    );

    expect(fn() => $application->handle($request, hostOwnedWorkWriter($chunks), completeResponse: true))
        ->toThrow(LogicException::class, 'unsettled owned work')
        ->and($application->healthy())->toBeFalse()
        ->and($request->context->cancellation->reason())->toBe(CancellationReason::HOST_CANCELLED)
        ->and($request->context->completed())->toBeFalse()
        ->and($cleaned)->toBe(0);
    expect(fn() => $application->handle(hostOwnedWorkRequest('/next'), hostOwnedWorkWriter($chunks), completeResponse: true))
        ->toThrow(LogicException::class, 'unhealthy');
    expect($request->context->finishOwnedWork(...))->toThrow(LogicException::class, 'unsettled owned work')
        ->and($request->context->completed())->toBeTrue()
        ->and($cleaned)->toBe(1)
        ->and($application->snapshot()->requestsActive)->toBe(0)
        ->and($application->snapshot()->requestsFailedTotal)->toBe(1);
    $application->shutdown();
});

it('allows synchronous host work that settles before the callback returns', function (): void {
    $request = hostOwnedWorkRequest('/joined-work');
    $chunks = [];
    $application = new RuntimeApplication(static function (HttpRequest $request, ResponseWriterInterface $writer): void {
        $request->context->beginOwnedWork();
        $request->context->finishOwnedWork();
        $writer->end('response');
    });

    $application->handle($request, hostOwnedWorkWriter($chunks), completeResponse: true);
    expect($request->context->completed())->toBeTrue()
        ->and($application->healthy())->toBeTrue()
        ->and($application->snapshot()->requestsActive)->toBe(0)
        ->and($chunks)->toBe(['response']);
    $application->shutdown();
});
