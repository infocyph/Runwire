<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Closure;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Metrics\DiagnosticsPolicy;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\ApplicationLifecycleHooks;
use Infocyph\Runwire\Runtime\CoroutineRequestHandler;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use Infocyph\Runwire\Runtime\Internal\NativeHttpWorker;
use Infocyph\Runwire\Runtime\Internal\WorkerDiagnosticsSampler;
use Infocyph\Runwire\Runtime\RequestResetterInterface;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerRecyclePolicy;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use RuntimeException;

/**
 * @throws \RuntimeException
 */
function nativeCompletionPid(): int
{
    $pid = getmypid();
    if ($pid === false) {
        throw new RuntimeException('Unable to obtain the native worker fixture process ID.');
    }

    return $pid;
}

/**
 * @throws \OverflowException
 */
function nativeCompletionRequest(): HttpRequest
{
    return new HttpRequest('GET', '/', ProtocolVersion::HTTP_1_1, new Headers(), new BufferedRequestBody(''));
}

/**
 * @throws \InvalidArgumentException
 */
function nativeCompletionWriter(): CallbackResponseWriter
{
    return new CallbackResponseWriter(static function (): void {}, static function (): void {}, static function (): void {}, 1024);
}

/**
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 * @throws \RuntimeException
 */
function nativeCompletionDispatch(string $owner, RuntimeApplication $application, WorkerContext $worker, RuntimeContext $runtime, SelectLoop $loop): Closure
{
    $sampler = new WorkerDiagnosticsSampler($worker, $runtime->metrics, new DiagnosticsPolicy(), $loop);
    if (!in_array($owner, [NativeHttpWorker::class], true)) {
        throw new InvalidArgumentException('Unknown native worker request-handler owner.');
    }
    $dispatch = (new ReflectionMethod($owner, 'requestHandler'))->invoke(null, $application, $worker, $sampler);
    if (!$dispatch instanceof Closure) {
        throw new RuntimeException('Native worker dispatch factory did not return a closure.');
    }

    return $dispatch;
}

it('counts native completion and recycles only after the coroutine and its children settle', function (string $owner): void {
    $loop = new SelectLoop();
    $runtime = RuntimeContext::standalone();
    $worker = new WorkerContext('test', 0, 1, nativeCompletionPid(), 0, recyclePolicy: new WorkerRecyclePolicy(maxRequests: 1));
    $events = [];
    $handler = new CoroutineRequestHandler(new CoroutineRuntime(), static function ($request, $writer, CoroutineScope $scope) use ($worker, &$events): void {
        expect($request->target)->toBe('/');
        $scope->spawn(static function () use ($scope, $worker, &$events): void {
            $scope->sleep(0.005);
            $events[] = [$worker->requestsTotal(), $worker->stopping()];
        });
        $writer->end('ok');
        $events[] = [$worker->requestsTotal(), $worker->stopping()];
    });
    $handler->attachLoop($loop);
    $application = new RuntimeApplication($handler, runtimeContext: $runtime);
    $request = nativeCompletionRequest();
    $writer = nativeCompletionWriter();

    try {
        nativeCompletionDispatch($owner, $application, $worker, $runtime, $loop)($request, $writer);
        $loop->delay(0.1, static function () use ($loop): void {
    $loop->stop();
});
        $loop->run();
        $request->context->complete();
        $writer->end();

        expect($events)->toBe([[0, false], [0, false]])
            ->and($request->context->completed())->toBeTrue()
            ->and($worker->requestsTotal())->toBe(1)
            ->and($worker->recycling())->toBeTrue();
    } finally {
        $worker->close();
    }
})->with([NativeHttpWorker::class]);

