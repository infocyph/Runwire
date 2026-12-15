<?php

declare(strict_types=1);

use Infocyph\Runwire\FpmOptions;
use Infocyph\Runwire\Exception\ApplicationShutdownException;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Exception\RequestLifecycleException;
use Infocyph\Runwire\FrankenPhpOptions;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Runtime\Driver\FpmDriver;
use Infocyph\Runwire\Runtime\Driver\FrankenPhpDriver;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Enum\FrankenPhpMode;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Runtime\Host\HostRequestFactory;
use Infocyph\Runwire\Runtime\Host\HostProtocolVersion;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use Infocyph\Runwire\Runtime\RuntimeEnvironment;
use Infocyph\Runwire\Runtime\RuntimeSelector;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Supervisor\WorkerRecyclePolicy;

/**
 * @throws \OverflowException
 */
function hostRuntimeRequest(string $target = '/host'): HttpRequest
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
 * @param list<string> $chunks
 * @throws \InvalidArgumentException
 */
function hostRuntimeWriter(array &$chunks): ResponseWriterInterface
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

it('normalizes host request metadata into the common HTTP request contract', function (): void {
    $request = new HostRequestFactory()->fromServer([
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/submit?draft=1',
        'SERVER_PROTOCOL' => 'HTTP/2.0',
        'HTTP_X_TRACE_ID' => 'abc-123',
        'CONTENT_TYPE' => 'application/json',
        'REMOTE_ADDR' => '2001:db8::1',
        'REMOTE_PORT' => '12345',
        'SERVER_ADDR' => '127.0.0.1',
        'SERVER_PORT' => '443',
        'HTTPS' => 'on',
    ], '{"ok":true}', 1_024);

    expect($request->method)->toBe('POST')
        ->and($request->target)->toBe('/submit?draft=1')
        ->and($request->version)->toBe(ProtocolVersion::HTTP_2)
        ->and($request->headers->first('x-trace-id'))->toBe('abc-123')
        ->and($request->headers->first('content-type'))->toBe('application/json')
        ->and($request->peerAddress)->toBe('[2001:db8::1]:12345')
        ->and($request->localAddress)->toBe('127.0.0.1:443')
        ->and($request->encrypted)->toBeTrue()
        ->and($request->body->read())->toBe('{"ok":true}')
        ->and($request->body->eof())->toBeTrue();
});

it('normalizes scalar HTTP metadata and ignores unrelated or invalid host input', function (): void {
    $request = (new HostRequestFactory())->fromServer([
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/headers',
        'HTTP_X_REQUEST_ID' => 27,
        'HTTP_X_FLOAT' => 2.5,
        'HTTP_X_UNSUPPORTED' => ['not-a-scalar'],
        'CONTENT_LENGTH' => 0,
        'CONTENT_TYPE' => 'text/plain',
        'HTTP_X_EMPTY' => '',
        'UNRELATED_KEY' => 'ignored',
        'HTTP_HOST' => 'localhost',
    ], '', 1_024);

    expect($request->headers->first('x-request-id'))->toBe('27')
        ->and($request->headers->first('x-float'))->toBe('2.5')
        ->and($request->headers->first('x-unsupported'))->toBeNull()
        ->and($request->headers->first('content-length'))->toBe('0')
        ->and($request->headers->first('content-type'))->toBe('text/plain')
        ->and($request->headers->first('x-empty'))->toBe('')
        ->and($request->headers->first('unrelated-key'))->toBeNull()
        ->and($request->headers->first('host'))->toBe('localhost');
    $request->context->complete();
});

it('rejects explicit unsupported host protocol versions', function (string $protocol): void {
    expect(fn() => HostProtocolVersion::from($protocol))->toThrow(
        InvalidArgumentException::class,
        'Unsupported host HTTP protocol version',
    );
})->with(['HTTP/1.0', 'HTTP/4', 'garbage']);

