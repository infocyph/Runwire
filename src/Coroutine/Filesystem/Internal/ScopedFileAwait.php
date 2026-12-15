<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Filesystem\Internal;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Filesystem\AsyncFileSystem;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Throwable;

/** @internal Shared cancellation and completion owner for scoped filesystem jobs. */
final readonly class ScopedFileAwait
{
    /** Borrow the filesystem executor and its active scope. */
    public function __construct(private AsyncFileSystem $files, private CoroutineScope $scope) {}

    /** @throws \Infocyph\Runwire\Exception\CancelledException */
    public function checkDeadline(?RequestDeadline $deadline): void
    {
        $this->scope->cancellation()->throwIfCancelled();
        if ($deadline?->expired()) {
            throw new CancelledException(CancellationReason::DEADLINE_EXCEEDED);
        }
    }

    /**
     * Await one job; revoke an acquired but undelivered resource on interruption.
     * @param callable(callable(mixed, ?Throwable): void): int $dispatch
     * @param (callable(mixed): void)|null $releaseAbandoned
     * @throws \Throwable
     */
    public function wait(callable $dispatch, ?callable $releaseAbandoned = null): mixed
    {
        $this->scope->cancellation()->throwIfCancelled();
        $deferred = $this->scope->deferred();
        $future = $deferred->future();
        $jobId = $dispatch(static function (mixed $value, ?Throwable $error) use ($deferred): void {
            if ($error !== null) {
                $deferred->reject($error);

                return;
            }
            $deferred->resolve($value);
        });
        $failure = null;

        try {
            return $future->await();
        } catch (Throwable $error) {
            $failure = $error;
            if ($releaseAbandoned !== null && $future->isComplete()) {
                try {
                    $releaseAbandoned($future->result());
                } catch (Throwable) {
                    // Preserve the primary wait failure during resource cleanup.
                }
            }

            throw $error;
        } finally {
            try {
                $this->files->cancel($jobId);
            } catch (Throwable $cleanupFailure) {
                if ($failure === null) {
                    throw $cleanupFailure;
                }
            }
        }
    }
}
