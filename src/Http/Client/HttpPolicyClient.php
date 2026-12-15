<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\Http\Client\Internal\HttpPolicyExecutionTrait;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use InvalidArgumentException;
use Throwable;

/**
 * Protocol-aware redirect/retry runner with strict request ownership.
 *
 * Intermediate redirect bodies are consumed but not exposed. No cookie jar,
 * cross-origin credential forwarding or unsafe streaming-upload replay.
 */
final class HttpPolicyClient
{
    use HttpPolicyExecutionTrait;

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
        $this->startPolicy();
    }
}