it('enforces host response limits and common body suppression rules', function (): void {
    $headChunks = [];
    $headWriter = new CallbackResponseWriter(
        static function (): void {},
        static function (string $chunk) use (&$headChunks): void {
            $headChunks[] = $chunk;
        },
        static function (): void {},
        16,
        true,
    );
    $headResult = $headWriter->end('hidden');

    $limitedChunks = [];
    $limitedWriter = new CallbackResponseWriter(
        static function (): void {},
        static function (string $chunk) use (&$limitedChunks): void {
            $limitedChunks[] = $chunk;
        },
        static function (): void {},
        3,
    );
    $limitResult = $limitedWriter->write('four');

    expect($headResult->state)->toBe(WriteState::ACCEPTED)
        ->and($headChunks)->toBe([])
        ->and($limitResult->state)->toBe(WriteState::REJECTED_LIMIT)
        ->and($limitedChunks)->toBe([]);
});

it('runs FPM as one host-owned request with cleanup and shutdown', function (): void {
    $handled = 0;
    $cleaned = 0;
    $shutdown = 0;
    $chunks = [];
    $application = new RuntimeApplication(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$handled): void {
            ++$handled;
            $writer->end($request->target);
        },
        static function () use (&$cleaned): void {
            ++$cleaned;
        },
        static function () use (&$shutdown): void {
            ++$shutdown;
        },
    );
    $driver = new FpmDriver(
        new FpmOptions(),
        static fn(): HttpRequest => hostRuntimeRequest('/fpm'),
        static function (string $method) use (&$chunks): ResponseWriterInterface {
            return $method === 'GET'
                ? hostRuntimeWriter($chunks)
                : throw new RuntimeException('Unexpected host request method.');
        },
    );

    $driver->run($application);

    expect($handled)->toBe(1)
        ->and($cleaned)->toBe(1)
        ->and($shutdown)->toBe(1)
        ->and($chunks)->toBe(['/fpm']);
});

it('preserves a primary host failure when application shutdown also fails', function (): void {
    $application = new RuntimeApplication(
        static function (): void {
            throw new RuntimeException('handler failed');
        },
        shutdown: static function (): void {
            throw new RuntimeException('shutdown failed');
        },
    );
    $driver = new FpmDriver(
        new FpmOptions(),
        static fn(): HttpRequest => hostRuntimeRequest('/failure'),
        static function (): ResponseWriterInterface {
            $chunks = [];

            return hostRuntimeWriter($chunks);
        },
    );

    $failure = null;
    try {
        $driver->run($application);
    } catch (ApplicationShutdownException $error) {
        $failure = $error;
    }
    \PHPUnit\Framework\Assert::assertInstanceOf(ApplicationShutdownException::class, $failure);

    \PHPUnit\Framework\Assert::assertNotNull($failure->primaryFailure);
    expect($failure->primaryFailure->getMessage())->toBe('handler failed')
        ->and($failure->shutdownFailures)->toHaveCount(1)
        ->and($failure->shutdownFailures[0]->getMessage())->toBe('shutdown failed');
});

it('runs FrankenPHP classic mode as one request', function (): void {
    $handled = 0;
    $cleaned = 0;
    $shutdown = 0;
    $chunks = [];
    $application = new RuntimeApplication(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$handled): void {
            ++$handled;
            $writer->end($request->target);
        },
        static function () use (&$cleaned): void {
            ++$cleaned;
        },
        static function () use (&$shutdown): void {
            ++$shutdown;
        },
    );
    $driver = new FrankenPhpDriver(
        new FrankenPhpOptions(mode: FrankenPhpMode::CLASSIC),
        static fn(): HttpRequest => hostRuntimeRequest('/classic'),
        static function (string $method) use (&$chunks): ResponseWriterInterface {
            return $method === 'GET'
                ? hostRuntimeWriter($chunks)
                : throw new RuntimeException('Unexpected host request method.');
        },
    );

    $driver->run($application);

    expect($handled)->toBe(1)
        ->and($cleaned)->toBe(1)
        ->and($shutdown)->toBe(1)
        ->and($chunks)->toBe(['/classic']);
});

