<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Executor;

use Closure;
use Infocyph\Runwire\CancellationSubscription;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Executor\Internal\ExecutorIpcTrait;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Tracing\TraceScope;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use SplQueue;
use Throwable;

/**
 * Bounded nonblocking IPC executor for DNS and filesystem operations.
 *
 * PHP subprocesses perform blocking calls; the owning event loop only handles
 * nonblocking pipe readiness. No blocking fallback or arbitrary code execution.
 */
final class ProcessExecutor
{
    use ExecutorIpcTrait;

    private const int IO_CHUNK_BYTES = 8192;

    private const int MAX_PACKET_BYTES = 1_600_000;

    private const int MAX_RETAINED_PACKET_BYTES = 16_777_216;

    /** Per-executor authorization key for its private subprocess pipes. */
    private readonly string $ipcKey;

    private readonly int $ownerPid;

    /** @var SplQueue<int> */
    private readonly SplQueue $pending;

    private readonly string $phpBinary;

    private int $cancelled = 0;

    private bool $closed = false;

    private int $completed = 0;

    /** @var list<Closure> */
    private array $drainCallbacks = [];

    private int $failed = 0;

    /** @var array<int, true> */
    private array $fileSessions = [];

    /** @var array<int, array{packet:string, operation:string, callback:Closure, worker:?int, timer:?int, subscription:?CancellationSubscription, deadline:?RequestDeadline, affinity:?int}> */
    private array $jobs = [];

    private int $nextJobId = 1;

    private int $nextWorkerId = 1;

    private int $peakPending = 0;

    private bool $pumpScheduled = false;

    private int $retainedPacketBytes = 0;

    private int $submitted = 0;

    /** @var array<int, array{process:resource, input:resource, output:resource, readWatcher:int, writeWatcher:?int, outputBuffer:string, inputBuffer:string, inputOffset:int, job:?int}> */
    private array $workers = [];

    /**
     * Create an executor with bounded workers and pending jobs.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly int $maxWorkers = 2,
        private readonly int $maxQueue = 64,
        ?string $phpBinary = null,
        private readonly ?TraceScope $traceScope = null,
    ) {
        if ($maxWorkers < 1 || $maxWorkers > 64 || $maxQueue < 0 || $maxQueue > 10_000) {
            throw new InvalidArgumentException('Executor worker/queue limits are invalid.');
        }
        $this->phpBinary = $phpBinary ?? PHP_BINARY;
        if ($this->phpBinary === '' || !is_file($this->phpBinary) || !is_executable($this->phpBinary)
            || DIRECTORY_SEPARATOR === '\\' || !function_exists('proc_open')
            || !function_exists('proc_terminate') || !function_exists('proc_close')) {
            throw new RuntimeException('A usable PHP CLI binary and nonblocking process pipes are required for the executor.');
        }
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Unable to establish executor process ownership.');
        }
        $this->ownerPid = $pid;

        try {
            $this->ipcKey = bin2hex(random_bytes(32));
        } catch (\Random\RandomException $error) {
            throw new RuntimeException('Cannot generate a private executor IPC authorization key.', 0, $error);
        }
        $this->pending = new SplQueue();
    }

    /**
     * Cancel queued or active work and complete the callback exactly once.
     * @throws \LogicException
     * @throws \Throwable
     */
    public function cancel(
        int $id,
        CancellationReason $reason = CancellationReason::HOST_CANCELLED,
    ): bool {
        $this->assertProcessOwner();
        $job = $this->jobs[$id] ?? null;
        if ($job === null) {
            return false;
        }

        $error = new CancelledException($reason);
        if ($job['worker'] !== null) {
            $this->retire($job['worker'], $error);
        } else {
            $this->settle($id, null, $error);
        }

        return true;
    }

