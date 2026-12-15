<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\Exception\RequestLifecycleException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Metrics\Enum\ApplicationErrorClass;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\RuntimeContext;
use LogicException;
use Throwable;

/**
 * Owns exactly-once terminal accounting for one admitted application request.
 *
 * @internal
 */
final class RequestFinalizer
{
    /** @var Closure(): void */
    private readonly Closure $finalized;

    /** @var Closure(RequestContext): list<Throwable> */
    private readonly Closure $reset;

    /** @var Closure(Throwable): void */
    private readonly Closure $unhealthy;

    private ?CancellationSubscription $cancellationSubscription = null;

    private bool $finalizedRequest = false;

    private bool $handlerRunning = true;

    private ?Throwable $requestFailure = null;

    private bool $terminalObserved = false;

    /**
     * @param callable(RequestContext): list<Throwable> $reset
     * @param callable(): void $finalized
     * @param callable(Throwable): void $unhealthy
     */
    public function __construct(
        private readonly RequestContext $context,
        private readonly ProtocolVersion $version,
        private readonly RuntimeContext $runtimeContext,
        private readonly RequestExecutionPolicy $requestExecution,
        private readonly AdmissionController $admission,
        private readonly int $memoryAtStart,
        callable $reset,
        callable $finalized,
        callable $unhealthy,
    ) {
        $this->reset = Closure::fromCallable($reset);
        $this->finalized = Closure::fromCallable($finalized);
        $this->unhealthy = Closure::fromCallable($unhealthy);
    }

    /**
     * Attach the lifecycle-owned request cancellation subscription.
     */
    public function attachCancellation(CancellationSubscription $subscription): void
    {
        $this->cancellationSubscription = $subscription;
    }

    /**
     * Observe request cancellation after its cancellation source has been updated.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\RequestLifecycleException
     * @throws \Throwable
     */
    public function cancelled(): void
    {
        $this->finalizeIfReady();
    }

    /**
     * Preserve the first handler/response failure that terminates request execution.
     */
    public function handlerFailed(Throwable $failure): void
    {
        $this->requestFailure ??= $failure;
    }

    /**
     * Mark the synchronous application handler stack as exited.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\RequestLifecycleException
     * @throws \Throwable
     */
    public function handlerFinished(): void
    {
        $this->handlerRunning = false;
        $this->finalizeIfReady();
    }

    /**
     * A synchronous host turn must not return unsettled request-owned work.
     * @throws \Throwable
     */
    public function hostTurnFinished(): void
    {
        if ($this->context->hasOwnedWork()) {
            $failure = $this->requestFailure ?? new LogicException('Hosted request returned with unsettled owned work.');
            $this->handlerFailed($failure);
            ($this->unhealthy)($failure);
            $this->context->cancel(CancellationReason::HOST_CANCELLED);
            $this->handlerFinished();

            throw $failure;
        }
        if (!$this->terminalObserved && $this->requestFailure === null) {
            $failure = new LogicException('Hosted request returned without terminal response ownership.');
            $this->handlerFailed($failure);
            ($this->unhealthy)($failure);
        }

        $this->handlerFinished();
    }

    /**
     * Observe settlement of request-owned asynchronous work.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\RequestLifecycleException
     * @throws \Throwable
     */
    public function ownedWorkSettled(): void
    {
        $failure = $this->context->ownedWorkFailure();
        if ($failure !== null) {
            $this->handlerFailed($failure);
        }

        $this->finalizeIfReady();
    }

    /**
     * Observe terminal response ownership.
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\RequestLifecycleException
     * @throws \Throwable
     */
    public function terminal(): void
    {
        $this->terminalObserved = true;
        $this->finalizeIfReady();
    }

    /** @param list<Throwable> $resetFailures */
    private static function errorClass(
        RequestContext $context,
        ?Throwable $requestFailure,
        array $resetFailures,
    ): ?ApplicationErrorClass {
        return ApplicationErrorClass::fromCancellation($context->cancellation->reason()) ?? match (true) {
            $requestFailure !== null => ApplicationErrorClass::HANDLER_EXCEPTION,
            $resetFailures !== [] => ApplicationErrorClass::RESETTER_FAILURE,
            default => null,
        };
    }

    /**
     * Release admission and complete request ownership even when a late cleanup step fails.
     * @param list<Throwable> $failures
     * @return list<Throwable>
     */
    private function completeCleanup(array $failures, ?ApplicationErrorClass $errorClass): array
    {
        try {
            $this->runtimeContext->metrics->maybeCollectGarbage($this->requestExecution->gc);
        } catch (Throwable $error) {
            ($this->unhealthy)($error);
            $failures[] = $error;
        }
        $this->admission->release($this->version);

        try {
            $this->context->complete();
        } catch (Throwable $error) {
            ($this->unhealthy)($error);
            $failures[] = $error;
        }
        if ($errorClass === null && $failures !== []) {
            $this->runtimeContext->metrics->recordError(ApplicationErrorClass::RESETTER_FAILURE, requestFailure: true);
        }

        return $failures;
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\RequestLifecycleException
     * @throws \Throwable
     */
    private function finalize(): void
    {
        $this->finalizedRequest = true;
        $this->cancellationSubscription?->unsubscribe();
        $this->cancellationSubscription = null;
        $resetFailures = ($this->reset)($this->context);
        if ($resetFailures !== []) {
            ($this->unhealthy)($resetFailures[0]);
        }

        ($this->finalized)();
        $errorClass = self::errorClass($this->context, $this->requestFailure, $resetFailures);
        $this->runtimeContext->metrics->requestCompleted(
            $this->context,
            $this->version,
            $this->memoryAtStart,
            $errorClass,
        );
        $resetFailures = $this->completeCleanup($resetFailures, $errorClass);

        if ($this->requestFailure !== null) {
            if ($resetFailures !== []) {
                throw new RequestLifecycleException($this->requestFailure, $resetFailures);
            }

            throw $this->requestFailure;
        }
        if ($resetFailures !== []) {
            throw new RequestLifecycleException(null, $resetFailures);
        }
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\RequestLifecycleException
     * @throws \Throwable
     */
    private function finalizeIfReady(): void
    {
        if ($this->finalizedRequest || $this->handlerRunning || $this->context->hasOwnedWork()) {
            return;
        }

        $ownedFailure = $this->context->ownedWorkFailure();
        if ($ownedFailure !== null) {
            $this->handlerFailed($ownedFailure);
        }
        if (!$this->terminalObserved && $this->requestFailure === null && !$this->context->cancelled()) {
            return;
        }

        $this->finalize();
    }
}