it('runs FrankenPHP worker requests with per-request cleanup and generic recycling', function (): void {
    $handled = 0;
    $cleaned = 0;
    $shutdown = 0;
    $workerCalls = 0;
    $chunks = [];
    $application = new RuntimeApplication(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$handled): void {
            ++$handled;
            $writer->end($request->target);
        },
        static function () use (&$cleaned): void {
            ++$cleaned;
        },
        static function () use (&$shutdown): void {
            ++$shutdown;
        },
    );
    $driver = new FrankenPhpDriver(
        new FrankenPhpOptions(mode: FrankenPhpMode::WORKER),
        static fn(): HttpRequest => hostRuntimeRequest('/worker'),
        static function (string $method) use (&$chunks): ResponseWriterInterface {
            return $method === 'GET'
                ? hostRuntimeWriter($chunks)
                : throw new RuntimeException('Unexpected host request method.');
        },
        static function (callable $handler) use (&$workerCalls): bool {
            ++$workerCalls;
            $handler();

            return true;
        },
        recyclePolicy: new WorkerRecyclePolicy(maxRequests: 2),
    );

    $driver->run($application);

    expect($workerCalls)->toBe(2)
        ->and($handled)->toBe(2)
        ->and($cleaned)->toBe(2)
        ->and($shutdown)->toBe(1)
        ->and($chunks)->toBe(['/worker', '/worker']);
});

it('reports FrankenPHP worker persistence without claiming Runwire wire ownership', function (): void {
    $environment = new RuntimeEnvironment(
        sapi: 'frankenphp',
        hostedDrivers: [RuntimeDriver::FRANKENPHP],
        frankenPhpWorkerMode: true,
        opcacheAvailable: true,
    );
    $selection = new RuntimeSelector()->select(
        new RuntimeOptions(
            driver: RuntimeDriver::FRANKENPHP,
            frankenPhp: new FrankenPhpOptions(mode: FrankenPhpMode::WORKER),
        ),
        $environment,
    );

    expect($selection->capabilities->persistentApplication)->toBeTrue()
        ->and($selection->capabilities->supportsHttp1)->toBeTrue()
        ->and($selection->capabilities->supportsHttp2)->toBeFalse()
        ->and($selection->capabilities->ownsHttp1Wire)->toBeFalse()
        ->and($selection->capabilities->ownsHttp2Wire)->toBeFalse();
});

it('enforces declared Content-Length in callback response writers', function (): void {
    $ended = 0;
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function () use (&$ended): void {
            ++$ended;
        },
        64,
    );
    $writer->start(200, Headers::fromArray(['content-length' => '2']));

    expect(fn () => $writer->end('abc'))
        ->toThrow(LogicException::class, 'exceeds declared Content-Length')
        ->and($ended)->toBe(0);

    $short = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {},
        static function () use (&$ended): void {
            ++$ended;
        },
        64,
    );
    $short->start(200, Headers::fromArray(['content-length' => '3']));
    $short->write('ab');

    expect(fn () => $short->end())
        ->toThrow(LogicException::class, 'shorter than declared Content-Length')
        ->and($ended)->toBe(0);
});

it('contains a finalized host transport cancellation without stopping the next request', function (): void {
    $request = hostRuntimeRequest('/disconnected');
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function (): void {
            throw new CancelledException(CancellationReason::TRANSPORT_CANCELLED);
        },
        static function (): void {},
        64,
        requestContext: $request->context,
    );
    $cleaned = 0;
    $application = new RuntimeApplication(
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $writer->end($request->target);
            $request->context->cancellation->throwIfCancelled();
        },
        requestCleanup: static function () use (&$cleaned): void {
            ++$cleaned;
        },
    );
    $application->start();
    $application->handle($request, $writer, true);
    $next = hostRuntimeRequest('/healthy');
    $chunks = [];
    $application->handle($next, hostRuntimeWriter($chunks), true);

    expect($request->context->completed())->toBeTrue()
        ->and($request->context->cancellation->reason())->toBe(CancellationReason::TRANSPORT_CANCELLED)
        ->and($next->context->completed())->toBeTrue()
        ->and($chunks)->toBe(['/healthy'])
        ->and($cleaned)->toBe(2)
        ->and($application->healthy())->toBeTrue();
    $application->shutdown();
});

