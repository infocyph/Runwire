<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests\Support;

use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Http\Client\ClientProtocolPolicy;
use Infocyph\Runwire\Http\Client\ClientRedirectRetryPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\HttpPolicyClient;
use Infocyph\Runwire\Http\Client\HttpSessionManager;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Network\AsyncDnsResolver;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Dialer;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\RequestDeadline;
use PHPUnit\Framework\Assert;
use Throwable;

/** Independent peer requires every request on the same authenticated physical socket. */
final class ReferenceManagedPool
{
    /** @var array<string,string> */
    private array $bodies = [];

    /** @var array<string,?Throwable> */
    private array $errors = [];

    /** @var array<string,int> */
    private array $statuses = [];

    /** @throws \Throwable */
    public function verify(SelectLoop $loop, Dialer $numeric, int $port, string $cert, string $mode): void
    {
        $executor = new ProcessExecutor($loop, 1, 1);
        $dialer = new HappyEyeballsDialer($loop, $numeric, new AsyncDnsResolver($executor));
        $manager = new HttpSessionManager($loop, $dialer, 1, 1, 1);
        $origin = 'https://127.0.0.1:' . $port;
        $h2 = ProtocolVersion::HTTP_2;
        $fixed = $mode === 'managed-fixed-h2';
        $policy = $fixed
            ? new ClientProtocolPolicy($h2, [$h2])
            : new ClientProtocolPolicy($h2, [$h2, ProtocolVersion::HTTP_1_1], allowFallback: true);
        $options = new DialOptions(tls: new TlsClientOptions('127.0.0.1', caFile: $cert, alpnProtocols: $fixed ? ['h2'] : ['h2', 'http/1.1']));

        try {
            if ($fixed) {
                $manager->register('reference', $origin, $h2, 1, $options, 'reference-v1');
            } else {
                $manager->registerDynamic('reference', $origin, $policy, 1, $options, 'reference-v1');
            }
            if (str_contains($mode, 'policy')) {
                $this->verifyPolicy($loop, $dialer, $manager, $origin, $policy);
            } else {
                $this->verifyRequests($loop, $manager, $origin, $policy, $mode);
            }
            Assert::assertSame(1, $manager->diagnostics()['reserved_connections']);
        } finally {
            $manager->close();
            $dialer->close();
            $executor->close();
        }
    }

    private function assertResponses(string $mode): void
    {
        ksort($this->errors);
        ksort($this->statuses);
        ksort($this->bodies);
        if ($mode === 'managed-deadline') {
            Assert::assertCount(2, $this->errors);
            Assert::assertInstanceOf(\RuntimeException::class, $this->errors['one']);
            Assert::assertStringContainsString('deadline', $this->errors['one']->getMessage());
            Assert::assertNull($this->errors['two']);
            Assert::assertSame(['two' => 200], $this->statuses);
            Assert::assertSame(['two' => 'hyper-h2-second'], $this->bodies);

            return;
        }
        Assert::assertSame(['one' => null, 'two' => null], $this->errors);
        Assert::assertSame(['one' => 200, 'two' => 200], $this->statuses);
        Assert::assertSame(['one' => 'hyper-h2-first', 'two' => $mode === 'managed-slow' ? 'slow-second' : 'hyper-h2-second'], $this->bodies);
    }

    /** @throws \Throwable */
    private function verifyPolicy(SelectLoop $loop, HappyEyeballsDialer $dialer, HttpSessionManager $manager, string $origin, ClientProtocolPolicy $protocol): void
    {
        $client = new HttpPolicyClient(
            $loop,
            $dialer,
            new ClientRequest(
                'GET',
                $origin . '/multiplex/one',
                Headers::fromArray(['authorization' => 'Reference test']),
                protocol: $protocol,
                deadline: RequestDeadline::afterSeconds(6, hrtime(true)),
            ),
            new ClientRedirectRetryPolicy(maxRetries: 1),
            function (int $status): void {
                $this->statuses['final'] = $status;
            },
            function (string $bytes): void {
                $this->bodies['final'] = ($this->bodies['final'] ?? '') . $bytes;
            },
            function (?Connection $connection, ?Throwable $error) use ($loop): void {
                Assert::assertNull($connection);
                $this->errors['final'] = $error;
                $loop->stop();
            },
            maxRetryAfterSeconds: 1,
        );
        $client->startPooled($manager, 'reference');
        $loop->run();
        Assert::assertSame(['final' => null], $this->errors);
        Assert::assertSame(['final' => 200], $this->statuses);
        Assert::assertSame(['final' => 'reference-final'], $this->bodies);
    }

    /** @throws \Throwable */
    private function verifyRequests(SelectLoop $loop, HttpSessionManager $manager, string $origin, ClientProtocolPolicy $policy, string $mode): void
    {
        foreach (['one', 'two'] as $path) {
            $body = $mode === 'managed-upload' && $path === 'one' ? new ReferenceUploadSource() : null;
            $manager->send(
                'reference',
                new ClientRequest(
                    $body === null ? 'GET' : 'POST',
                    $origin . '/multiplex/' . $path,
                    body: $body,
                    protocol: $policy,
                    deadline: $mode === 'managed-deadline' && $path === 'one' ? RequestDeadline::afterSeconds(2.0, hrtime(true)) : null,
                ),
                function (int $status) use ($path): void {
                    $this->statuses[$path] = $status;
                },
                function (string $bytes) use ($path): void {
                    $this->bodies[$path] = ($this->bodies[$path] ?? '') . $bytes;
                },
                function (?Throwable $error) use ($path, $loop): void {
                    $this->errors[$path] = $error;
                    if (count($this->errors) === 2) {
                        $loop->stop();
                    }
                },
            );
        }
        $loop->run();
        $this->assertResponses($mode);
    }
}