    /**
     * Stop all work, release watchers/pipes/processes and reject outstanding jobs.
     * @throws \Throwable
     */
    public function close(): void
    {
        $this->assertProcessOwner();
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $failure = null;
        foreach (array_keys($this->workers) as $workerId) {
            try {
                $this->retire($workerId, new CancelledException(CancellationReason::WORKER_SHUTDOWN));
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        foreach (array_keys($this->jobs) as $id) {
            try {
                $this->settle($id, null, new CancelledException(CancellationReason::WORKER_SHUTDOWN));
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }

        try {
            $this->notifyDrained();
        } catch (Throwable $error) {
            $failure ??= $error;
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @return array{submitted:int, completed:int, failed:int, cancelled:int, active:int, queued:int, workers:int, peakQueued:int} */
    public function diagnostics(): array
    {
        $active = 0;
        foreach ($this->workers as $worker) {
            $active += (int) ($worker['job'] !== null);
        }

        return [
            'submitted' => $this->submitted,
            'completed' => $this->completed,
            'failed' => $this->failed,
            'cancelled' => $this->cancelled,
            'active' => $active,
            'queued' => count($this->jobs) - $active,
            'workers' => count($this->workers),
            'peakQueued' => $this->peakPending,
        ];
    }

    /**
     * @param callable():void $callback
     * @throws \LogicException
     */
    public function onDrained(callable $callback): void
    {
        $this->assertProcessOwner();
        $this->drainCallbacks[] = Closure::fromCallable($callback);
        $this->notifyDrained();
    }

    /**
     * @param array<string,mixed> $arguments
     * @param callable(mixed, ?Throwable):void $completion
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     * @throws \Throwable
     */
    public function submit(
        string $operation,
        array $arguments,
        callable $completion,
        ?CancellationToken $token = null,
        ?RequestDeadline $deadline = null,
    ): int {
        if (!in_array($operation, ['dns', 'read', 'write', 'stat', 'rename', 'unlink', 'copy', 'replace', 'sleep'], true)) {
            throw new InvalidArgumentException('Unsupported executor operation.');
        }

        return $this->admit($operation, $arguments, $completion, $token, $deadline, null);
    }

    /**
     * Reserve one worker for a single persistent file session.
     * @internal
     * @param array<string,mixed> $arguments
     * @param callable(mixed, ?Throwable):void $completion
     * @throws \Throwable
     */
    public function openFileSession(array $arguments, callable $completion, ?CancellationToken $token = null, ?RequestDeadline $deadline = null): int
    {
        $this->assertProcessOwner();
        $opening = count(array_filter($this->jobs, static fn(array $job): bool => $job['operation'] === 'file_open'));
        if (count($this->fileSessions) + $opening >= $this->maxWorkers) {
            throw new OverflowException('Executor file session capacity exhausted.');
        }

        return $this->admit('file_open', $arguments, $completion, $token, $deadline, null);
    }

    /**
     * Submit one operation to the session's exclusive worker generation.
     * @internal
     * @param array<string,mixed> $arguments
     * @param callable(mixed, ?Throwable):void $completion
     * @throws \Throwable
     */
    public function submitFileSession(int $workerId, string $operation, array $arguments, callable $completion, ?CancellationToken $token = null, ?RequestDeadline $deadline = null): int
    {
        $this->assertProcessOwner();
        if (!isset($this->fileSessions[$workerId])) {
            throw new LogicException('Executor file session is closed.');
        }
        if (!in_array($operation, ['file_read', 'file_write', 'file_stat', 'file_flush', 'file_sync'], true)) {
            throw new InvalidArgumentException('Unsupported file session operation.');
        }
        if ($this->workers[$workerId]['job'] !== null || array_any($this->jobs, static fn(array $job): bool => $job['affinity'] === $workerId)) {
            throw new LogicException('Only one pending operation is permitted per file session.');
        }

        return $this->admit($operation, $arguments, $completion, $token, $deadline, $workerId);
    }

    /**
     * Release the reserved worker and any outstanding session operation.
     * @internal
     * @throws \Throwable
     */
    public function releaseFileSession(int $workerId): void
    {
        $this->assertProcessOwner();
        if (isset($this->fileSessions[$workerId])) {
            $this->retire($workerId, new CancelledException(CancellationReason::HOST_CANCELLED));
        }
    }

    /**
     * @param array<string,mixed> $arguments
     * @param callable(mixed, ?Throwable):void $completion
     * @throws \Throwable
     */
    private function admit(
        string $operation,
        array $arguments,
        callable $completion,
        ?CancellationToken $token,
        ?RequestDeadline $deadline,
        ?int $affinity,
    ): int {
        $this->assertProcessOwner();
        if ($this->closed) {
            throw new LogicException('Executor is closed.');
        }
        if (count($this->jobs) >= $this->maxWorkers + $this->maxQueue) {
            throw new OverflowException('Executor capacity exhausted.');
        }
        if ($this->nextJobId === PHP_INT_MAX) {
            throw new OverflowException('Executor job identifiers exhausted.');
        }

        $id = $this->nextJobId;

        try {
            $payload = json_encode(
                ['id' => $id, 'op' => $operation, 'args' => $arguments],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            );
        } catch (\JsonException $error) {
            throw new InvalidArgumentException('Executor arguments cannot be encoded without data loss.', 0, $error);
        }
        $packet = hash_hmac('sha256', $payload, $this->ipcKey) . ':' . $payload . "\n";
        $packetBytes = strlen($packet);
        if ($packetBytes > self::MAX_PACKET_BYTES) {
            throw new InvalidArgumentException('Executor payload exceeds its bounded IPC limit.');
        }
        if ($packetBytes > self::MAX_RETAINED_PACKET_BYTES - $this->retainedPacketBytes) {
            throw new OverflowException('Executor retained packet capacity exhausted.');
        }

        ++$this->nextJobId;
        $this->jobs[$id] = [
            'packet' => $packet,
            'operation' => $operation,
            'callback' => $this->traceScope?->wrap($completion) ?? Closure::fromCallable($completion),
            'worker' => null,
            'timer' => null,
            'subscription' => null,
            'deadline' => null,
            'affinity' => $affinity,
        ];
        $this->retainedPacketBytes += $packetBytes;
        $this->pending->enqueue($id);
        ++$this->submitted;
        $queued = $this->queuedCount();

        try {
            $this->attachCancellation($id, $token);
            $this->attachDeadline($id, $deadline, $token);
            $this->schedulePump();
        } catch (Throwable $error) {
            $this->rollbackAdmission($id);

            throw $error;
        }
        $this->peakPending = max($this->peakPending, $queued);

        return $id;
    }

    /**
     * @throws \LogicException
     */
    private function assertProcessOwner(): void
    {
        if (getmypid() !== $this->ownerPid) {
            throw new LogicException('Process executors cannot be used or closed by a forked child; create an executor after forking.');
        }
    }

    /**
     * @throws \LogicException
     * @throws \OverflowException
     */
    private function attachCancellation(int $id, ?CancellationToken $token): void
    {
        if ($token === null) {
            return;
        }
        $subscription = $token->onCancel(function (CancellationToken $cancelled) use ($id): void {
            $this->cancel($id, $cancelled->reason() ?? CancellationReason::HOST_CANCELLED);
        });
        if (array_key_exists($id, $this->jobs)) {
            $this->jobs[$id]['subscription'] = $subscription;
        } else {
            $subscription->unsubscribe();
        }
    }

    private function attachDeadline(int $id, ?RequestDeadline $deadline, ?CancellationToken $token): void
    {
        if (!array_key_exists($id, $this->jobs)) {
            return;
        }
        $inherited = $token?->deadline();
        $inheritedNs = $inherited?->monotonicNanoseconds;
        $deadlineNs = $deadline?->monotonicNanoseconds;
        if ($inheritedNs !== null && ($deadlineNs === null || $inheritedNs < $deadlineNs)) {
            $deadline = $inherited;
        }
        $this->jobs[$id]['deadline'] = $deadline;
        $remaining = $deadline?->remainingSeconds();
        if ($remaining !== null) {
            $this->jobs[$id]['timer'] = $this->loop->delay($remaining, function () use ($id): void {
                $this->expire($id);
            });
        }
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function availableWorker(?int $affinity): ?int
    {
        if ($affinity !== null) {
            return isset($this->fileSessions[$affinity]) && $this->workers[$affinity]['job'] === null ? $affinity : null;
        }
        $available = array_find_key($this->workers, fn(array $worker, int $id): bool => $worker['job'] === null && !isset($this->fileSessions[$id]));
        if ($available !== null) {
            return $available;
        }
        if (count($this->workers) >= $this->maxWorkers) {
            return null;
        }

        return $this->startWorker();
    }

    /**
     * Canceled queued jobs can leave stale IDs in the FIFO while its one
     * worker is busy. Compact only at a bounded threshold, preserving
     * submission order of active jobs without an unbounded tombstone list.
     */
    private function compactPendingQueue(): void
    {
        $capacity = $this->maxWorkers + $this->maxQueue;
        if ($this->jobs !== [] && $this->pending->count() <= $capacity * 2 + 32) {
            return;
        }

        $active = [];
        while (!$this->pending->isEmpty()) {
            $id = $this->pending->dequeue();
            if (isset($this->jobs[$id]) && $this->jobs[$id]['worker'] === null) {
                $active[] = $id;
            }
        }
        foreach ($active as $id) {
            $this->pending->enqueue($id);
        }
    }

    /**
     * @throws \Throwable
     */
    private function expire(int $id): void
    {
        if (!array_key_exists($id, $this->jobs)) {
            return;
        }
        $error = new CancelledException(CancellationReason::DEADLINE_EXCEEDED);
        $worker = $this->jobs[$id]['worker'];
        if ($worker !== null) {
            $this->retire($worker, $error);
        } else {
            $this->settle($id, null, $error);
        }
    }

    private function nextQueuedJob(): ?int
    {
        while (!$this->pending->isEmpty()) {
            $id = $this->pending->dequeue();
            if (array_key_exists($id, $this->jobs) && $this->jobs[$id]['worker'] === null) {
                return $id;
            }
        }

        return null;
    }

    private function notifyDrained(): void
    {
        if ($this->jobs !== [] || $this->drainCallbacks === []) {
            return;
        }
        $callbacks = $this->drainCallbacks;
        $this->drainCallbacks = [];
        foreach ($callbacks as $callback) {
            $this->loop->defer(static function () use ($callback): void {
                $callback();
            });
        }
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    private function pump(): void
    {
        if ($this->closed) {
            return;
        }
        for ($remaining = $this->pending->count(); $remaining > 0 && ($jobId = $this->nextQueuedJob()) !== null; --$remaining) {
            if ($this->jobs[$jobId]['deadline']?->expired()) {
                $this->expire($jobId);

                continue;
            }

            try {
                $available = $this->availableWorker($this->jobs[$jobId]['affinity']);
            } catch (Throwable $error) {
                $this->settle($jobId, null, $error);

                return;
            }
            if ($available === null) {
                // Scan a bounded FIFO pass so reserved work can proceed even
                // when unrelated jobs are waiting for an unreserved worker.
                $this->pending->enqueue($jobId);

                continue;
            }

            if (!$this->assignWorker($available, $jobId)) {
                return;
            }
        }
    }

    private function queuedCount(): int
    {
        $active = 0;
        foreach ($this->workers as $worker) {
            $active += (int) ($worker['job'] !== null);
        }

        return count($this->jobs) - $active;
    }

    private function rollbackAdmission(int $id): void
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null) {
            return;
        }
        unset($this->jobs[$id]);
        $this->retainedPacketBytes -= strlen($job['packet']);
        --$this->submitted;
        $job['subscription']?->unsubscribe();
        $this->compactPendingQueue();
        if ($job['timer'] !== null) {
            $this->loop->cancel($job['timer']);
        }
    }

    /**
     * @throws \Throwable
     */
    private function schedulePump(): void
    {
        if ($this->closed || $this->pumpScheduled || $this->jobs === []) {
            return;
        }
        $this->pumpScheduled = true;

        try {
            $this->loop->defer(function (): void {
                $this->pumpScheduled = false;
                $this->pump();
            });
        } catch (Throwable $error) {
            $this->pumpScheduled = false;

            throw $error;
        }
    }

    private function settle(int $id, mixed $value, ?Throwable $error): void
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null) {
            return;
        }
        unset($this->jobs[$id]);
        $this->retainedPacketBytes -= strlen($job['packet']);
        if ($job['worker'] === null) {
            $this->compactPendingQueue();
        }
        $job['subscription']?->unsubscribe();
        if ($job['timer'] !== null) {
            $this->loop->cancel($job['timer']);
        }
        if ($error instanceof CancelledException) {
            ++$this->cancelled;
        } elseif ($error !== null) {
            ++$this->failed;
        } else {
            ++$this->completed;
        }

        try {
            ($job['callback'])($value, $error);
        } finally {
            $this->notifyDrained();
            $this->schedulePump();
        }
    }
}