it('does not swallow unconfirmed cancellation or reset failures', function (bool $resetFails): void {
    $request = hostRuntimeRequest();
    $writer = new CallbackResponseWriter(
        static function (): void {},
        static function () use ($resetFails): void {
            if ($resetFails) {
                throw new CancelledException(CancellationReason::TRANSPORT_CANCELLED);
            }
        },
        static function (): void {},
        64,
        requestContext: $request->context,
    );
    $application = new RuntimeApplication(
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $writer->end($request->target);

            throw new CancelledException(CancellationReason::TRANSPORT_CANCELLED);
        },
        requestCleanup: static function () use ($resetFails): void {
            if ($resetFails) {
                throw new RuntimeException('reset failure');
            }
        },
    );
    $application->start();

    expect(static fn () => $application->handle($request, $writer, true))
        ->toThrow($resetFails ? RequestLifecycleException::class : CancelledException::class);
    expect($request->context->completed())->toBeTrue()
        ->and($application->healthy())->toBe(!$resetFails);
    $application->shutdown();
})->with([false, true]);

it('validates positive host request limits including the maximum integer allowance', function (): void {
    $factory = new HostRequestFactory();
    expect(fn() => $factory->fromServer([], '', 0))->toThrow(InvalidArgumentException::class, 'positive')
        ->and(fn() => $factory->fromServer([], 'ab', 1))->toThrow(InvalidArgumentException::class, 'exceeds')
        ->and($factory->fromServer([], 'ab', PHP_INT_MAX)->body->read())->toBe('ab');
});

it('does not classify an explicit zero HTTPS host flag as encryption', function (): void {
    $factory = new HostRequestFactory();
    expect($factory->fromServer(['HTTPS' => '0'], '', 16)->encrypted)->toBeFalse()
        ->and($factory->fromServer(['HTTPS' => 'OFF'], '', 16)->encrypted)->toBeFalse()
        ->and($factory->fromServer(['HTTPS' => '1'], '', 16)->encrypted)->toBeTrue()
        ->and($factory->fromServer(['HTTPS' => 'off', 'REQUEST_SCHEME' => 'https'], '', 16)->encrypted)->toBeTrue();
});

it('does not attach out-of-range socket ports to host peer or local addresses', function (): void {
    $factory = new HostRequestFactory();
    $request = $factory->fromServer([
        'REMOTE_ADDR' => '2001:db8::1',
        'REMOTE_PORT' => '65536',
        'SERVER_ADDR' => '127.0.0.1',
        'SERVER_PORT' => 65_535,
    ], '', 16);
    expect($request->peerAddress)->toBe('2001:db8::1')
        ->and($request->localAddress)->toBe('127.0.0.1:65535');
});

it('rejects duplicate FrankenPHP host admission even when the host contains the callback error', function (): void {
    $cleaned = 0;
    $shutdown = 0;
    $chunks = [];
    $application = new RuntimeApplication(
        static function (HttpRequest $request, ResponseWriterInterface $writer): void {
            $writer->end($request->target);
        },
        static function () use (&$cleaned): void {
            ++$cleaned;
        },
        static function () use (&$shutdown): void {
            ++$shutdown;
        },
    );
    $driver = new FrankenPhpDriver(
        new FrankenPhpOptions(mode: FrankenPhpMode::WORKER),
        static fn(): HttpRequest => hostRuntimeRequest('/owned'),
        static function (string $method) use (&$chunks): ResponseWriterInterface {
            expect($method)->toBe('GET');

            return hostRuntimeWriter($chunks);
        },
        static function (callable $handler): bool {
            $handler();
            expect($handler)->toThrow(LogicException::class, 'no longer owned');

            return true;
        },
    );

    expect(fn() => $driver->run($application))->toThrow(LogicException::class, 'no longer owned')
        ->and($cleaned)->toBe(1)
        ->and($shutdown)->toBe(1)
        ->and($chunks)->toBe(['/owned']);
});

it('rejects a stale FrankenPHP callback from a retired host turn without touching the next request', function (): void {
    $chunks = [];
    $prior = null;
    $application = new RuntimeApplication(static function (HttpRequest $request, ResponseWriterInterface $writer): void {
        $writer->end($request->target);
    });
    $driver = new FrankenPhpDriver(
        new FrankenPhpOptions(mode: FrankenPhpMode::WORKER),
        static fn(): HttpRequest => hostRuntimeRequest('/fresh'),
        static function (string $method) use (&$chunks): ResponseWriterInterface {
            expect($method)->toBe('GET');

            return hostRuntimeWriter($chunks);
        },
        static function (callable $handler) use (&$prior): bool {
            if ($prior !== null) {
                expect($prior)->toThrow(LogicException::class, 'no longer owned');
            }
            $prior = Closure::fromCallable($handler);
            $handler();

            return true;
        },
        recyclePolicy: new WorkerRecyclePolicy(maxRequests: 2),
    );

    $driver->run($application);
    expect($chunks)->toBe(['/fresh', '/fresh']);
});

