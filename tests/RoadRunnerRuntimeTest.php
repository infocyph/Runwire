<?php

declare(strict_types=1);

use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\RoadRunnerOptions;
use Infocyph\Runwire\Runtime\Driver\RoadRunnerDriver;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Runtime\Host\RoadRunnerResponseWriter;
use Infocyph\Runwire\Runtime\Host\RoadRunnerSession;
use Infocyph\Runwire\Runtime\Host\RoadRunnerSessionInterface;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use Infocyph\Runwire\Runtime\RuntimeEnvironment;
use Infocyph\Runwire\Runtime\RuntimeSelector;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Supervisor\WorkerRecyclePolicy;

/**
 * @throws \OverflowException
 * @throws \InvalidArgumentException
 */
function roadRunnerRuntimeRequest(string $target): HttpRequest
{
    return new HttpRequest(
        method: 'GET',
        target: $target,
        version: ProtocolVersion::HTTP_2,
        headers: Headers::fromArray(['x-source' => 'roadrunner']),
        body: new BufferedRequestBody(''),
    );
}

it('normalizes RoadRunner host requests into the common HTTP contract', function (string $uri, string $target, bool $conflict = false): void {
    $hostRequest = new class($uri) {
        public string $body = '{"ok":true}';

        /** @var array<string, list<string>> */
        public array $headers = [
            'x-trace-id' => ['one', 'two'],
            'X-Trace-Id' => ['three'],
            'content-type' => ['application/json'],
            'Content-Length' => ['11'],
            'content-length' => ['11'],
        ];

        public string $method = 'POST';

        public string $protocol = 'HTTP/2.0';

        public string $remoteAddr = '203.0.113.7:44321';

        public function __construct(public string $uri) {}

        public function getRemoteAddr(): string
        {
            return $this->remoteAddr;
        }
    };
    $httpWorker = new class($hostRequest) {
        private ?object $request;

        public function __construct(object $request)
        {
            $this->request = $request;
        }

        public function waitRequest(): ?object
        {
            $request = $this->request;
            $this->request = null;

            return $request;
        }
    };
    $worker = new class {
        public int $stops = 0;

        public function stop(): void
        {
            ++$this->stops;
        }
    };

    $session = new RoadRunnerSession($worker, $httpWorker);
    if ($conflict) {
        $hostRequest->headers['content-length'] = ['12'];
        expect(fn() => $session->waitRequest(1_024))->toThrow(InvalidArgumentException::class);

        return;
    }
    $request = $session->waitRequest(1_024);
    \PHPUnit\Framework\Assert::assertNotNull($request);

    expect($request->method)->toBe('POST')
        ->and($request->target)->toBe($target)
        ->and($request->version)->toBe(ProtocolVersion::HTTP_2)
        ->and($request->headers->all('x-trace-id'))->toBe(['one', 'two', 'three'])
        ->and($request->body->read())->toBe('{"ok":true}')
        ->and($request->peerAddress)->toBe('203.0.113.7:44321')
        ->and($request->encrypted)->toBeTrue();
})->with([
    ['https://example.test/rr?q=1', '/rr?q=1'],
    ['https://example.test/rr?', '/rr?'],
    ['https://example.test', '/'],
    ['https://example.test', '/', true],
]);

it('streams RoadRunner response frames and recycles after the generic request budget', function (): void {
    $session = new class implements RoadRunnerSessionInterface {
        /** @var list<array{status: int, body: string, headers: array<string, list<string>>, end: bool}> */
        public array $responses = [];

        public int $stops = 0;

        private int $index = 0;

        /** @var list<HttpRequest> */
        private array $requests;

        /**
         * @throws \OverflowException
         * @throws \InvalidArgumentException
         */
        public function __construct()
        {
            $this->requests = [
                roadRunnerRuntimeRequest('/one'),
                roadRunnerRuntimeRequest('/two'),
                roadRunnerRuntimeRequest('/three'),
            ];
        }

        #[\Override]
        public function respond(int $status, string $body, array $headers, bool $endOfStream): void
        {
            $this->responses[] = [
                'status' => $status,
                'body' => $body,
                'headers' => $headers,
                'end' => $endOfStream,
            ];
        }

        #[\Override]
        public function stop(): void
        {
            ++$this->stops;
        }

        /**
         * @throws \RuntimeException
         */
        #[\Override]
        public function waitRequest(int $maxRequestBodyBytes): ?HttpRequest
        {
            if ($maxRequestBodyBytes < 1) {
                throw new RuntimeException('Unexpected RoadRunner request limit.');
            }
            if (!isset($this->requests[$this->index])) {
                return null;
            }

            return $this->requests[$this->index++];
        }
    };
    $handled = 0;
    $cleaned = 0;
    $shutdown = 0;
    $application = new RuntimeApplication(
        static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$handled): void {
            ++$handled;
            $writer->start(201, Headers::fromArray(['x-frame' => ['one', 'two']]));
            $writer->write($request->target . ':');
            $writer->end('done');
        },
        static function () use (&$cleaned): void {
            ++$cleaned;
        },
        static function () use (&$shutdown): void {
            ++$shutdown;
        },
    );
    $driver = new RoadRunnerDriver(
        new RoadRunnerOptions(maxResponseBytes: 1_024),
        static fn(): RoadRunnerSessionInterface => $session,
        recyclePolicy: new WorkerRecyclePolicy(maxRequests: 2),
    );

    $driver->run($application);

    expect($handled)->toBe(2)
        ->and($cleaned)->toBe(2)
        ->and($shutdown)->toBe(1)
        ->and($session->stops)->toBe(1)
        ->and($session->responses)->toHaveCount(4)
        ->and($session->responses[0])->toBe([
            'status' => 201,
            'body' => '/one:',
            'headers' => ['x-frame' => ['one', 'two']],
            'end' => false,
        ])
        ->and($session->responses[1])->toBe([
            'status' => 201,
            'body' => 'done',
            'headers' => ['x-frame' => ['one', 'two']],
            'end' => true,
        ]);
});

