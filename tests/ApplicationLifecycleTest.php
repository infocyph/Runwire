<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use ArrayObject;
use Infocyph\Runwire\Exception\ApplicationShutdownException;
use Infocyph\Runwire\Exception\RequestLifecycleException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\AdmissionPolicy;
use Infocyph\Runwire\Runtime\ApplicationLifecycle;
use Infocyph\Runwire\Runtime\ApplicationLifecycleHooks;
use Infocyph\Runwire\Runtime\RequestResetterInterface;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Runwire\Supervisor\Enum\ShutdownReason;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/**
 * @throws \OverflowException
 */
function lifecycleRequest(string $target = '/lifecycle'): HttpRequest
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
function lifecycleWriter(?callable $end = null): ResponseWriterInterface
{
    return new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        $end ?? static function (): void {},
        1_024,
    );
}

it('runs boot warmup handle reset drain and shutdown in lifecycle order', function (): void {
    $expectedRuntime = RuntimeContext::standalone();
    /** @var ArrayObject<int|string, mixed> $events */
    $events = new ArrayObject();
    $hooks = new ApplicationLifecycleHooks(
        boot: static function (mixed $context) use ($events, $expectedRuntime): void {
            \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
            $events->append('boot');
        },
        warmup: static function (mixed $context) use ($events, $expectedRuntime): void {
            \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
            $events->append('warmup');
        },
        drain: static function (mixed $context, ShutdownReason $reason) use ($events, $expectedRuntime): void {
            \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
            expect($reason)->toBe(ShutdownReason::SUPERVISOR_STOP);
            $events->append('drain');
        },
        shutdown: static function (mixed $context, ShutdownReason $reason) use ($events, $expectedRuntime): void {
            \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
            expect($reason)->toBe(ShutdownReason::SUPERVISOR_STOP);
            $events->append('shutdown');
        },
        resetters: [new class($events) implements RequestResetterInterface {
            /** @param ArrayObject<int|string, mixed> $events */
            public function __construct(private readonly ArrayObject $events) {}

            /** @throws \LogicException */
            #[\Override]
            public function reset(RequestContext $context): void
            {
                expect($context->completed())->toBeFalse();
                $marker = $context->attribute('marker');
                if (!is_string($marker)) {
                    throw new LogicException('Request reset did not preserve the marker attribute.');
                }
                $this->events->append('reset:' . $marker);
            }
        }],
    );
    $request = lifecycleRequest();
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($events): void {
            $events->append('handle');
            $request->context->setAttribute('marker', 'request');
            $writer->end();
        },
        $expectedRuntime,
        hooks: $hooks,
    );

    $lifecycle->start();
    $lifecycle->start();
    $lifecycle->handle($request, lifecycleWriter());
    $lifecycle->drain();
    $lifecycle->drain();
    $lifecycle->shutdown();
    $lifecycle->shutdown();

    expect(iterator_to_array($events))->toBe([
        'boot',
        'warmup',
        'handle',
        'reset:request',
        'drain',
        'shutdown',
    ])->and($request->context->completed())->toBeTrue()
        ->and($request->context->attributes())->toBe([]);
});