it('fences a synchronous host worker when owned work survives the request callback', function (): void {
    $request = hostRuntimeRequest('/escaped-work');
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

    expect(fn() => $application->handle($request, hostRuntimeWriter($chunks), completeResponse: true))
        ->toThrow(LogicException::class, 'unsettled owned work')
        ->and($application->healthy())->toBeFalse()
        ->and($request->context->cancellation->reason())->toBe(CancellationReason::HOST_CANCELLED)
        ->and($request->context->completed())->toBeFalse()
        ->and($cleaned)->toBe(0);
    expect(fn() => $application->handle(hostRuntimeRequest('/next'), hostRuntimeWriter($chunks), completeResponse: true))
        ->toThrow(LogicException::class, 'unhealthy');
    expect($request->context->finishOwnedWork(...))->toThrow(LogicException::class, 'unsettled owned work')
        ->and($request->context->completed())->toBeTrue()
        ->and($cleaned)->toBe(1)
        ->and($application->snapshot()->requestsActive)->toBe(0)
        ->and($application->snapshot()->requestsFailedTotal)->toBe(1);
    $application->shutdown();
});

it('allows synchronous host work that settles before the callback returns', function (): void {
    $request = hostRuntimeRequest('/joined-work');
    $chunks = [];
    $application = new RuntimeApplication(static function (HttpRequest $request, ResponseWriterInterface $writer): void {
        $request->context->beginOwnedWork();
        $request->context->finishOwnedWork();
        $writer->end('response');
    });

    $application->handle($request, hostRuntimeWriter($chunks), completeResponse: true);
    expect($request->context->completed())->toBeTrue()
        ->and($application->healthy())->toBeTrue()
        ->and($application->snapshot()->requestsActive)->toBe(0)
        ->and($chunks)->toBe(['response']);
    $application->shutdown();
});

it('rejects a host writer that never reaches terminal ownership', function (): void {
    $writer = new class implements ResponseWriterInterface {
        #[\Override]
        public function end(string $finalChunk = ''): \Infocyph\Runwire\Network\WriteResult
        {
            unset($finalChunk);

            return new \Infocyph\Runwire\Network\WriteResult(WriteState::REJECTED_LIMIT, 0);
        }

        #[\Override]
        public function isEnded(): bool
        {
            return false;
        }

        #[\Override]
        public function isStarted(): bool
        {
            return false;
        }

        #[\Override]
        public function onDrain(callable $callback): self
        {
            unset($callback);

            return $this;
        }

        #[\Override]
        public function onTerminal(callable $callback): self
        {
            unset($callback);

            return $this;
        }

        #[\Override]
        public function start(int $status = 200, ?Headers $headers = null): \Infocyph\Runwire\Network\WriteResult
        {
            unset($status, $headers);

            return new \Infocyph\Runwire\Network\WriteResult(WriteState::ACCEPTED, 0);
        }

        #[\Override]
        public function write(string $chunk): \Infocyph\Runwire\Network\WriteResult
        {
            unset($chunk);

            return new \Infocyph\Runwire\Network\WriteResult(WriteState::REJECTED_LIMIT, 0);
        }
    };
    $application = new RuntimeApplication(static function (): void {});
    $request = hostRuntimeRequest('/unfinished');
    expect(fn() => $application->handle($request, $writer, completeResponse: true))
        ->toThrow(LogicException::class, 'without terminal response ownership')
        ->and($request->context->completed())->toBeTrue()
        ->and($application->healthy())->toBeFalse()
        ->and($application->snapshot()->requestsActive)->toBe(0)
        ->and($application->snapshot()->requestsFailedTotal)->toBe(1);
    $application->shutdown();
});
