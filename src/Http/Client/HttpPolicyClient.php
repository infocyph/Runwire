<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\Http\Client\Internal\HttpPolicyExecutionTrait;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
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
    use HttpPolicyExecutionTrait {
        dispatchAttempt as private dispatchDirectAttempt;
    }

    /** @var array{HttpSessionManager,string}|null */
    private ?array $poolRoute = null;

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
        $this->bodyCallback = $onBody instanceof ClientResponseBodyObserver ? $onBody : $onBody(...);
        $this->completion = $onComplete(...);
    }

    /**
     * Begin one bounded series of safe HTTP requests.
     * @throws \RuntimeException
     */
    public function start(): void
    {
        $this->startPolicy();
    }

    /**
     * Use registered tenant/origin partitions for every attempt. Completion
     * returns no physical connection; the manager retains transport ownership.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function startPooled(HttpSessionManager $manager, string $tenant): void
    {
        if ($this->started) {
            throw new RuntimeException('HTTP policy client may start only once.');
        }
        if (!$manager->uses($this->loop, $this->dialer) || $this->dialOptions !== null
            || ($this->http1Only && ($this->request->protocol->preferred !== ProtocolVersion::HTTP_1_1
                || $this->request->protocol->allowFallback || $this->request->protocol->allowedVersions !== [ProtocolVersion::HTTP_1_1]))) {
            throw new InvalidArgumentException('Pooled policy attempts require the same owner, registered dial policy and requested HTTP version.');
        }
        $this->poolRoute = [$manager, $tenant];
        $this->startPolicy();
    }

    /**
     * @param callable(int,Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Connection,?Throwable):void $onComplete
     * @throws \Throwable
     */
    private function dispatchAttempt(callable $onHeaders, callable $onBody, callable $onComplete): void
    {
        if ($this->poolRoute === null) {
            $this->dispatchDirectAttempt($onHeaders, $onBody, $onComplete);

            return;
        }
        [$manager, $tenant] = $this->poolRoute;
        $manager->send(
            $tenant,
            $this->request,
            $onHeaders,
            $onBody,
            static function (?Throwable $error) use ($onComplete): void {
                $onComplete(null, $error);
            },
        );
    }
}
