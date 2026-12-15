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
    private ?HttpPolicyClient $client;

    /**
     * @param callable(int,Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Connection,?Throwable):void $onComplete
     * @throws \InvalidArgumentException
     */
    public function __construct(
        LoopInterface $loop,
        HappyEyeballsDialer $dialer,
        ClientRequest $request,
        ClientRedirectRetryPolicy $policy,
        callable $onHeaders,
        callable $onBody,
        callable $onComplete,
        ?DialOptions $dialOptions = null,
    ) {
        $this->client = new HttpPolicyClient($loop, $dialer, $request, $policy, $onHeaders, $onBody, $onComplete, $dialOptions, http1Only: true);
    }

    /**
     * Begin one bounded series of safe HTTP/1.1 requests.
     * @throws \RuntimeException
     */
    public function start(): void
    {
        $client = $this->client;
        if ($client === null) {
            throw new \RuntimeException('HTTP policy client may start only once.');
        }
        $this->client = null;
        $client->start();
    }
}