it('runs every resetter and aggregates reset failures after a handler failure', function (): void {
    /** @var ArrayObject<int|string, mixed> $state */
    $state = new ArrayObject();
    $handlerFailure = new RuntimeException('handler failed');
    $hooks = new ApplicationLifecycleHooks(resetters: [
        new class($state) implements RequestResetterInterface {
            /** @param ArrayObject<int|string, mixed> $state */
            public function __construct(private readonly ArrayObject $state) {}

            /**
             * @throws \RuntimeException
             */
            #[\Override]
            public function reset(RequestContext $context): void
            {
                expect($context->completed())->toBeFalse();
                $this->state->append('first');
                throw new RuntimeException('first reset failed');
            }
        },
        new class($state) implements RequestResetterInterface {
            /** @param ArrayObject<int|string, mixed> $state */
            public function __construct(private readonly ArrayObject $state) {}

            #[\Override]
            public function reset(RequestContext $context): void
            {
                expect($context->completed())->toBeFalse();
                $this->state->append('second');
                $context->removeAttribute('dirty');
            }
        },
        new class($state) implements RequestResetterInterface {
            /** @param ArrayObject<int|string, mixed> $state */
            public function __construct(private readonly ArrayObject $state) {}

            /**
             * @throws \RuntimeException
             */
            #[\Override]
            public function reset(RequestContext $context): void
            {
                expect($context->completed())->toBeFalse();
                $this->state->append('third');
                throw new RuntimeException('third reset failed');
            }
        },
    ]);
    $request = lifecycleRequest('/handler-failure');
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($handlerFailure): void {
            expect($writer->isEnded())->toBeFalse();
            $request->context->setAttribute('dirty', true);
            throw $handlerFailure;
        },
        RuntimeContext::standalone(),
        hooks: $hooks,
    );

    $caught = null;
    try {
        $lifecycle->handle($request, lifecycleWriter());
    } catch (RequestLifecycleException $error) {
        $caught = $error;
    }

    if (!$caught instanceof RequestLifecycleException) {
        throw new LogicException('Expected request lifecycle failure was not thrown.');
    }

    expect($caught->requestFailure)->toBe($handlerFailure)
        ->and($caught->resetFailures)->toHaveCount(2)
        ->and(iterator_to_array($state))->toBe(['first', 'second', 'third'])
        ->and($request->context->completed())->toBeTrue()
        ->and($request->context->attributes())->toBe([]);
});

it('resets request state when automatic response completion fails', function (): void {
    /** @var ArrayObject<int|string, mixed> $state */
    $state = new ArrayObject(['resets' => 0]);
    $request = lifecycleRequest('/response-failure');
    $hooks = new ApplicationLifecycleHooks(resetters: [
        new class($state) implements RequestResetterInterface {
            /** @param ArrayObject<int|string, mixed> $state */
            public function __construct(private readonly ArrayObject $state) {}

            /** @throws \LogicException */
            #[\Override]
            public function reset(RequestContext $context): void
            {
                expect($context->completed())->toBeFalse();
                $resets = $this->state['resets'] ?? null;
                if (!is_int($resets)) {
                    throw new LogicException('Invalid reset-counter fixture state.');
                }
                $this->state['resets'] = $resets + 1;
            }
        },
    ]);
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($writer->isEnded())->toBeFalse();
            $request->context->setAttribute('dirty', true);
        },
        RuntimeContext::standalone(),
        hooks: $hooks,
    );
    $writer = lifecycleWriter(static function (): void {
        throw new RuntimeException('response completion failed');
    });

    expect(static fn() => $lifecycle->handle($request, $writer, completeResponse: true))
        ->toThrow(RuntimeException::class, 'response completion failed')
        ->and($state['resets'])->toBe(1)
        ->and($request->context->completed())->toBeTrue()
        ->and($request->context->attributes())->toBe([]);
});

it('lets active work finish after drain and rejects new work', function (): void {
    $expectedRuntime = RuntimeContext::standalone();
    /** @var ArrayObject<int|string, mixed> $events */
    $events = new ArrayObject();
    $lifecycle = null;
    $hooks = new ApplicationLifecycleHooks(
        drain: static function (mixed $context, ShutdownReason $reason) use ($events, $expectedRuntime): void {
            \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
            expect($reason)->toBe(ShutdownReason::SUPERVISOR_STOP);
            $events->append('drain');
        },
        resetters: [new class($events) implements RequestResetterInterface {
            /** @param ArrayObject<int|string, mixed> $events */
            public function __construct(private readonly ArrayObject $events) {}

            #[\Override]
            public function reset(RequestContext $context): void
            {
                expect($context->completed())->toBeFalse();
                $this->events->append('reset');
            }
        }],
    );
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$lifecycle, $events): void {
            $events->append('handle-before-drain');
            if (!$lifecycle instanceof ApplicationLifecycle) {
                throw new LogicException('Active lifecycle fixture was not initialized.');
            }
            $lifecycle->drain();
            expect($request->context->cancelled())->toBeFalse();
            $events->append('handle-after-drain');
            $writer->end();
        },
        $expectedRuntime,
        hooks: $hooks,
    );

    $lifecycle->handle(lifecycleRequest('/active'), lifecycleWriter());

    expect(static fn() => $lifecycle->handle(lifecycleRequest('/new'), lifecycleWriter()))
        ->toThrow(LogicException::class, 'Application lifecycle is draining')
        ->and(iterator_to_array($events))->toBe([
            'handle-before-drain',
            'drain',
            'handle-after-drain',
            'reset',
        ]);
});