it('suppresses RoadRunner HEAD response body frames', function (): void {
    $session = new class implements RoadRunnerSessionInterface {
        /** @var list<array{status: int, body: string, headers: array<string, list<string>>, end: bool}> */
        public array $responses = [];

        #[\Override]
        public function respond(int $status, string $body, array $headers, bool $endOfStream): void
        {
            $this->responses[] = [
                'status' => $status,
                'body' => $body,
                'headers' => $headers,
                'end' => $endOfStream,
            ];
        }

        #[\Override]
        public function stop(): void {}

        /**
         * @throws \RuntimeException
         */
        #[\Override]
        public function waitRequest(int $maxRequestBodyBytes): ?HttpRequest
        {
            if ($maxRequestBodyBytes < 1) {
                throw new RuntimeException('Unexpected RoadRunner request limit.');
            }

            return null;
        }
    };
    $writer = new RoadRunnerResponseWriter($session, 64, true);

    $writer->end('hidden');

    expect($session->responses)->toBe([[
        'status' => 200,
        'body' => '',
        'headers' => [],
        'end' => true,
    ]]);
});

it('reports RoadRunner host protocols without claiming Runwire wire ownership', function (): void {
    $environment = new RuntimeEnvironment(
        sapi: 'cli',
        hostedDrivers: [RuntimeDriver::ROADRUNNER],
        opcacheAvailable: true,
        opcacheCliEnabled: true,
    );
    $selection = new RuntimeSelector()->select(
        new RuntimeOptions(driver: RuntimeDriver::ROADRUNNER),
        $environment,
    );

    expect($selection->capabilities->persistentApplication)->toBeTrue()
        ->and($selection->capabilities->supportsWorkerRecycle)->toBeTrue()
        ->and($selection->capabilities->supportsHttp1)->toBeTrue()
        ->and($selection->capabilities->supportsHttp2)->toBeFalse()
        ->and($selection->capabilities->ownsHttp1Wire)->toBeFalse()
        ->and($selection->capabilities->ownsHttp2Wire)->toBeFalse()
        ->and($selection->capabilities->toArray())->not->toHaveKey('owns_http3_wire');
});

it('enforces declared Content-Length in RoadRunner response writers', function (): void {
    $session = new class implements RoadRunnerSessionInterface {
        /** @var list<array{int,string,array<string,list<string>>,bool}> */
        public array $responses = [];

        #[\Override]
        public function respond(int $status, string $body, array $headers, bool $endOfStream): void
        {
            $this->responses[] = [$status, $body, $headers, $endOfStream];
        }

        #[\Override]
        public function stop(): void {}

        #[\Override]
        public function waitRequest(int $maxRequestBodyBytes): ?HttpRequest
        {
            unset($maxRequestBodyBytes);

            return null;
        }
    };

    $writer = new RoadRunnerResponseWriter($session, 64);
    $writer->start(200, Headers::fromArray(['content-length' => '2']));

    expect(fn () => $writer->end('abc'))
        ->toThrow(LogicException::class, 'exceeds declared Content-Length')
        ->and($session->responses)->toBe([]);

    $short = new RoadRunnerResponseWriter($session, 64);
    $short->start(200, Headers::fromArray(['content-length' => '3']));
    $short->write('ab');

    expect(fn () => $short->end())
        ->toThrow(LogicException::class, 'shorter than declared Content-Length')
        ->and($session->responses)->toHaveCount(1);

    $retry = new RoadRunnerResponseWriter($session, 64);
    $retry->start(200, Headers::fromArray(['content-length' => '3']));
    expect(fn() => $retry->end('a'))->toThrow(LogicException::class, 'shorter than declared Content-Length');
    expect($retry->end('abc')->accepted())->toBeTrue()
        ->and($session->responses)->toHaveCount(2)
        ->and($session->responses[1][1])->toBe('abc');
});

