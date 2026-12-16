<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use ArrayObject;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\TaskLocal;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\ApplicationLifecycleHooks;
use Infocyph\Runwire\Runtime\CoroutineRequestHandler;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\Runtime\RequestResetterInterface;
use LogicException;
use RuntimeException;


/**
 * @throws \OverflowException
 */
function batchORequest(string $target = '/coroutine'): HttpRequest
{
    return new HttpRequest(
        method: 'GET',
        target: $target,
        version: ProtocolVersion::HTTP_1_1,
        headers: new Headers(),
        body: new BufferedRequestBody(''),
    );
}

/**
 * @throws \InvalidArgumentException
 */
function batchOWriter(): ResponseWriterInterface
{
    return new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function (): void {},
        1_024,
    );
}

it('drains request-owned coroutine work before resetters and request completion', function (): void {
    /** @var ArrayObject<int,string> $events */
    $events = new ArrayObject();
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $request = batchORequest('/ordered');
    $handler = new CoroutineRequestHandler(
        $runtime,
        static function (
            HttpRequest $request,
            ResponseWriterInterface $writer,
            CoroutineScope $scope,
        ) use ($events): void {
            $events->append('handler');
            $child = $scope->spawn(static function () use ($events): void {
                $events->append('child');
            });
            expect($child->cancellation()->deadline()->monotonicNanoseconds)
                ->toBe($request->context->deadline()->monotonicNanoseconds);
            $events->append('handler:return');
            $writer->end();
        },
    );
    $application = new RuntimeApplication(
        $handler,
        runtimeContext: null,
        requestExecution: new RequestExecutionPolicy(maxExecutionSeconds: 5.0),
        lifecycle: new ApplicationLifecycleHooks(resetters: [
            new class($events, $runtime) implements RequestResetterInterface {
                /** @param ArrayObject<int,string> $events */
                public function __construct(
                    private readonly ArrayObject $events,
                    private readonly CoroutineRuntime $runtime,
                ) {}

                #[\Override]
                public function reset(RequestContext $context): void
                {
                    expect($this->runtime->activeTaskCount())->toBe(0)
                        ->and($context->completed())->toBeFalse()
                        ->and($context->cancellation->subscriptionCount())->toBe(0);
                    $this->events->append('reset');
                }
            },
        ]),
    );

    $application->handle($request, batchOWriter());

    expect(iterator_to_array($events))->toBe([
        'handler',
        'handler:return',
        'child',
        'reset',
    ])->and($runtime->activeTaskCount())->toBe(0)
        ->and($request->context->completed())->toBeTrue()
        ->and($request->context->cancellation->subscriptionCount())->toBe(0);
});

it('isolates task-local state across consecutive requests on one persistent coroutine runtime', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $local = new TaskLocal();
    $seen = [];
    $children = [];
    $handler = new CoroutineRequestHandler(
        $runtime,
        static function (
            HttpRequest $request,
            ResponseWriterInterface $writer,
            CoroutineScope $scope,
        ) use ($local, &$seen, &$children): void {
            $seen[] = $scope->local($local);
            $scope->setLocal($local, $request->target);
            $children[] = $scope->spawn(static fn() : mixed => $scope->local($local))->await();
            $writer->end();
        },
    );
    $application = new RuntimeApplication($handler);
    $first = batchORequest('/first');
    $second = batchORequest('/second');

    $application->handle($first, batchOWriter());
    expect($runtime->activeTaskCount())->toBe(0);

    $application->handle($second, batchOWriter());

    expect($seen)->toBe([null, null])
        ->and($children)->toBe(['/first', '/second'])
        ->and($runtime->activeTaskCount())->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0)
        ->and($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->writeWatchers)->toBe(0)
        ->and($first->context->completed())->toBeTrue()
        ->and($second->context->completed())->toBeTrue();
});