it('propagates an explicit worker shutdown reason to drain and shutdown hooks', function (): void {
    $expectedRuntime = RuntimeContext::standalone();
    /** @var ArrayObject<int|string, mixed> $reasons */
    $reasons = new ArrayObject();
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            expect($request->context->completed())->toBeFalse();
            $writer->end();
        },
        $expectedRuntime,
        hooks: new ApplicationLifecycleHooks(
            drain: static function (mixed $context, ShutdownReason $reason) use ($reasons, $expectedRuntime): void {
                \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
                $reasons->append('drain:' . $reason->value);
            },
            shutdown: static function (mixed $context, ShutdownReason $reason) use ($reasons, $expectedRuntime): void {
                \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
                $reasons->append('shutdown:' . $reason->value);
            },
        ),
    );

    $lifecycle->start();
    $lifecycle->drain(ShutdownReason::DEPLOYMENT_RELOAD);
    $lifecycle->shutdown();

    expect(iterator_to_array($reasons))->toBe([
        'drain:deployment_reload',
        'shutdown:deployment_reload',
    ]);
});

it('runs shutdown cleanup after warmup failure without accepting request work', function (): void {
    $expectedRuntime = RuntimeContext::standalone();
    /** @var ArrayObject<int|string, mixed> $events */
    $events = new ArrayObject();
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($events): void {
            expect($request->context->completed())->toBeFalse();
            expect($writer->isEnded())->toBeFalse();
            $events->append('handle');
        },
        $expectedRuntime,
        hooks: new ApplicationLifecycleHooks(
            boot: static function (mixed $context) use ($events, $expectedRuntime): void {
                \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
                $events->append('boot');
            },
            warmup: static function (mixed $context) use ($events, $expectedRuntime): void {
                \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
                $events->append('warmup');
                throw new RuntimeException('warmup failed');
            },
            drain: static function (mixed $context, ShutdownReason $reason) use ($events, $expectedRuntime): void {
                \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
                expect($reason)->toBe(ShutdownReason::SUPERVISOR_STOP);
                $events->append('drain');
            },
            shutdown: static function (mixed $context, ShutdownReason $reason) use ($events, $expectedRuntime): void {
                \PHPUnit\Framework\Assert::assertSame($expectedRuntime, $context);
                expect($reason)->toBe(ShutdownReason::SUPERVISOR_STOP);
                $events->append('shutdown');
            },
        ),
    );

    expect(static fn() => $lifecycle->start())->toThrow(RuntimeException::class, 'warmup failed');
    $lifecycle->shutdown();

    expect(iterator_to_array($events))->toBe(['boot', 'warmup', 'drain', 'shutdown']);
});