it('retires native workers when deferred coroutine cleanup fails after response end', function (string $owner): void {
    $loop = new SelectLoop();
    $runtime = RuntimeContext::standalone();
    $worker = new WorkerContext('test', 0, 1, nativeCompletionPid(), 0);
    $handler = new CoroutineRequestHandler(new CoroutineRuntime(), static function ($request, $writer, CoroutineScope $scope): void {
        unset($request);
        $writer->end('ok');
        $scope->sleep(0.005);
    });
    $handler->attachLoop($loop);
    $application = new RuntimeApplication($handler, runtimeContext: $runtime, lifecycle: new ApplicationLifecycleHooks(resetters: [
        new class implements RequestResetterInterface {
            /**
             * @throws \RuntimeException
             */
            #[\Override]
            public function reset(RequestContext $context): void
            {
                expect($context->completed())->toBeFalse();
                throw new RuntimeException('late reset failed');
            }
        },
    ]));
    $request = nativeCompletionRequest();

    try {
        nativeCompletionDispatch($owner, $application, $worker, $runtime, $loop)($request, nativeCompletionWriter());
        $loop->delay(0.1, static function () use ($loop): void {
    $loop->stop();
});
        $loop->run();

        expect($application->healthy())->toBeFalse()
            ->and($request->context->completed())->toBeTrue()
            ->and($worker->requestsTotal())->toBe(1)
            ->and($worker->stopping())->toBeTrue();
    } finally {
        $worker->close();
    }
})->with([NativeHttpWorker::class]);

it('keeps native work active through coroutine cancellation cleanup', function (string $owner): void {
    $loop = new SelectLoop();
    $runtime = RuntimeContext::standalone();
    $worker = new WorkerContext('test', 0, 1, nativeCompletionPid(), 0, recyclePolicy: new WorkerRecyclePolicy(maxRequests: 1));
    $events = [];
    $handler = new CoroutineRequestHandler(new CoroutineRuntime(), static function ($request, $writer, CoroutineScope $scope) use ($worker, &$events): void {
        expect($writer->isEnded())->toBeFalse();
        try {
            $scope->sleep(1.0);
        } finally {
            $events[] = [$request->context->completed(), $worker->requestsTotal(), $worker->stopping()];
        }
    });
    $handler->attachLoop($loop);
    $application = new RuntimeApplication($handler, runtimeContext: $runtime);
    $request = nativeCompletionRequest();

    try {
        nativeCompletionDispatch($owner, $application, $worker, $runtime, $loop)($request, nativeCompletionWriter());
        $loop->delay(0.005, static function () use ($request): void { $request->context->cancel(CancellationReason::TRANSPORT_CANCELLED); });
        $loop->delay(0.1, static function () use ($loop): void {
    $loop->stop();
});
        $loop->run();

        expect($events)->toBe([[false, 0, false]])
            ->and($request->context->completed())->toBeTrue()
            ->and($worker->requestsTotal())->toBe(1)
            ->and($worker->recycling())->toBeTrue();
    } finally {
        $worker->close();
    }
})->with([NativeHttpWorker::class]);

it('accounts rejected and synchronous failed native requests exactly once', function (string $owner): void {
    $loop = new SelectLoop();
    $runtime = RuntimeContext::standalone();
    $worker = new WorkerContext('test', 0, 1, nativeCompletionPid(), 0);
    $failure = new RuntimeException('synchronous failure');
    $application = new RuntimeApplication(static function () use ($failure): void {
        throw $failure;
    }, runtimeContext: $runtime);

    try {
        $dispatch = nativeCompletionDispatch($owner, $application, $worker, $runtime, $loop);
        expect(fn() : mixed => $dispatch(nativeCompletionRequest(), nativeCompletionWriter()))->toThrow($failure)
            ->and($worker->requestsTotal())->toBe(1);

        $application = new RuntimeApplication(static function (): void {}, runtimeContext: $runtime,
            admission: new \Infocyph\Runwire\Runtime\AdmissionPolicy(maxActiveRequests: 1));
        $dispatch = nativeCompletionDispatch($owner, $application, $worker, $runtime, $loop);
        $active = nativeCompletionRequest();
        $activeWriter = nativeCompletionWriter();
        $dispatch($active, $activeWriter);
        $rejected = nativeCompletionRequest();
        $status = null;
        $dispatch($rejected, new CallbackResponseWriter(
            static function (int $code) use (&$status): void { $status = $code; },
            static function (): void {}, static function (): void {}, 1024,
        ));

        expect($status)->toBe(503)
            ->and($rejected->context->completed())->toBeTrue()
            ->and($active->context->completed())->toBeFalse()
            ->and($worker->requestsTotal())->toBe(2);
        $activeWriter->end();
        expect($worker->requestsTotal())->toBe(3);
    } finally {
        $worker->close();
    }
})->with([NativeHttpWorker::class]);

