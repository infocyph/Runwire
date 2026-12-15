<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Throwable;

/**
 * Explicit HTTP/1.1 redirect/retry runner with strict request ownership.
 */
final class Http1PolicyClient
{
    private readonly HttpPolicyClient $client;

    /**
     * @param callable(int,Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Connection,?Throwable):void $onComplete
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
    ) {
        $this->client = new HttpPolicyClient($this->loop, $this->dialer, $this->request, $this->policy, $onHeaders, $onBody, $onComplete, $this->dialOptions, http1Only: true);
    }

    /**
     * Begin one bounded series of safe HTTP/1.1 requests.
     * @throws \RuntimeException
     */
    public function start(): void
    {
        $this->client->start();
    }
}