it('runs and retains every failing shutdown operation', function (): void {
    /** @var ArrayObject<int|string, mixed> $events */
    $events = new ArrayObject();
    $lifecycle = new ApplicationLifecycle(
        static function (): void {},
        RuntimeContext::standalone(),
        hooks: new ApplicationLifecycleHooks(
            drain: static function () use ($events): void {
                $events->append('drain');
                throw new RuntimeException('drain failed');
            },
            shutdown: static function () use ($events): void {
                $events->append('shutdown');
                throw new RuntimeException('shutdown hook failed');
            },
        ),
        legacyShutdown: static function () use ($events): void {
            $events->append('legacy');
            throw new RuntimeException('legacy shutdown failed');
        },
    );
    $lifecycle->start();

    $failure = null;
    try {
        $lifecycle->shutdown();
    } catch (ApplicationShutdownException $error) {
        $failure = $error;
    }

    expect(iterator_to_array($events))->toBe(['drain', 'shutdown', 'legacy']);
    \PHPUnit\Framework\Assert::assertInstanceOf(ApplicationShutdownException::class, $failure);
    expect($failure->shutdownFailures)->toHaveCount(3)
        ->and(array_map(
            static fn(Throwable $error): string => $error->getMessage(),
            $failure->shutdownFailures,
        ))->toBe(['drain failed', 'shutdown hook failed', 'legacy shutdown failed']);
});


it('holds admission and cleanup until asynchronous response ownership becomes terminal', function (): void {
    $capture = new class {
        public ?ResponseWriterInterface $writer = null;
    };
    $handled = [];
    /** @var ArrayObject<int|string, mixed> $state */
    $state = new ArrayObject(['resets' => 0]);
    $runtime = RuntimeContext::standalone();
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($capture, &$handled): void {
            $handled[] = $request->target;
            if ($request->target === '/async') {
                $capture->writer = $writer;

                return;
            }

            $writer->end();
        },
        $runtime,
        hooks: new ApplicationLifecycleHooks(resetters: [
            new class($state) implements RequestResetterInterface {
                /** @param ArrayObject<int|string, mixed> $state */
            public function __construct(private readonly ArrayObject $state) {}

                /** @throws \LogicException */
                #[\Override]
                public function reset(RequestContext $context): void
                {
                    unset($context);
                    $resets = $this->state['resets'] ?? null;
                    if (!is_int($resets)) {
                        throw new LogicException('Invalid reset-counter fixture state.');
                    }
                    $this->state['resets'] = $resets + 1;
                }
            },
        ]),
        admission: new \Infocyph\Runwire\Runtime\AdmissionPolicy(maxActiveRequests: 1),
    );
    $first = lifecycleRequest('/async');

    $lifecycle->handle($first, lifecycleWriter());
    expect($first->context->completed())->toBeFalse()
        ->and($state['resets'])->toBe(0);

    $rejected = [];
    $lifecycle->handle(lifecycleRequest('/rejected'), new CallbackResponseWriter(
        static function (int $status) use (&$rejected): void {
            $rejected[] = $status;
        },
        static function (): void {},
        static function (): void {},
        1_024,
    ));

    expect($handled)->toBe(['/async'])
        ->and($rejected)->toBe([503])
        ->and($capture->writer)->toBeInstanceOf(ResponseWriterInterface::class);

    $pendingWriter = $capture->writer;
    if (!$pendingWriter instanceof ResponseWriterInterface) {
        throw new LogicException('Asynchronous handler did not retain response ownership.');
    }
    $pendingWriter->end();

    expect($first->context->completed())->toBeTrue()
        ->and($state['resets'])->toBe(1);

    $lifecycle->handle(lifecycleRequest('/after'), lifecycleWriter());
    expect($handled)->toBe(['/async', '/after'])
        ->and($state['resets'])->toBe(2);
});

it('latches an unhealthy lifecycle after reset isolation fails and rejects reuse', function (): void {
    $failure = new RuntimeException('isolation reset failed');
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $writer->end($request->target);
        },
        RuntimeContext::standalone(),
        hooks: new ApplicationLifecycleHooks(resetters: [
            new class($failure) implements RequestResetterInterface {
                public function __construct(private readonly RuntimeException $failure) {}

                /**
                 * @throws \RuntimeException
                 */
                #[\Override]
                public function reset(RequestContext $context): void
                {
                    unset($context);

                    throw $this->failure;
                }
            },
        ]),
    );

    expect(fn () => $lifecycle->handle(lifecycleRequest('/dirty'), lifecycleWriter()))
        ->toThrow(RequestLifecycleException::class)
        ->and($lifecycle->healthy())->toBeFalse()
        ->and($lifecycle->healthFailure())->toBe($failure)
        ->and(fn () => $lifecycle->handle(lifecycleRequest('/next'), lifecycleWriter()))
        ->toThrow(LogicException::class, 'unhealthy');
});