it('drains an attached native TCP worker after a late coroutine reset failure', function (): void {
    $loop = new SelectLoop();
    $runtime = RuntimeContext::standalone();
    expect($runtime->metrics->httpBackpressure())->toBeNull();
    $worker = new WorkerContext('test', 0, 1, nativeCompletionPid(), 0);
    $handler = new CoroutineRequestHandler(new CoroutineRuntime(), static function ($request, $writer, CoroutineScope $scope): void {
        unset($request);
        $writer->end('native-response');
        $scope->sleep(0.005);
    });
    $server = \Infocyph\Runwire\Server::http('127.0.0.1:0', $handler)->withWorkers(1);
    $listener = \Infocyph\Runwire\Network\TcpListener::bind($server->address, $server->listener, $server->connection);
    $handle = NativeHttpWorker::attach(
        $loop, $worker, new \Infocyph\Runwire\Runtime\Internal\BoundServer($server, $listener),
        $runtime, new \Infocyph\Runwire\Runtime\RequestExecutionPolicy(),
        new ApplicationLifecycleHooks(resetters: [new class implements RequestResetterInterface {
            /**
             * @throws \RuntimeException
             */
            #[\Override]
            public function reset(RequestContext $context): void
            {
                expect($context->completed())->toBeFalse();
                throw new RuntimeException('native late reset failure');
            }
        }]),
    );
    expect($runtime->metrics->httpBackpressure()['http1']['connections'] ?? null)->toBe(0);
    $client = stream_socket_client('tcp://' . $listener->address());
    if (!is_resource($client)) {
        throw new RuntimeException('Unable to connect native lifecycle test client.');
    }

    try {
        fwrite($client, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $loop->delay(0.1, static function () use ($loop): void {
    $loop->stop();
});
        $loop->run();
        stream_set_blocking($client, false);

        expect(stream_get_contents($client))->toContain('native-response')
            ->and($worker->stopping())->toBeTrue()
            ->and($worker->requestsTotal())->toBe(1)
            ->and($handle->drained())->toBeTrue();
    } finally {
        fclose($client);
        $handle->close();
        $worker->close();
    }
});


it('finishes the first accepted HTTP request when recycling precedes header completion', function (string $prefix): void {
    $loop = new SelectLoop();
    $worker = new WorkerContext('test', 0, 1, nativeCompletionPid(), 0, recyclePolicy: new WorkerRecyclePolicy(gracefulTimeoutSeconds: 0.08));
    $events = [];
    $server = \Infocyph\Runwire\Server::http('127.0.0.1:0', static function (HttpRequest $request, ResponseWriterInterface $writer) use (&$events): void {
        $events[] = $request->target;
        $writer->end('accepted-first');
    });
    $listener = \Infocyph\Runwire\Network\TcpListener::bind($server->address, $server->listener, $server->connection);
    $handle = NativeHttpWorker::attach(
        $loop, $worker, new \Infocyph\Runwire\Runtime\Internal\BoundServer($server, $listener),
        RuntimeContext::standalone(), new \Infocyph\Runwire\Runtime\RequestExecutionPolicy(),
        new ApplicationLifecycleHooks(drain: static function () use (&$events): void { $events[] = 'drain'; }),
    );
    $client = stream_socket_client('tcp://' . $listener->address());
    if (!is_resource($client)) {
        throw new RuntimeException('Unable to connect recycling race test client.');
    }

    try {
        if ($prefix !== '') {
            fwrite($client, $prefix);
        }
        $loop->delay(0.01, static function () use ($worker): void {
    $worker->requestRecycle();
});
        $loop->delay(0.02, static function () use ($client, $prefix): void {
            $request = "GET /first HTTP/1.1\r\nHost: localhost\r\n\r\n";
            fwrite($client, substr($request, strlen($prefix)) . "GET /second HTTP/1.1\r\nHost: localhost\r\n\r\n");
        });
        $loop->delay(0.12, static function () use ($loop): void {
    $loop->stop();
});
        $loop->run();
        stream_set_blocking($client, false);
        $response = stream_get_contents($client);
        if (!is_string($response)) {
            throw new RuntimeException('Unable to read the recycled native HTTP response.');
        }

        expect($response)->toContain('accepted-first')
            ->and(substr_count($response, 'HTTP/1.1 200'))->toBe(1)
            ->and($events)->toBe(['/first', 'drain'])
            ->and($worker->requestsTotal())->toBe(1)
            ->and($handle->drained())->toBeTrue();
    } finally {
        fclose($client);
        $handle->close();
        $worker->close();
    }
})->with(['before first bytes' => '', 'partial headers' => "GET /first HTTP/1.1\r\nHost:"]);

it('bounds accepted idle connections by the recycling grace period', function (): void {
    $loop = new SelectLoop();
    $worker = new WorkerContext('test', 0, 1, nativeCompletionPid(), 0, recyclePolicy: new WorkerRecyclePolicy(gracefulTimeoutSeconds: 0.02));
    $drains = 0;
    $server = \Infocyph\Runwire\Server::http('127.0.0.1:0', static function (): void {
        throw new RuntimeException('An idle connection must not dispatch a request.');
    });
    $listener = \Infocyph\Runwire\Network\TcpListener::bind($server->address, $server->listener, $server->connection);
    $handle = NativeHttpWorker::attach(
        $loop, $worker, new \Infocyph\Runwire\Runtime\Internal\BoundServer($server, $listener),
        RuntimeContext::standalone(), new \Infocyph\Runwire\Runtime\RequestExecutionPolicy(),
        new ApplicationLifecycleHooks(drain: static function () use (&$drains): void { ++$drains; }),
    );
    $client = stream_socket_client('tcp://' . $listener->address());
    if (!is_resource($client)) {
        throw new RuntimeException('Unable to connect idle recycling test client.');
    }

    try {
        $loop->delay(0.01, static function () use ($worker): void {
    $worker->requestRecycle();
});
        $loop->delay(0.06, static function () use ($handle, &$drains): void {
            expect($handle->drained())->toBeTrue()->and($drains)->toBe(1);
        });
        $loop->delay(0.08, static function () use ($loop): void {
    $loop->stop();
});
        $loop->run();
        expect($worker->requestsTotal())->toBe(0);
    } finally {
        fclose($client);
        $handle->close();
        $worker->close();
    }
});

it('preserves native loop failure through teardown and retries unfinished attachment close', function (): void {
    $loop = new SelectLoop();
    $primary = new RuntimeException('loop failure');
    $secondary = new RuntimeException('close failure');
    $attempts = 0;
    $handle = new \Infocyph\Runwire\Runtime\Internal\NativeWorkerHandle(
        stop: static function (): void {},
        forceStop: static function (): void {},
        close: static function () use (&$attempts, $secondary): void {
            if (++$attempts === 1) {
                throw $secondary;
            }
        },
        drained: static fn(): bool => false,
    );
    $loop->defer(static function () use ($primary): void {
        throw $primary;
    });

    try {
        $handle->drive($loop);
        throw new LogicException('Expected combined shutdown failure.');
    } catch (\Infocyph\Runwire\Exception\ApplicationShutdownException $error) {
        expect($error->primaryFailure)->toBe($primary)
            ->and($error->shutdownFailures)->toBe([$secondary]);
    }

    expect($handle->drained())->toBeFalse();
    $handle->close();
    $handle->close();
    expect($attempts)->toBe(2)->and($handle->drained())->toBeTrue();
});

it('completes native HTTP application and listener shutdown despite a rejected stop watcher cancellation', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $worker = new WorkerContext('test', 0, 1, nativeCompletionPid(), 0);
    $shutdowns = 0;
    $server = \Infocyph\Runwire\Server::http('127.0.0.1:0', static function (): void {});
    $listener = \Infocyph\Runwire\Network\TcpListener::bind($server->address, $server->listener, $server->connection);
    $handle = NativeHttpWorker::attach(
        $loop, $worker, new \Infocyph\Runwire\Runtime\Internal\BoundServer($server, $listener),
        RuntimeContext::standalone(), new \Infocyph\Runwire\Runtime\RequestExecutionPolicy(),
        new ApplicationLifecycleHooks(shutdown: static function () use (&$shutdowns): void {
            ++$shutdowns;
        }),
    );

    try {
        $reactor->rejectDeleteIn = 1;
        expect($handle->close(...))->toThrow(\Infocyph\Runwire\Exception\ApplicationShutdownException::class)
            ->and($shutdowns)->toBe(1)
            ->and($listener->isClosed())->toBeTrue();
        $handle->close();
        expect($shutdowns)->toBe(1)->and($handle->drained())->toBeTrue();
    } finally {
        $worker->close();
    }
});

