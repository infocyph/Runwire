<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Client\Internal\Http1PolicyAttempt;
use Infocyph\Runwire\Http\Client\Internal\RetryAfterPolicy;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Protocol-aware redirect/retry runner with strict request ownership.
 *
 * Intermediate redirect bodies are consumed but not exposed. No cookie jar,
 * cross-origin credential forwarding or unsafe streaming-upload replay.
 */
final class HttpPolicyClient
{
    private readonly Closure $bodyCallback;

    private readonly Closure $completion;

    private readonly Closure $headCallback;

    private int $redirects = 0;

    private int $retries = 0;

    /** @var list<CancellationSubscription> */
    private array $retrySubscriptions = [];

    private ?int $retryTimer = null;

    private bool $settled = false;

    private bool $started = false;

    /**
     * @param callable(int,Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Connection,?Throwable):void $onComplete
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly HappyEyeballsDialer $dialer,
        private ClientRequest $request,
        private readonly ClientRedirectRetryPolicy $policy,
        callable $onHeaders,
        callable $onBody,
        callable $onComplete,
        private readonly ?DialOptions $dialOptions = null,
        private readonly bool $http1Only = false,
        private readonly ?int $maxRetryAfterSeconds = null,
    ) {
        if ($maxRetryAfterSeconds !== null && ($maxRetryAfterSeconds < 0 || $maxRetryAfterSeconds > 300)) {
            throw new InvalidArgumentException('HTTP Retry-After delay must be between 0 and 300 seconds.');
        }
        $this->headCallback = $onHeaders(...);
        $this->bodyCallback = $onBody(...);
        $this->completion = $onComplete(...);
    }

    /**
     * Begin one bounded series of safe HTTP requests.
     * @throws \RuntimeException
     */
    public function start(): void
    {
        if ($this->started) {
            throw new RuntimeException('HTTP policy client may start only once.');
        }
        $this->started = true;
        $this->send();
    }

