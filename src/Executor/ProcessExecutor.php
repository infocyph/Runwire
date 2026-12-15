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

    private bool $asynchronousClose = false;

    private int $cancelled = 0;

    private bool $closed = false;

    private bool $closing = false;

    private int $completed = 0;

    /** @var list<Closure> */
    private array $drainCallbacks = [];

    private int $failed = 0;

    /** @var array<int, int> Worker generation to unique open-job session identifier; zero means closing. */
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
     * Validate an idle live session without submitting work.
     * @internal
     * @throws \LogicException
     */
    public function assertFileSessionAvailable(int $workerId): void
    {
        $this->requireIdleFileSession($workerId);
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
        if ($this->closing || ($this->closed && !$this->asynchronousClose && !$this->hasPendingRetirement())) {
            return;
        }
        $this->asynchronousClose = false;
        $this->finishClose($this->beginClose());
    }

    /**
     * Stop admissions and cancel work immediately; reap on the owning loop.
     * Use onDrained() for confirmation or close() if the loop must be abandoned.
     * @throws \Throwable
     */
    public function closeAsync(): void
    {
        $this->assertProcessOwner();
        if ($this->closed) {
            return;
        }
        $this->asynchronousClose = true;
        $this->finishClose($this->beginClose());
    }

    /** @return array{submitted:int, completed:int, failed:int, cancelled:int, active:int, queued:int, workers:int, peakQueued:int} */
    public function diagnostics(): array
    {
        $active = $this->activeCount();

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
        if (count(array_filter($this->fileSessions)) + $opening >= $this->maxWorkers) {
            throw new OverflowException('Executor file session capacity exhausted.');
        }

        return $this->admit('file_open', $arguments, $completion, $token, $deadline, null);
    }

    /**
     * Release the reserved worker and any outstanding session operation.
     * @internal
     * @throws \Throwable
     */
    public function releaseFileSession(int $workerId): void
    {
        $this->assertProcessOwner();
        if ($workerId < 1) {
            return;
        }
        $worker = array_search($workerId, $this->fileSessions, true);
        if ($worker !== false) {
            $this->closeFileSession($worker);
        }
    }

    /**
     * Observe executor resource occupancy, including workers awaiting confirmed retirement.
     * @return array{workers:int,retiring:int,workerLimit:int,jobs:int,jobLimit:int,retainedPacketBytes:int,packetLimitBytes:int,responseBufferBytes:int,responseBufferLimitBytes:int}
     * @throws \LogicException
     */
    public function resourceSnapshot(): array
    {
        $this->assertProcessOwner();
        $responseBytes = 0;
        foreach ($this->workers as $worker) {
            $responseBytes += strlen($worker['outputBuffer']);
        }

        return [
            'workers' => count($this->workers),
            'retiring' => count($this->retiringProcesses),
            'workerLimit' => $this->maxWorkers,
            'jobs' => count($this->jobs),
            'jobLimit' => $this->maxWorkers + $this->maxQueue,
            'retainedPacketBytes' => $this->retainedPacketBytes,
            'packetLimitBytes' => self::MAX_RETAINED_PACKET_BYTES,
            'responseBufferBytes' => $responseBytes,
            'responseBufferLimitBytes' => $this->maxWorkers * self::MAX_PACKET_BYTES,
        ];
    }

    /**
     * Whether explicit shutdown still owns workers, jobs or rejected cleanup handles.
     * @internal
     */
    public function retirementPending(): bool
    {
        return $this->workers !== [] || $this->jobs !== [] || $this->hasPendingRetirement();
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
        if (!in_array($operation, ['dns', 'read', 'write', 'stat', 'rename', 'unlink', 'copy', 'replace', 'recover_replace', 'sleep'], true)) {
            throw new InvalidArgumentException('Unsupported executor operation.');
        }

        return $this->admit($operation, $arguments, $completion, $token, $deadline, null);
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
        $worker = $this->requireIdleFileSession($workerId);
        if (!in_array($operation, ['file_read', 'file_write', 'file_stat', 'file_flush', 'file_sync'], true)) {
            throw new InvalidArgumentException('Unsupported file session operation.');
        }

        return $this->admit($operation, $arguments, $completion, $token, $deadline, $worker);
    }

    /** Count occupied workers from the single authoritative worker registry. */
    private function activeCount(): int
    {
        $active = 0;
        foreach ($this->workers as $worker) {
            $active += (int) ($worker['job'] !== null);
        }

        return $active;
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
        if ($this->closed || $this->retirementFailure() !== null) {
            throw new LogicException('Executor is closed or has unresolved retirement failure.');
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

    /** Stop topology admission once and settle every job despite callback failures. */
    private function beginClose(): ?Throwable
    {
        if ($this->closed) {
            return null;
        }
        $this->closed = true;
        $this->closing = true;
        $failure = null;

        try {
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
        } finally {
            $this->closing = false;
        }

        return $failure;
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
        $this->cancel($id, CancellationReason::DEADLINE_EXCEEDED);
    }

    /**
     * Complete the shared shutdown transaction while preserving its first failure.
     * @throws \Throwable
     */
    private function finishClose(?Throwable $failure): void
    {
        try {
            if (!$this->asynchronousClose) {
                $this->reapRetiredSynchronously();
            }
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        try {
            $this->retryRetiringHandles();
            $this->notifyDrained();
        } catch (Throwable $error) {
            $failure ??= $error;
        }

        if ($failure !== null) {
            throw $failure;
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
        if ($this->jobs !== [] || $this->hasPendingRetirement() || $this->drainCallbacks === []) {
            return;
        }
        $callbacks = $this->drainCallbacks;
        $this->drainCallbacks = [];
        foreach ($callbacks as $callback) {
            $this->loop->defer(function () use ($callback): void {
                if ($this->jobs !== [] || $this->hasPendingRetirement()) {
                    $this->drainCallbacks[] = $callback;

                    return;
                }
                $callback();
            });
        }
    }

    private function queuedCount(): int
    {
        return count($this->jobs) - $this->activeCount();
    }

    /** @throws \LogicException */
    private function requireIdleFileSession(int $workerId): int
    {
        $this->assertProcessOwner();
        $worker = $workerId > 0 ? array_search($workerId, $this->fileSessions, true) : false;
        if ($worker === false || $this->closed || $this->retirementFailure() !== null) {
            throw new LogicException('Executor file session is closed or unavailable.');
        }
        if ($this->sessionBusy($worker)) {
            throw new LogicException('Only one pending operation is permitted per file session.');
        }

        return $worker;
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
            $this->cancelRetiringHandle($job['timer']);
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
        $timerFailure = $job['timer'] === null ? null : $this->cancelRetiringHandle($job['timer']);
        $error ??= $timerFailure;
        if ($error instanceof CancelledException) {
            ++$this->cancelled;
        } elseif ($error !== null) {
            ++$this->failed;
        } else {
            ++$this->completed;
        }

        try {
            ($job['callback'])($error === null ? $value : null, $error);
        } finally {
            $this->notifyDrained();
            $this->schedulePump();
        }
    }
}
