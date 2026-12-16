<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime;

use Closure;
use Infocyph\Runwire\Coroutine\CoroutinePolicy;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Task;
use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Loop\Internal\NativeSwooleReactor;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Throwable;

/**
 * Adapts an HTTP handler to execute within a request-scoped coroutine runtime.
 */
final class CoroutineRequestHandler implements LoopAwareRequestHandlerInterface
{
    /** @var Closure(HttpRequest, ResponseWriterInterface, CoroutineScope): void */
    private readonly Closure $handler;

    private ?CoroutineRuntime $attachedRuntime = null;

    /** @param callable(HttpRequest, ResponseWriterInterface, CoroutineScope): void $handler */
    public function __construct(
        private readonly CoroutineRuntime $runtime,
        callable $handler,
    ) {
        $this->handler = Closure::fromCallable($handler);
    }

    /**
     * Executes one HTTP request inside a coroutine scope.
     * @throws \Throwable
     */
    public function __invoke(HttpRequest $request, ResponseWriterInterface $writer): void
    {
        $callback = function (CoroutineScope $scope) use ($request, $writer): void {
            ($this->handler)($request, $writer, $scope);
        };
        if ($this->attachedRuntime === null) {
            $this->runtime->runRequest($request->context, $callback);

            return;
        }

        $request->context->beginOwnedWork();

        try {
            $this->attachedRuntime->attachRequest(
                $request->context,
                $callback,
                static function (Task $task) use ($request): void {
                    $request->context->finishOwnedWork($task->failure());
                },
            );
        } catch (Throwable $error) {
            $request->context->finishOwnedWork($error);

            throw $error;
        }
    }

    /**
     * Bind each hosted request to its own scheduler on the worker's existing reactor.
     *
     * @param callable(HttpRequest, ResponseWriterInterface, CoroutineScope, SwooleLoop): void $handler
     * @return Closure(HttpRequest, ResponseWriterInterface): void
     */
    public static function forSwoole(callable $handler, ?CoroutinePolicy $policy = null): Closure
    {
        return static function (HttpRequest $request, ResponseWriterInterface $writer) use ($handler, $policy): void {
            $host = $request->context->runtime();
            if ($host->driver !== RuntimeDriver::SWOOLE || !$host->capabilities->hostNativeCoroutines) {
                throw new RuntimeUnavailableException('The handler requires a Swoole/OpenSwoole request context.');
            }

            // Cache only immutable native method bindings, never a request or loop.
            static $reactor = null;
            if (!$reactor instanceof NativeSwooleReactor) {
                $reactor = new NativeSwooleReactor();
            }
            if ($reactor->coroutineId() < 0) {
                throw new RuntimeUnavailableException('The handler requires an active host coroutine.');
            }
            $loop = new SwooleLoop($reactor);
            (new CoroutineRuntime($loop, $policy))->runRequest($request->context, static function (CoroutineScope $scope) use ($handler, $request, $writer, $loop): void {
                $handler($request, $writer, $scope, $loop);
            });
        };
    }

    /**
     * Attach request scopes to a runtime-owned loop without taking loop ownership.
     */
    #[\Override]
    public function attachLoop(LoopInterface $loop): void
    {
        $this->attachedRuntime = $this->runtime->withLoop($loop);
    }
}
