<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\Connection;
use Infocyph\Runwire\Network\Enum\CloseReason;
use Infocyph\Runwire\Network\Enum\ConnectionState;
use Infocyph\Runwire\RequestDeadline;
use Throwable;
use WeakReference;

/** @internal Binds the established stream lifetime to one cancellation owner. */
final class ConnectionScopeOwnership
{
    private ?int $deadlineTimer = null;

    private bool $disposed = false;

    private ?CancellationSubscription $subscription = null;

    private function __construct(
        private readonly LoopInterface $loop,
        private readonly CancellationToken $token,
    ) {}

    /**
     * Attach exactly one token and the earliest inherited or explicit deadline.
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public static function attach(
        Connection $connection,
        LoopInterface $loop,
        CancellationToken $token,
        ?RequestDeadline $deadline,
    ): self {
        $binding = new self($loop, $token);
        $weak = WeakReference::create($connection);
        $subscription = $token->onCancel(static function () use ($weak): void {
            $active = $weak->get();
            if ($active instanceof Connection) {
                $active->abort(CloseReason::LOCAL_ABORT);
            }
        });
        if ($connection->state() === ConnectionState::CLOSED) {
            // An already-cancelled token can close the connection synchronously
            // before bindOwner assigns its returned scope binding.
            $subscription->unsubscribe();
            $binding->dispose();

            return $binding;
        }
        $binding->subscription = $subscription;

        $limit = self::earliest($token->deadline(), $deadline);
        $remaining = $limit->remainingSeconds();
        if ($remaining === null) {
            return $binding;
        }
        if ($remaining <= 0) {
            try {
                $connection->abort(CloseReason::LIFETIME_TIMEOUT);
            } finally {
                $binding->dispose();
            }

            return $binding;
        }

        try {
            $binding->deadlineTimer = $loop->delay($remaining, static function () use ($weak): void {
                $active = $weak->get();
                if ($active instanceof Connection) {
                    $active->abort(CloseReason::LIFETIME_TIMEOUT);
                }
            });
        } catch (Throwable $error) {
            $binding->dispose();

            throw $error;
        }

        return $binding;
    }

    /** Release the owner observer and deadline handle on all close paths. */
    public function dispose(): void
    {
        if ($this->disposed && $this->deadlineTimer === null) {
            return;
        }

        $this->disposed = true;
        $this->subscription?->unsubscribe();
        $this->subscription = null;
        if ($this->deadlineTimer !== null) {
            $this->loop->cancel($this->deadlineTimer);
            $this->deadlineTimer = null;
        }
    }

    /** True while this live attachment belongs to the supplied cancellation token. */
    public function matches(CancellationToken $token): bool
    {
        return !$this->disposed && $this->token === $token;
    }

    private static function earliest(RequestDeadline $inherited, ?RequestDeadline $requested): RequestDeadline
    {
        if ($requested === null || $requested->monotonicNanoseconds === null) {
            return $inherited;
        }
        $inheritedNs = $inherited->monotonicNanoseconds;
        if ($inheritedNs === null) {
            return $requested;
        }

        return $requested->monotonicNanoseconds < $inheritedNs ? $requested : $inherited;
    }
}
