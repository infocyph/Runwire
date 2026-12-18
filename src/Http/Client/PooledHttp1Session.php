<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Coroutine\Internal\CancellationWait;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\BoundedConnectionPool;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\DialEndpoint;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use Infocyph\Runwire\Network\PoolIsolationKey;
use Infocyph\Runwire\Network\TlsClientOptions;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Explicit tenant/origin-scoped H1 keep-alive session, backed by a bounded
 * pool. Never pools H2 streams or silently downgrades ALPN.
 */
final class PooledHttp1Session
{
    private readonly string $host;

    private readonly PoolIsolationKey $key;

    private readonly DialOptions $options;

    private readonly BoundedConnectionPool $pool;

    private readonly int $port;

    private readonly string $scheme;

    /** @var array<int,CancellationWait> */
    private array $admissionWaits = [];

    private bool $closed = false;

    /** @var array<int,OutboundHttpHandle> */
    private array $inFlight = [];

    /**
     * Construct one immutable connection trust domain, shared by H1 requests.
     * @param string $scope Opaque worker/tenant identifier; do not reuse across tenants.
     * @param string|null $tlsPolicyIdentity Revisioned certificate/trust policy for HTTPS.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly HappyEyeballsDialer $dialer,
        string $origin,
        string $scope,
        ?DialOptions $options = null,
        ?string $tlsPolicyIdentity = null,
        int $maxConnections = 8,
    ) {
        $parts = self::parseOrigin($origin);
        $this->scheme = $parts['scheme'];
        $this->host = $parts['host'];
        $this->port = $parts['port'];
        $endpoint = DialEndpoint::parse('tcp://' . $this->host . ':' . $this->port);
        $options ??= new DialOptions();

        if ($options->cancellation !== null || $options->deadline !== null) {
            throw new InvalidArgumentException('H1 session deadlines and cancellation belong to each request.');
        }
        $secure = $this->scheme === 'https';

        if ($secure && $tlsPolicyIdentity === null) {
            throw new InvalidArgumentException('HTTPS session pooling needs an explicit revisioned TLS policy identity.');
        }

        if (!$secure && ($options->tls !== null || $tlsPolicyIdentity !== null)) {
            throw new InvalidArgumentException('Plaintext session cannot hold a TLS trust policy.');
        }
        $peerName = trim($this->host, '[]');
        $tls = $secure ? ($options->tls ?? new TlsClientOptions($peerName, alpnProtocols: ['http/1.1'])) : null;

        if ($tls !== null && (strcasecmp($tls->peerName, $peerName) !== 0
            || $tls->alpnProtocols !== ['http/1.1'])) {
            throw new InvalidArgumentException('Session TLS must verify the exact original peer and H1 ALPN.');
        }
        $this->options = new DialOptions(
            $options->connectTimeoutSeconds,
            connectionLimits: $options->connectionLimits,
            tcpNoDelay: $options->tcpNoDelay,
            tls: $tls,
            addressPolicy: $options->addressPolicy,
        );
        $this->key = new PoolIsolationKey(
            $endpoint,
            $scope,
            $tls,
            $tlsPolicyIdentity,
            $secure ? 'http/1.1' : null,
        );
        $this->pool = new BoundedConnectionPool($loop, maxActive: $maxConnections, enableMetrics: true);
    }

    /**
     * Create a managed session without optional pool timing and counters.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public static function withoutMetrics(
        LoopInterface $loop,
        HappyEyeballsDialer $dialer,
        string $origin,
        string $scope,
        ?DialOptions $options = null,
        ?string $tlsPolicyIdentity = null,
        int $maxConnections = 8,
    ): self {
        $session = new self($loop, $dialer, $origin, $scope, $options, $tlsPolicyIdentity, $maxConnections);
        $session->pool->disableMetrics();

        return $session;
    }

    /**
     * Close idle connections and cancel active work; remaining callbacks settle once.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->closed = true;
        $failure = ConnectionCallbackDispatcher::retire(null, $this->pool->close(...));
        foreach ($this->inFlight as $handle) {
            $failure = ConnectionCallbackDispatcher::retire($failure, static function () use ($handle): void {
                $handle->cancel();
            });
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Bounded pool counters, including actual healthy keep-alive reuse.
     * @return array<string, int|bool>
     * @throws \LogicException
     */
    public function metrics(): array
    {
        return $this->pool->metrics();
    }