it('latches asynchronous reset failure when a delayed response later terminates', function (): void {
    $capture = new class {
        public ?ResponseWriterInterface $writer = null;
    };
    $failure = new RuntimeException('late reset failed');
    $request = lifecycleRequest('/late');
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use ($capture): void {
            expect($request->target)->toBe('/late');
            $capture->writer = $writer;
        },
        RuntimeContext::standalone(),
        hooks: new ApplicationLifecycleHooks(resetters: [
            new class($failure) implements RequestResetterInterface {
                public function __construct(private readonly RuntimeException $failure) {}

                /**
                 * @throws \RuntimeException
                 */
                #[\Override]
                public function reset(RequestContext $context): void
                {
                    unset($context);

                    throw $this->failure;
                }
            },
        ]),
    );

    $lifecycle->handle($request, lifecycleWriter());

    expect($request->context->completed())->toBeFalse()
        ->and($lifecycle->healthy())->toBeTrue()
        ->and($capture->writer)->toBeInstanceOf(ResponseWriterInterface::class);
    $pendingWriter = $capture->writer;
    if (!$pendingWriter instanceof ResponseWriterInterface) {
        throw new LogicException('Delayed response was not captured by the handler.');
    }
    expect(fn () => $pendingWriter->end())->toThrow(RequestLifecycleException::class)
        ->and($request->context->completed())->toBeTrue()
        ->and($lifecycle->healthy())->toBeFalse()
        ->and($lifecycle->healthFailure())->toBe($failure);
});

it('releases admitted request state when lifecycle observer registration fails', function (): void {
    $runtime = RuntimeContext::standalone();
    $handled = 0;
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$handled): void {
            unset($request);
            ++$handled;
            $writer->end();
        },
        $runtime,
        admission: new AdmissionPolicy(maxActiveRequests: 1),
    );
    $request = lifecycleRequest();
    for ($i = 0; $i < 64; ++$i) {
        $request->context->cancellation->onCancel(static function (): void {});
    }

    expect(fn() => $lifecycle->handle($request, lifecycleWriter()))->toThrow(OverflowException::class);
    expect($request->context->completed())->toBeTrue()
        ->and($runtime->metrics->snapshot()->requestsActive)->toBe(0)
        ->and($handled)->toBe(0);
    $next = lifecycleRequest();
    $lifecycle->handle($next, lifecycleWriter());
    expect($next->context->completed())->toBeTrue()
        ->and($handled)->toBe(1)
        ->and($runtime->metrics->snapshot()->requestsActive)->toBe(0);
    $lifecycle->shutdown();
});

it('preserves the handler failure when the completion observer also fails', function (): void {
    $runtime = RuntimeContext::standalone();
    $request = lifecycleRequest('/completion-fault');
    $primary = new RuntimeException('handler failed');
    $secondary = new RuntimeException('completion observer failed');
    $request->context->observeCompletion(static function () use ($secondary): never {
        throw $secondary;
    });
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request) use ($primary): never {
            $request->context->setAttribute('private', true);

            throw $primary;
        },
        $runtime,
        admission: new AdmissionPolicy(maxActiveRequests: 1),
    );
    $caught = null;
    try {
        $lifecycle->handle($request, lifecycleWriter());
    } catch (RequestLifecycleException $error) {
        $caught = $error;
    }
    \PHPUnit\Framework\Assert::assertInstanceOf(RequestLifecycleException::class, $caught);
    expect($caught->requestFailure)->toBe($primary)
        ->and($caught->resetFailures)->toBe([$secondary])
        ->and($request->context->completed())->toBeTrue()
        ->and($request->context->attributes())->toBe([])
        ->and($lifecycle->healthFailure())->toBe($secondary)
        ->and($runtime->metrics->snapshot()->requestsActive)->toBe(0)
        ->and($runtime->metrics->snapshot()->requestsFailedTotal)->toBe(1)
        ->and(fn() => $lifecycle->handle(lifecycleRequest(), lifecycleWriter()))
        ->toThrow(LogicException::class, 'unhealthy');
    $lifecycle->shutdown();
});