it('propagates request cancellation through suspended coroutine children before reset', function (): void {
    /** @var ArrayObject<int,string> $events */
    $events = new ArrayObject();
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $request = batchORequest('/cancelled');
    $handler = new CoroutineRequestHandler(
        $runtime,
        static function (
            HttpRequest $request,
            ResponseWriterInterface $writer,
            CoroutineScope $scope,
        ) use ($events, $loop): void {
            unset($writer);
            $gate = $scope->deferred();
            $scope->spawn(static function () use ($events, $gate): void {
                try {
                    $gate->future()->await();
                } finally {
                    $events->append('child:finally');
                }
            });
            $loop->defer(static function (int $id) use ($events, $request): void {
                unset($id);
                $events->append('cancel');
                $request->context->cancel(CancellationReason::HOST_CANCELLED);
            });
            $events->append('handler:return');
        },
    );
    $application = new RuntimeApplication(
        $handler,
        lifecycle: new ApplicationLifecycleHooks(resetters: [
            new class($events, $runtime) implements RequestResetterInterface {
                /** @param ArrayObject<int,string> $events */
                public function __construct(
                    private readonly ArrayObject $events,
                    private readonly CoroutineRuntime $runtime,
                ) {}

                #[\Override]
                public function reset(RequestContext $context): void
                {
                    expect($this->runtime->activeTaskCount())->toBe(0)
                        ->and($context->completed())->toBeFalse()
                        ->and($context->cancellation->reason())->toBe(CancellationReason::HOST_CANCELLED)
                        ->and($context->cancellation->subscriptionCount())->toBe(0);
                    $this->events->append('reset');
                }
            },
        ]),
    );

    expect(static fn() => $application->handle($request, batchOWriter()))
        ->toThrow(CancelledException::class)
        ->and(iterator_to_array($events))->toBe([
            'handler:return',
            'cancel',
            'child:finally',
            'reset',
        ])->and($runtime->activeTaskCount())->toBe(0)
        ->and($request->context->completed())->toBeTrue();
});

it('rejects coroutine execution against an already completed request context', function (): void {
    $runtime = new CoroutineRuntime();
    $context = RequestContext::standalone();
    $context->complete();

    expect(static fn() : mixed => $runtime->runRequest(
        $context,
        static function (CoroutineScope $scope): null {
            unset($scope);

            return null;
        },
    ))->toThrow(LogicException::class, 'Completed request context cannot own coroutine work.');
});

it('completes coroutine sleep through a SelectLoop timer without retaining the timer', function (): void {
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);
    $events = [];

    $runtime->run(function (CoroutineScope $scope) use (&$events): void {
        $events[] = 'before';
        $scope->sleep(0.001);
        $events[] = 'after';
    });

    expect($events)->toBe(['before', 'after'])
        ->and($loop->diagnostics()->timersActive)->toBe(0);
});

it('waits for real stream writability and unregisters the SelectLoop watcher', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Unable to create a local stream pair.');
    }

    [$left, $right] = $pair;
    stream_set_blocking($left, false);
    stream_set_blocking($right, false);
    $loop = new SelectLoop();
    $runtime = new CoroutineRuntime($loop);

    try {
        $written = $runtime->run(function (CoroutineScope $scope) use ($left): int {
            $scope->waitWritable($left);

            $bytes = fwrite($left, 'w');
            if ($bytes === false) {
                throw new RuntimeException('Coroutine writable stream did not accept the byte.');
            }

            return $bytes;
        });

        expect($written)->toBe(1)
            ->and(fread($right, 1))->toBe('w')
            ->and($loop->diagnostics()->writeWatchers)->toBe(0);
    } finally {
        fclose($left);
        fclose($right);
    }
});

it('rejects host coroutine handlers before dispatch on a foreign runtime or an inactive reactor', function (): void {
    $handler = CoroutineRequestHandler::forSwoole(static function (): void {
        throw new LogicException('A rejected handler cannot run.');
    });
    $request = batchORequest();
    $writer = batchOWriter();
    expect(fn() => $handler($request, $writer))->toThrow(\Infocyph\Runwire\Exception\RuntimeUnavailableException::class, 'request context');

    $driver = \Infocyph\Runwire\Runtime\Enum\RuntimeDriver::SWOOLE;
    $capabilities = (new \Infocyph\Runwire\Runtime\RuntimeCapabilityResolver())->resolve(
        $driver,
        new \Infocyph\Runwire\Runtime\RuntimeEnvironment('cli', availableDrivers: [$driver]),
    );
    $request->context->activate(\Infocyph\Runwire\RuntimeContext::fromCapabilities($capabilities, 'worker'), new RequestExecutionPolicy());
    try {
        expect(fn() => $handler($request, $writer))->toThrow(\Infocyph\Runwire\Exception\RuntimeUnavailableException::class);
    } finally {
        $request->context->complete();
    }
});