    /**
     * Send a same-origin H1 request and return its independently cancellable owner.
     * @param callable(int,\Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Throwable):void $completion
     * @throws \LogicException
     * @throws \Throwable
     */
    public function send(
        ClientRequest $request,
        callable $onHeaders,
        callable $onBody,
        callable $completion,
    ): OutboundHttpHandle {
        if ($this->closed) {
            throw new LogicException('H1 session has been closed.');
        }
        $this->verifyRequest($request);
        $source = $request->cancellation === null
            ? new CancellationSource($request->deadline)
            : CancellationSource::linked($request->cancellation, $request->deadline);
        $handle = new OutboundHttpHandle($source);
        $owned = $request->withCancellation($source->token());
        $admitted = false;
        $pendingId = null;

        try {
            $pendingId = $this->pool->acquire(
                $this->key,
                function (int $lease, ?Connection $connection, ?Throwable $error) use (
                    $owned,
                    $handle,
                    $onHeaders,
                    $onBody,
                    $completion,
                    &$admitted,
                ): void {
                    $admitted = true;
                    $cancelWait = $this->admissionWaits[$lease] ?? null;
                    unset($this->admissionWaits[$lease]);
                    $cancelWait?->close();
                    if ($handle->settled()) {
                        $this->pool->release($lease, $connection);

                        return;
                    }
                    $this->startLease(
                        $lease,
                        $connection,
                        $error,
                        $owned,
                        $handle,
                        $onHeaders,
                        $onBody,
                        $completion,
                    );
                },
            );
            if (!$admitted) {
                $cancelWait = $this->admissionWaits[$pendingId] = new CancellationWait(
                    $this->loop,
                    $source->token(),
                    function () use ($pendingId): void {
                        $this->pool->cancel($pendingId);
                    },
                );
                $cancelWait->start();
            }
        } catch (Throwable $error) {
            if (!$admitted && $pendingId !== null) {
                $handle->complete();
                $this->pool->cancel($pendingId);
            } else {
                $handle->cancel();
                $handle->complete();
            }

            throw $error;
        }

        return $handle;
    }

    /**
     * @return array{scheme: string, host: string, port: int}
     * @throws \InvalidArgumentException
     */
    private static function parseOrigin(string $origin): array
    {
        $parts = parse_url($origin);
        $originHost = is_array($parts) ? ($parts['host'] ?? null) : null;
        $originScheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;

        if (!is_array($parts) || !is_string($originHost) || !is_string($originScheme)
            || !in_array(strtolower($originScheme), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
            || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new InvalidArgumentException('H1 session requires an absolute credential-free HTTP origin.');
        }
        $scheme = strtolower($originScheme);

        return [
            'scheme' => $scheme,
            'host' => strtolower($originHost),
            'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
        ];
    }

    /**
     * @param callable(int,\Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Throwable):void $completion
     */
    private function startLease(
        int $lease,
        ?Connection $connection,
        ?Throwable $error,
        ClientRequest $owned,
        OutboundHttpHandle $handle,
        callable $onHeaders,
        callable $onBody,
        callable $completion,
    ): void {
        $this->inFlight[$lease] = $handle;
        $finish = function (?Connection $idle, ?Throwable $failure) use (
            $lease,
            $handle,
            $completion,
        ): void {
            if ($handle->settled()) {
                $idle?->abort();

                return;
            }

            unset($this->inFlight[$lease]);
            $handle->complete();

            try {
                $this->pool->release($lease, $idle);
            } finally {
                $completion($failure);
            }
        };

        $failure = $owned->cancellation?->isCancelled()
            ? new CancelledException($owned->cancellation->reason() ?? CancellationReason::HOST_CANCELLED)
            : $error;
        if ($failure !== null) {
            $connection?->abort();
            $finish(null, $failure);

            return;
        }

        try {
            if ($connection !== null) {
                new Http1ConnectedExchange(
                    $this->loop,
                    $connection,
                    $owned,
                    $onHeaders,
                    $onBody,
                    $finish,
                )->start();

                return;
            }

            Http1OutboundClient::connect(
                $this->loop,
                $this->dialer,
                $owned,
                $onHeaders,
                $onBody,
                $finish,
                new DialOptions(
                    $this->options->connectTimeoutSeconds,
                    $owned->deadline,
                    $owned->cancellation,
                    $this->options->connectionLimits,
                    $this->options->tcpNoDelay,
                    $this->options->tls,
                    $this->options->addressPolicy,
                ),
            );
        } catch (Throwable $failure) {
            $connection?->abort();
            $finish(null, $failure);
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function verifyRequest(ClientRequest $request): void
    {
        $parts = parse_url($request->uriForSend());
        if (!is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== $this->scheme
            || strtolower($parts['host'] ?? '') !== $this->host
            || ($parts['port'] ?? ($this->scheme === 'https' ? 443 : 80)) !== $this->port
            || $request->protocol->preferred !== ProtocolVersion::HTTP_1_1
            || $request->protocol->allowedVersions !== [ProtocolVersion::HTTP_1_1]) {
            throw new InvalidArgumentException('Pooled H1 request must preserve exact origin and strict H1 protocol policy.');
        }
    }
}