    /**
     * @throws \RuntimeException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    private function assertRetryWindow(int $seconds): void
    {
        $this->request->cancellation?->throwIfCancelled();
        $this->dialOptions?->cancellation?->throwIfCancelled();
        if ($seconds >= RetryAfterPolicy::remaining($this->request, $this->dialOptions)) {
            throw new RuntimeException('HTTP Retry-After exceeds the remaining total deadline.');
        }
    }

    private function finish(?Connection $connection, ?Throwable $error): void
    {
        if ($this->settled) {
            $connection?->abort();

            return;
        }
        $this->settled = true;

        try {
            $this->releaseRetryWait();
        } catch (Throwable $failure) {
            $connection?->abort();
            $connection = null;
            $error ??= $failure;
        }
        ($this->completion)($connection, $error);
    }

    private function handleCompletion(Http1PolicyAttempt $attempt, ?Connection $connection, ?Throwable $error): void
    {
        if ($attempt->headError !== null) {
            $connection?->abort();
            $this->finish(null, $attempt->headError);

            return;
        }
        if ($error !== null && $this->policy->shouldRetry(
            $this->request,
            $this->retries,
            $error,
            $attempt->responseStarted || $attempt->redirect !== null || $attempt->retryAfter !== null,
        )) {
            $connection?->abort();
            ++$this->retries;
            $this->send();

            return;
        }
        if ($error !== null) {
            $connection?->abort();
            $this->finish(null, $error);

            return;
        }
        if ($attempt->retryAfter !== null) {
            $connection?->abort();
            ++$this->retries;
            $this->waitForRetry($attempt->retryAfter);

            return;
        }
        if ($attempt->redirect !== null) {
            $connection?->abort();
            ++$this->redirects;
            $this->request = $attempt->redirect;
            $this->send();

            return;
        }
        $this->finish($connection, null);
    }

    private function handleHeaders(Http1PolicyAttempt $attempt, int $status, Headers $headers): void
    {
        $retryAfter = $this->maxRetryAfterSeconds === null ? null : RetryAfterPolicy::seconds($this->request, $this->policy, $this->dialOptions, $this->retries, $this->maxRetryAfterSeconds, $status, $headers, time());
        if ($retryAfter !== null) {
            $attempt->retryAfter = $retryAfter;
            $attempt->suppressBody = true;

            return;
        }
        if (!$this->policy->isRedirect($status) || !$headers->has('location')) {
            $attempt->responseStarted = true;
            ($this->headCallback)($status, $headers);

            return;
        }

        $attempt->suppressBody = true;

        try {
            $locations = $headers->all('location');
            if (count($locations) !== 1) {
                throw new RuntimeException('Ambiguous HTTP redirect Location headers.');
            }
            $redirect = $this->policy->redirect($this->request, $locations[0], $this->redirects);
            $attempt->redirect = $redirect;
            if ($this->dialOptions?->tls !== null
                && ClientRedirectRetryPolicy::origin($this->request->uri)
                    !== ClientRedirectRetryPolicy::origin($redirect->uri)) {
                throw new RuntimeException('Explicit TLS trust cannot be copied to another origin.');
            }
        } catch (Throwable $error) {
            $attempt->headError = $error;
        }
    }

    private function isSettled(): bool
    {
        return $this->settled;
    }

    private function releaseRetryWait(): void
    {
        foreach ($this->retrySubscriptions as $subscription) {
            $subscription->unsubscribe();
        }
        $this->retrySubscriptions = [];
        $handle = $this->retryTimer;
        $this->retryTimer = null;
        if ($handle !== null) {
            $this->loop->cancel($handle);
        }
    }

    private function send(): void
    {
        if ($this->settled) {
            return;
        }
        $attempt = new Http1PolicyAttempt();

        try {
            $transport = $this->http1Only ? Http1OutboundClient::class : HttpNegotiatingOutboundClient::class;
            $transport::connect(
                $this->loop,
                $this->dialer,
                $this->request,
                function (int $status, Headers $headers) use ($attempt): void {
                    $this->handleHeaders($attempt, $status, $headers);
                },
                function (string $bytes) use ($attempt): void {
                    if (!$attempt->suppressBody) {
                        ($this->bodyCallback)($bytes);
                    }
                },
                function (?Connection $ready, ?Throwable $error) use ($attempt): void {
                    $this->handleCompletion($attempt, $ready, $error);
                },
                $this->dialOptions,
            );
        } catch (Throwable $error) {
            $this->finish(null, $error);
        }
    }

    /** @throws \Throwable */
    private function subscribeRetryCancellation(): void
    {
        foreach ([$this->request->cancellation, $this->dialOptions?->cancellation] as $token) {
            if ($this->isSettled()) {
                break;
            }
            if ($token === null) {
                continue;
            }
            $subscription = $token->onCancel(function (CancellationToken $cancelled): void {
                $this->finish(null, new CancelledException($cancelled->reason() ?? CancellationReason::HOST_CANCELLED));
            });
            if ($this->isSettled()) {
                $subscription->unsubscribe();
            } elseif ($subscription->active()) {
                $this->retrySubscriptions[] = $subscription;
            }
        }
    }

    private function waitForRetry(int $seconds): void
    {
        try {
            $this->assertRetryWindow($seconds);
            $resume = function (int $handle): void {
                if ($this->retryTimer !== $handle) {
                    return;
                }
                $this->retryTimer = null;

                try {
                    $this->releaseRetryWait();
                    $this->assertRetryWindow(0);
                    $this->send();
                } catch (Throwable $error) {
                    $this->finish(null, $error);
                }
            };
            $this->retryTimer = $seconds === 0 ? $this->loop->defer($resume) : $this->loop->delay($seconds, $resume);
            $this->subscribeRetryCancellation();
        } catch (Throwable $error) {
            $this->finish(null, $error);
        }
    }
}
