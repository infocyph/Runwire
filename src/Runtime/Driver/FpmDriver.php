<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Driver;

use Closure;
use Infocyph\Runwire\FpmOptions;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime\Host\HostDriverInterface;
use Infocyph\Runwire\Runtime\Host\HostRequestFactory;
use Infocyph\Runwire\Runtime\Host\NativePhpResponseWriterFactory;
use Infocyph\Runwire\Runtime\Internal\ApplicationShutdown;
use Infocyph\Runwire\Runtime\RuntimeApplicationInterface;
use Throwable;

/**
 * Runs a single request through PHP-FPM's request-owned lifecycle.
 */
final readonly class FpmDriver implements HostDriverInterface
{
    private int $maxResponseBytes;

    /** @var Closure(): HttpRequest */
    private Closure $requestFactory;

    /** @var Closure(string): ResponseWriterInterface|null */
    private ?Closure $writerFactory;

    /**
     * @param callable(): HttpRequest|null $requestFactory
     * @param callable(string): ResponseWriterInterface|null $writerFactory
     */
    public function __construct(
        FpmOptions $options,
        ?callable $requestFactory = null,
        ?callable $writerFactory = null,
    ) {
        $hostRequestFactory = new HostRequestFactory();
        $this->maxResponseBytes = $options->maxResponseBytes;
        $this->requestFactory = $requestFactory === null
            ? static fn(): HttpRequest => $hostRequestFactory->fromGlobals($options->maxRequestBodyBytes)
            : Closure::fromCallable($requestFactory);
        $this->writerFactory = $writerFactory === null ? null : Closure::fromCallable($writerFactory);
    }

    /**
     * Handles the current FPM request and shuts down the application lifecycle.
     * @throws \Infocyph\Runwire\Exception\ApplicationShutdownException
     * @throws \Throwable
     */
    #[\Override]
    public function run(RuntimeApplicationInterface $application): void
    {
        $failure = null;

        try {
            $application->start();
            $request = ($this->requestFactory)();
            $this->handleRequest($application, $request);
        } catch (Throwable $error) {
            $failure = $error;
        }

        ApplicationShutdown::finish($application, $failure);
    }

    /**
     * Requests driver shutdown; FPM owns the request process lifecycle.
     */
    #[\Override]
    public function stop(): void {}

    /** @throws \Throwable */
    private function handleRequest(RuntimeApplicationInterface $application, HttpRequest $request): void
    {
        if ($this->writerFactory !== null) {
            $application->handle($request, ($this->writerFactory)($request->method), completeResponse: true);

            return;
        }

        new NativePhpResponseWriterFactory()->dispatch($application, $request, $this->maxResponseBytes);
    }
}