it('closes only the bound RoadRunner request on acknowledged stream cancellation', function (bool $failEnd): void {
    $session = new class($failEnd) implements RoadRunnerSessionInterface {
        public int $frames = 0;

        public function __construct(private readonly bool $failEnd) {}

        /**
         * @throws \LogicException
         * @throws \Infocyph\Runwire\Exception\CancelledException
         */
        #[\Override]
        public function respond(int $status, string $body, array $headers, bool $endOfStream): void
        {
            if ($status !== 200 || $body === 'unreachable' || $headers !== []) {
                throw new LogicException('Unexpected cancellation fixture response.');
            }
            if ($this->failEnd ? $endOfStream : $this->frames === 1) {
                throw new CancelledException(CancellationReason::TRANSPORT_CANCELLED);
            }
            ++$this->frames;
        }

        #[\Override]
        public function stop(): void {}

        #[\Override]
        public function waitRequest(int $maxRequestBodyBytes): ?HttpRequest
        {
            unset($maxRequestBodyBytes);

            return null;
        }
    };
    $context = roadRunnerRuntimeRequest('/cancelled')->context;
    $other = roadRunnerRuntimeRequest('/other')->context;
    $writer = new RoadRunnerResponseWriter($session, 64, requestContext: $context);
    $terminal = 0;
    $writer->onTerminal(static function () use (&$terminal): void {
        ++$terminal;
    });

    expect($writer->write('first')->accepted())->toBeTrue();
    $result = $failEnd ? $writer->end() : $writer->write('second');
    expect($result->state)->toBe(WriteState::CLOSED)
        ->and($writer->isEnded())->toBeTrue()
        ->and($context->cancellation->reason())->toBe(CancellationReason::TRANSPORT_CANCELLED)
        ->and($other->cancelled())->toBeFalse()
        ->and($writer->write('unreachable')->state)->toBe(WriteState::CLOSED)
        ->and($writer->end()->state)->toBe(WriteState::CLOSED)
        ->and($session->frames)->toBe(1)
        ->and($terminal)->toBe(1);
})->with([false, true]);

it('preserves a RoadRunner session factory failure while finishing application ownership', function (): void {
    $primary = new RuntimeException('session factory failure');
    $driver = new RoadRunnerDriver(new RoadRunnerOptions(), static function () use ($primary): never {
        throw $primary;
    });
    $application = new RuntimeApplication(static function (): void {});
    expect(fn() => $driver->run($application))->toThrow(RuntimeException::class, 'session factory failure');
    expect($application->start(...))->toThrow(LogicException::class);
    $driver->stop();
});


it('preserves RoadRunner final body accounting on a rejected host operation', function (): void {
    $session = new class implements RoadRunnerSessionInterface {
        public bool $reject = true;

        /** @var list<string> */
        public array $bodies = [];

        /** @throws \RuntimeException */
        #[\Override]
        public function respond(int $status, string $body, array $headers, bool $endOfStream): void
        {
            expect($status)->toBe(200)
                ->and($headers)->toBe(['content-length' => ['3']]);
            if ($endOfStream && $this->reject) {
                throw new RuntimeException('Host rejected final frame.');
            }

            $this->bodies[] = $body;
        }

        #[\Override]
        public function stop(): void {}

        #[\Override]
        public function waitRequest(int $maxRequestBodyBytes): ?HttpRequest
        {
            unset($maxRequestBodyBytes);

            return null;
        }
    };
    $writer = new RoadRunnerResponseWriter($session, 3);
    $writer->start(200, Headers::fromArray(['content-length' => '3']));
    $writer->write('a');

    expect(fn() => $writer->write('abc'))->toThrow(LogicException::class, 'exceeds declared Content-Length.')
        ->and(fn() => $writer->end('b'))->toThrow(LogicException::class, 'shorter than declared Content-Length.');
    expect(fn() => $writer->end('bc'))->toThrow(RuntimeException::class, 'Host rejected final frame.')
        ->and($writer->isEnded())->toBeFalse();

    $session->reject = false;
    expect($writer->end('bc')->accepted())->toBeTrue()
        ->and($session->bodies)->toBe(['a', 'bc'])
        ->and($writer->isEnded())->toBeTrue();
});