it('counts a late request cleanup failure exactly once and refuses worker reuse', function (): void {
    $runtime = RuntimeContext::standalone();
    $request = lifecycleRequest('/late-cleanup');
    $failure = new RuntimeException('completion observer failed');
    $request->context->observeCompletion(static function () use ($failure): never {
        throw $failure;
    });
    $lifecycle = new ApplicationLifecycle(
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $request->context->setAttribute('private', true);
            $writer->end();
        },
        $runtime,
    );
    expect(fn() => $lifecycle->handle($request, lifecycleWriter()))
        ->toThrow(RequestLifecycleException::class)
        ->and($request->context->completed())->toBeTrue()
        ->and($request->context->attributes())->toBe([])
        ->and($lifecycle->healthFailure())->toBe($failure)
        ->and($runtime->metrics->snapshot()->requestsActive)->toBe(0)
        ->and($runtime->metrics->snapshot()->requestsFailedTotal)->toBe(1);
    $request->context->complete();
    expect($runtime->metrics->snapshot()->requestsFailedTotal)->toBe(1);
    $lifecycle->shutdown();
});

it('reuses immutable overload feedback independently for HTTP/1 and HTTP/2 under sustained rejection', function (): void {
    $runtime = RuntimeContext::standalone();
    $controller = new \Infocyph\Runwire\Runtime\Internal\AdmissionController(
        new AdmissionPolicy(maxActiveRequests: 1, retryAfterSeconds: 7),
        $runtime->metrics,
    );
    expect($controller->admit(ProtocolVersion::HTTP_1_1))->toBeTrue();
    $headersByProtocol = [];

    foreach ([ProtocolVersion::HTTP_1_1, ProtocolVersion::HTTP_2] as $version) {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            expect($controller->admit($version))->toBeFalse();
            $request = new HttpRequest('GET', '/', $version, new Headers(), new BufferedRequestBody(''));
            $writer = new CallbackResponseWriter(
                static function (int $status, Headers $headers) use (&$headersByProtocol, $version): void {
                    expect($status)->toBe(503)
                        ->and($headers->first('retry-after'))->toBe('7')
                        ->and($headers->first('content-length'))->toBe('0')
                        ->and($headers->first('connection'))->toBe($version === ProtocolVersion::HTTP_1_1 ? 'close' : null);
                    $headersByProtocol[$version->value][] = $headers;
                },
                static function (): void {},
                static function (): void {},
                1_024,
            );
            $controller->writeOverloadResponse($request, $writer);
            expect($writer->isEnded())->toBeTrue();
            $controller->writeOverloadResponse($request, $writer);
        }
    }

    foreach ($headersByProtocol as $headers) {
        expect($headers)->toHaveCount(3)
            ->and($headers[0])->toBe($headers[1])
            ->and($headers[1])->toBe($headers[2]);
    }
    expect($runtime->metrics->snapshot()->requestsFailedTotal)->toBe(6);
    $controller->release(ProtocolVersion::HTTP_1_1);
    expect($controller->admit(ProtocolVersion::HTTP_2))->toBeTrue();
    $controller->release(ProtocolVersion::HTTP_2);
});

