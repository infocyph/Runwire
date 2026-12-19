<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\RuntimeUnavailableException;
use Infocyph\Runwire\Executor\ProcessExecutor;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Loop\SwooleLoop;
use Infocyph\Runwire\RequestDeadline;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Resolves A and AAAA records using the existing bounded, off-loop executor.
 *
 * The resolver does not own the executor lifetime. There is no fallback
 * to blocking DNS in the loop thread.
 */
final readonly class AsyncDnsResolver implements DnsResolverInterface
{
    /** Reuse a loop-bound executor with explicit worker and queue limits. */
    public function __construct(private ProcessExecutor $executor) {}

    /**
     * Opt in at worker setup to native DNS when the supplied loop is in a verified host coroutine.
     * The caller retains the supplied executor and any injected resolver.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public static function forLoop(
        LoopInterface $loop,
        ProcessExecutor $executor,
        ?DnsResolverInterface $resolver = null,
        bool $preferNative = true,
    ): DnsResolverInterface {
        if ($resolver !== null) {
            return $resolver;
        }
        if ($preferNative && $loop instanceof SwooleLoop && $loop->nativeCoroutineActive()) {
            try {
                return new SwooleDnsResolver($loop);
            } catch (RuntimeUnavailableException) {
                // A host can provide a reactor without its coroutine DNS API.
            }
        }

        return new self($executor);
    }

    /**
     * Cancel one pending DNS operation, completing its callback exactly once.
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function cancel(int $id): bool
    {
        return $this->executor->cancel($id);
    }

    /**
     * Queue a hostname resolution on worker processes without blocking the loop.
     *
     * @param callable(list<string>, ?Throwable):void $completion
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    #[\Override]
    public function resolve(
        string $hostname,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        $endpoint = DialEndpoint::parse('tcp://' . $hostname . ':1');
        if ($endpoint->scheme !== 'tcp' || $endpoint->isIpLiteral) {
            throw new InvalidArgumentException('DNS resolution requires a valid hostname, not an IP literal.');
        }

        return $this->executor->submit(
            'dns',
            ['host' => $hostname],
            static function (mixed $result, ?Throwable $error) use ($completion): void {
                self::handleResponse($result, $error, $completion);
            },
            $token,
            $deadline,
        );
    }

    /**
     * @param callable(list<string>, ?Throwable):void $completion
     */
    private static function handleResponse(mixed $result, ?Throwable $error, callable $completion): void
    {
        if ($error !== null) {
            $completion([], $error);

            return;
        }
        if (!is_array($result)) {
            $completion([], new RuntimeException('DNS executor returned an invalid response.'));

            return;
        }

        try {
            $addresses = self::validatedAddresses($result);
        } catch (RuntimeException $failure) {
            $completion([], $failure);

            return;
        }
        $completion($addresses, null);
    }

    /**
     * @param array<mixed> $result
     * @return list<string>
     * @throws \RuntimeException
     */
    private static function validatedAddresses(array $result): array
    {
        $addresses = [];
        foreach ($result as $address) {
            if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException('DNS executor returned an invalid address.');
            }
            $addresses[$address] = $address;
            if (count($addresses) >= 16) {
                break;
            }
        }
        if ($addresses === []) {
            throw new RuntimeException('DNS returned no A or AAAA addresses.');
        }

        return array_values($addresses);
    }
}