it('revokes and retries the owned native recycle deadline without dispatching stale force-close', function (): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $state = new \Infocyph\Runwire\Runtime\Internal\WorkerStopState(false);
    $calls = 0;
    $state->stop();
    $state->scheduleGrace($loop, 1.0, static function () use (&$calls): void {
        ++$calls;
    });
    try {
        $reactor->rejectClearCount = 1;
        expect(fn() => $state->cancelGrace($loop))->toThrow(RuntimeException::class)
            ->and($loop->diagnostics()->timersActive)->toBe(1);
        $state->cancelGrace($loop);
        $state->scheduleGrace($loop, 1.0, static function () use (&$calls): void {
            ++$calls;
        });
        expect($loop->diagnostics()->timersActive)->toBe(0)->and($calls)->toBe(0);
    } finally {
        $state->cancelGrace($loop);
    }
});

it('retires native listeners even when forced stop encounters unresolved executor retirement', function (string $transport): void {
    $reactor = new \Infocyph\Runwire\Tests\Fixtures\BatchOSwooleReactor();
    $loop = new \Infocyph\Runwire\Loop\SwooleLoop($reactor);
    $worker = new WorkerContext('force-stop', 0, 1, nativeCompletionPid(), 0);
    $executor = new \Infocyph\Runwire\Executor\ProcessExecutor($loop, 1, 1);

    if ($transport === 'udp') {
        $server = \Infocyph\Runwire\DatagramServer::udp('127.0.0.1:0', static function (): void {});
        $listener = \Infocyph\Runwire\Network\DatagramListener::bind($server->address);
        $handle = \Infocyph\Runwire\Runtime\Internal\NativeDatagramWorker::attach(
            $loop, $worker, new \Infocyph\Runwire\Runtime\Internal\BoundDatagramServer($server, $listener),
        );
    } elseif ($transport === 'tcp') {
        $server = \Infocyph\Runwire\StreamServer::tcp('127.0.0.1:0', static fn() => new \Infocyph\Runwire\Protocol\RawCodec(), static function (): void {});
        $listener = \Infocyph\Runwire\Network\TcpListener::bind($server->address);
        $handle = \Infocyph\Runwire\Runtime\Internal\NativeStreamWorker::attach(
            $loop, $worker, new \Infocyph\Runwire\Runtime\Internal\BoundStreamServer($server, $listener),
        );
    } else {
        $server = \Infocyph\Runwire\Server::http('127.0.0.1:0', static function (): void {});
        $listener = \Infocyph\Runwire\Network\TcpListener::bind($server->address);
        $handle = NativeHttpWorker::attach(
            $loop, $worker, new \Infocyph\Runwire\Runtime\Internal\BoundServer($server, $listener),
            RuntimeContext::standalone(), new \Infocyph\Runwire\Runtime\RequestExecutionPolicy(),
            new ApplicationLifecycleHooks(),
        );
    }

    try {
        $worker->ownExecutor($executor);
        $executor->submit(
            'sleep', ['milliseconds' => 1], static function (): void {},
            deadline: \Infocyph\Runwire\RequestDeadline::afterSeconds(60.0, hrtime(true)),
        );
        $reactor->rejectClearCount = 2;
        expect(fn() => $handle->stop(true))->toThrow(\Infocyph\Runwire\Exception\ApplicationShutdownException::class)
            ->and($worker->stopping())->toBeTrue()
            ->and($listener->isClosed())->toBeTrue()
            ->and($handle->drained())->toBeTrue();
    } finally {
        $reactor->rejectClearCount = 0;
        $handle->close();
        $worker->close();
        $executor->close();
    }
    expect($loop->diagnostics()->readWatchers)->toBe(0)
        ->and($loop->diagnostics()->timersActive)->toBe(0);
})->with(['http', 'tcp', 'udp']);