it('rejects recursive startup without executing boot or warmup twice', function (): void {
    $events = [];
    $owner = new class {
        public ?ApplicationLifecycle $lifecycle = null;

        public function lifecycle(): ApplicationLifecycle
        {
            return $this->lifecycle ?? throw new LogicException('Fixture lifecycle not published.');
        }
    };
    $lifecycle = new ApplicationLifecycle(
        static function (): void {},
        RuntimeContext::standalone(),
        hooks: new ApplicationLifecycleHooks(
            boot: static function () use ($owner, &$events): void {
                $events[] = 'boot';
                $owner->lifecycle()->start();
            },
            warmup: static function () use (&$events): void {
                $events[] = 'warmup';
            },
            shutdown: static function () use (&$events): void {
                $events[] = 'shutdown';
            },
        ),
    );
    $owner->lifecycle = $lifecycle;
    expect(fn() => $lifecycle->start())->toThrow(\Infocyph\Runwire\Exception\ApplicationStartupException::class)
        ->and(fn() => $lifecycle->start())->toThrow(LogicException::class);
    $lifecycle->shutdown();
    expect($events)->toBe(['boot', 'shutdown']);
});

it('does not warm up after boot initiates shutdown and prevents recursive shutdown hooks', function (): void {
    $events = [];
    $owner = new class {
        public ?ApplicationLifecycle $lifecycle = null;

        public function lifecycle(): ApplicationLifecycle
        {
            return $this->lifecycle ?? throw new LogicException('Fixture lifecycle not published.');
        }
    };
    $lifecycle = new ApplicationLifecycle(
        static function (): void {},
        RuntimeContext::standalone(),
        hooks: new ApplicationLifecycleHooks(
            boot: static function () use ($owner, &$events): void {
                $events[] = 'boot';
                $owner->lifecycle()->shutdown();
            },
            warmup: static function () use (&$events): void {
                $events[] = 'warmup';
            },
            drain: static function () use ($owner, &$events): void {
                $events[] = 'drain';
                $owner->lifecycle()->shutdown();
            },
            shutdown: static function () use (&$events): void {
                $events[] = 'shutdown';
            },
        ),
    );
    $owner->lifecycle = $lifecycle;
    try {
        $lifecycle->start();
        \PHPUnit\Framework\Assert::fail('Expected startup interruption.');
    } catch (\Infocyph\Runwire\Exception\ApplicationStartupException $error) {
        expect($error->getPrevious()?->getMessage())->toContain('startup interrupted');
    }
    expect(fn() => $lifecycle->handle(lifecycleRequest(), lifecycleWriter()))->toThrow(LogicException::class);
    $lifecycle->shutdown();
    expect($events)->toBe(['boot', 'drain', 'shutdown']);
});

it('retires an unbooted application without running hooks or allowing later startup', function (): void {
    $events = [];
    $lifecycle = new ApplicationLifecycle(
        static function (): void {},
        RuntimeContext::standalone(),
        hooks: new ApplicationLifecycleHooks(
            boot: static function () use (&$events): void {
                $events[] = 'boot';
            },
            drain: static function () use (&$events): void {
                $events[] = 'drain';
            },
            shutdown: static function () use (&$events): void {
                $events[] = 'shutdown';
            },
        ),
    );
    $lifecycle->shutdown();
    $lifecycle->shutdown();
    expect($lifecycle->start(...))->toThrow(LogicException::class)
        ->and(fn() => $lifecycle->handle(lifecycleRequest(), lifecycleWriter()))->toThrow(LogicException::class)
        ->and($events)->toBe([]);
});

it('redacts lifecycle summary messages while retaining original failures for trusted callers', function (): void {
    $cause = new RuntimeException('private-upstream-credential');
    $cleanup = new RuntimeException('private-reset-secret');
    $startup = new \Infocyph\Runwire\Exception\ApplicationStartupException(\Infocyph\Runwire\Runtime\Enum\ApplicationStartupPhase::BOOT, $cause);
    $shutdown = new ApplicationShutdownException($cause, [$cleanup]);
    $request = new RequestLifecycleException($cause, [$cleanup]);

    foreach ([$startup, $shutdown, $request] as $error) {
        expect($error->getMessage())->not->toContain('private-')
            ->and($error->getPrevious())->toBe($cause);
    }
    expect($shutdown->shutdownFailures)->toBe([$cleanup])
        ->and($request->resetFailures)->toBe([$cleanup]);
});
