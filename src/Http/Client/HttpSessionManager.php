<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\Http\Client\Internal\HttpPoolCapacity;
use Infocyph\Runwire\Http\Client\Internal\HttpPoolPartition;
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
 * Owns explicitly provisioned origin/tenant/protocol partitions with fixed
 * reservations or dynamic physical admission. No implicit trust inheritance.
 */
final class HttpSessionManager
{
    private readonly HttpPoolCapacity $capacity;

    private readonly int $ownerPid;

    private bool $closed = false;

    /** @var array<string,PooledHttp1Session|PooledHttp2Session> */
    private array $routes = [];

    /**
     * Bound all retained partitions, including their idle and pending-dial slots.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly HappyEyeballsDialer $dialer,
        private readonly int $maxConnections = 128,
        int $maxPerTenant = 32,
        int $maxPerOrigin = 32,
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
        $this->capacity = new HttpPoolCapacity($maxConnections, $maxPerTenant, $maxPerOrigin);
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
            'reserved_connections' => $this->capacity->used(),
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
        $this->assertRouteAvailable($key);
        if ($maxConnections < 1 || $maxConnections > 64) {
            throw new InvalidArgumentException('HTTP partition connection limit must be between 1 and 64.');
        }
        $reservation = $protocol === ProtocolVersion::HTTP_1_1 ? $maxConnections + min($maxConnections, 16) : $maxConnections;
        $route = $protocol === ProtocolVersion::HTTP_1_1
            ? PooledHttp1Session::withoutMetrics($this->loop, $this->dialer, $origin, $tenant, $options, $tlsPolicyIdentity, $maxConnections)
            : new PooledHttp2Session($this->loop, $this->dialer, $origin, $tenant, $tlsPolicyIdentity ?? '', $options, $maxConnections);
        $this->capacity->reserveFixed('tenant:' . $tenant, $authority, $reservation);
        $this->routes[$key] = $route;
    }

    /**
     * Register a trust route using shared physical capacity and an exact protocol offer.
     * Plaintext requires explicit strict H1 opt-in and no TLS revision.
     * @throws \Throwable
     */
    public function registerDynamic(
        string $tenant,
        string $origin,
        ClientProtocolPolicy $protocol,
        int $maxConnections = 4,
        ?DialOptions $options = null,
        ?string $tlsPolicyIdentity = null,
    ): void {
        $this->assertOpen();
        $authority = self::originIdentity($origin);
        $key = self::policyIdentity($tenant, $authority, $protocol);
        $this->assertRouteAvailable($key);
        $partition = new HttpPoolPartition($key, 'tenant:' . $tenant, $authority);
        $route = new PooledHttp2Session(
            $this->loop,
            $this->dialer,
            $origin,
            $tenant,
            $tlsPolicyIdentity ?? '',
            $options,
            $maxConnections,
            negotiation: $protocol,
            capacity: $this->capacity,
            partition: $partition,
        );
        $this->capacity->register($partition);
        $this->routes[$key] = $route;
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
        $route = $this->routes[self::policyIdentity($tenant, $authority, $protocol)] ?? null;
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

    /** Verify that a coroutine pull owner uses this manager's reactor. */
    public function usesLoop(LoopInterface $loop): bool
    {
        return $loop === $this->loop;
    }

    /** @throws \InvalidArgumentException */
    private static function originIdentity(string $uri): string
    {
        return serialize(ClientRedirectRetryPolicy::origin($uri));
    }

    /** @throws \InvalidArgumentException */
    private static function policyIdentity(string $tenant, string $authority, ClientProtocolPolicy $policy): string
    {
        $strict = self::routeIdentity($tenant, $authority, $policy->preferred);
        if (!$policy->allowFallback && $policy->allowedVersions === [$policy->preferred]) {
            return $strict;
        }

        return hash('sha3-256', serialize([$strict, $policy->allowedVersions, $policy->allowFallback, $policy->allowPlaintext]));
    }

    /** @throws \InvalidArgumentException */
    private static function routeIdentity(string $tenant, string $authority, ProtocolVersion $protocol): string
    {
        if ($tenant === '' || strlen($tenant) > 256 || str_contains($tenant, "\0") || preg_match('//u', $tenant) !== 1) {
            throw new InvalidArgumentException('HTTP session tenant identity is invalid.');
        }

        return hash('sha3-256', serialize([$tenant, $authority, $protocol->value]));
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

    /**
     * @throws \LogicException
     * @throws \OverflowException
     */
    private function assertRouteAvailable(string $key): void
    {
        if (isset($this->routes[$key])) {
            throw new LogicException('HTTP session partition is already registered.');
        }
        if (count($this->routes) >= 1024) {
            throw new OverflowException('HTTP session partition count exceeded.');
        }
    }
}
