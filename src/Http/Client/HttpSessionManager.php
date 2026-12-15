<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\Network\HappyEyeballsDialer;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Throwable;

/**
 * Owns explicitly provisioned origin/tenant/protocol partitions over the
 * existing H1 and H2 pools. No implicit trust inheritance or fallback dial.
 */
final class HttpSessionManager
{
    private readonly int $ownerPid;

    private bool $closed = false;

    /** @var array<string,int> */
    private array $originReservations = [];

    /** @var array<string,PooledHttp1Session|PooledHttp2Session> */
    private array $routes = [];

    /** @var array<string,int> */
    private array $tenantReservations = [];

    private int $totalReservations = 0;

    /**
     * Bound all retained partitions, including their idle and pending-dial slots.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly HappyEyeballsDialer $dialer,
        private readonly int $maxConnections = 128,
        private readonly int $maxPerTenant = 32,
        private readonly int $maxPerOrigin = 32,
    ) {
        if ($maxConnections < 1 || $maxConnections > 1024
            || $maxPerTenant < 1 || $maxPerTenant > $maxConnections
            || $maxPerOrigin < 1 || $maxPerOrigin > $maxConnections) {
            throw new InvalidArgumentException('HTTP session reservation limits are invalid.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Unable to establish HTTP session manager process ownership.');
        }
        $this->ownerPid = $pid;
    }

    /**
     * Retire every partition even when one cleanup fails. A closed owner
     * cannot admit more requests; repeat close to retry underlying retirement.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertOwner();
        $this->closed = true;
        $failure = null;
        foreach ($this->routes as $route) {
            $failure = ConnectionCallbackDispatcher::retire($failure, $route->close(...));
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Observe reservation ceilings without exposing tenant or origin labels.
     * @return array{routes:int,reserved_connections:int,max_connections:int,closed:bool}
     * @throws \LogicException
     */
    public function diagnostics(): array
    {
        $this->assertOwner();

        return [
            'routes' => count($this->routes),
            'reserved_connections' => $this->totalReservations,
            'max_connections' => $this->maxConnections,
            'closed' => $this->closed,
        ];
    }

    /**
     * Provision one fixed trust partition. H1 reserves active plus idle
     * capacity; H2 reserves physical slots including connecting/retiring.
     * Rotate the entire manager when trust, routing or tenant policy changes.
     * @throws \Throwable
     */
    public function register(
        string $tenant,
        string $origin,
        ProtocolVersion $protocol,
        int $maxConnections = 4,
        ?DialOptions $options = null,
        ?string $tlsPolicyIdentity = null,
    ): void {
        $this->assertOpen();
        $authority = self::originIdentity($origin);
        $key = self::routeIdentity($tenant, $authority, $protocol);
        if (isset($this->routes[$key])) {
            throw new LogicException('HTTP session partition is already registered.');
        }
        if ($maxConnections < 1 || $maxConnections > 64) {
            throw new InvalidArgumentException('HTTP partition connection limit must be between 1 and 64.');
        }
        $reservation = $protocol === ProtocolVersion::HTTP_1_1 ? $maxConnections + min($maxConnections, 16) : $maxConnections;
        $this->assertCapacity($tenant, $authority, $reservation);
        $route = $protocol === ProtocolVersion::HTTP_1_1
            ? new PooledHttp1Session($this->loop, $this->dialer, $origin, $tenant, $options, $tlsPolicyIdentity, $maxConnections, enableMetrics: false)
            : new PooledHttp2Session($this->loop, $this->dialer, $origin, $tenant, $tlsPolicyIdentity ?? '', $options, $maxConnections);
        $this->routes[$key] = $route;
        $this->originReservations[$authority] = ($this->originReservations[$authority] ?? 0) + $reservation;
        $this->tenantReservations['tenant:' . $tenant] = ($this->tenantReservations['tenant:' . $tenant] ?? 0) + $reservation;
        $this->totalReservations += $reservation;
    }

    /**
     * Route each authorized request to its exact configured trust partition.
     * @param callable(int,\Infocyph\Runwire\Http\Headers):void $onHeaders
     * @param callable(string):void $onBody
     * @param callable(?Throwable):void $completion
     * @throws \Throwable
     */
    public function send(
        string $tenant,
        ClientRequest $request,
        callable $onHeaders,
        callable $onBody,
        callable $completion,
    ): OutboundHttpHandle {
        $this->assertOpen();
        $authority = self::originIdentity($request->uriForSend());
        $protocol = $request->protocol;
        if ($protocol->allowFallback || $protocol->allowedVersions !== [$protocol->preferred]) {
            throw new InvalidArgumentException('Pooled routing requires a strict single HTTP version.');
        }
        $route = $this->routes[self::routeIdentity($tenant, $authority, $protocol->preferred)] ?? null;
        if ($route === null) {
            throw new InvalidArgumentException('No authorized HTTP session partition for this request.');
        }

        return $route->send($request, $onHeaders, $onBody, $completion);
    }

    /** Confirm the policy runner uses the same loop and verified dialer. */
    public function uses(LoopInterface $loop, HappyEyeballsDialer $dialer): bool
    {
        return $loop === $this->loop && $dialer === $this->dialer;
    }

    /** @throws \InvalidArgumentException */
    private static function originIdentity(string $uri): string
    {
        return serialize(ClientRedirectRetryPolicy::origin($uri));
    }

    /** @throws \InvalidArgumentException */
    private static function routeIdentity(string $tenant, string $authority, ProtocolVersion $protocol): string
    {
        if ($tenant === '' || strlen($tenant) > 256 || str_contains($tenant, "\0") || preg_match('//u', $tenant) !== 1) {
            throw new InvalidArgumentException('HTTP session tenant identity is invalid.');
        }

        return hash('sha3-256', serialize([$tenant, $authority, $protocol->value]));
    }

    /** @throws \OverflowException */
    private function assertCapacity(string $tenant, string $authority, int $reservation): void
    {
        if ($reservation > $this->maxConnections - $this->totalReservations
            || $reservation > $this->maxPerTenant - ($this->tenantReservations['tenant:' . $tenant] ?? 0)
            || $reservation > $this->maxPerOrigin - ($this->originReservations[$authority] ?? 0)) {
            throw new OverflowException('HTTP session reservation quota exceeded.');
        }
    }

    /** @throws \LogicException */
    private function assertOpen(): void
    {
        $this->assertOwner();
        if ($this->closed) {
            throw new LogicException('HTTP session manager has closed.');
        }
    }

    /** @throws \LogicException */
    private function assertOwner(): void
    {
        if (getmypid() !== $this->ownerPid) {
            throw new LogicException('HTTP session manager ownership cannot cross a fork.');
        }
    }
}
