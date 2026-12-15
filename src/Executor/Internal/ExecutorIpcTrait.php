<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Executor\Internal;

use Infocyph\Runwire\Internal\MonotonicTime;
use Infocyph\Runwire\Process\Internal\ProcessTerminator;
use RuntimeException;
use Throwable;

/** @internal Nonblocking subprocess pipe and worker lifecycle mechanics. */
trait ExecutorIpcTrait
{
    private ?int $reapDeadline = null;

    private ?Throwable $reapFailure = null;

    private ?int $reapTimer = null;

    /** @var array<int, Throwable> */
    private array $retiringHandles = [];

    /** @var list<resource> */
    private array $retiringProcesses = [];

    /**
     * Transfer a queued job to its IPC worker and install the write watcher.
     * @throws \LogicException
     * @throws \Throwable
     */
    private function assignWorker(int $workerId, int $jobId): bool
    {
        $job = $this->jobs[$jobId] ?? null;
        $worker = $this->workers[$workerId] ?? null;
        if ($job === null || $worker === null) {
            throw new \LogicException('Executor admission lost its job or worker ownership.');
        }
        $this->jobs[$jobId]['worker'] = $workerId;
        $worker['job'] = $jobId;
        $signature = hash_hmac('sha256', ++$worker['sequence'] . ':' . $job['packet'], $worker['key']);
        $worker['inputBuffer'] = $signature . ':' . $job['packet'] . "\n";
        $this->jobs[$jobId]['packet'] = '';
        $worker['inputOffset'] = 0;
        $worker['outputBuffer'] = '';
        $this->workers[$workerId] = $worker;

        try {
            $this->workers[$workerId]['writeWatcher'] = $this->loop->onWritable(
                $worker['input'],
                function () use ($workerId): void {
                    $this->writeWorker($workerId);
                },
            );
        } catch (Throwable $error) {
            // The worker owns the job before registration; retirement settles both.
            $this->retire($workerId, $error);

            return false;
        }

        return true;
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function availableWorker(?int $affinity): ?int
    {
        $failure = $this->retirementFailure();
        if ($failure !== null) {
            throw $failure;
        }
        if ($affinity !== null) {
            return isset($this->fileSessions[$affinity]) && $this->workers[$affinity]['job'] === null ? $affinity : null;
        }
        $available = array_find_key($this->workers, fn(array $worker, int $id): bool => $worker['job'] === null && !isset($this->fileSessions[$id]));
        if ($available !== null) {
            return $available;
        }
        if (count($this->workers) + count($this->retiringProcesses) >= $this->maxWorkers) {
            return null;
        }

        return $this->startWorker();
    }

    /**
     * Retain rejected cancellations for explicit close.
     */
    private function cancelRetiringHandle(int $id): ?Throwable
    {
        try {
            $this->loop->cancel($id);
            unset($this->retiringHandles[$id]);

            return null;
        } catch (Throwable $error) {
            $this->retiringHandles[$id] = $error;

            return $error;
        }
    }

    /** @throws \Throwable */
    private function closeFileSession(int $worker): void
    {
        if ($this->sessionBusy($worker)) {
            $this->retire($worker, new \Infocyph\Runwire\Exception\CancelledException(\Infocyph\Runwire\Runtime\Enum\CancellationReason::HOST_CANCELLED));

            return;
        }
        // Revoke the public session immediately but reserve the worker until
        // close acknowledgement on its private pipe. Cleanup uses bounded admission.
        $this->fileSessions[$worker] = 0;

        try {
            $this->admit('file_close', [], function (mixed $value, ?Throwable $error) use ($worker): void {
                if ($error !== null || $value !== true) {
                    $this->retire($worker, $error ?? new RuntimeException('Invalid file close acknowledgement.'));
                }
            }, null, \Infocyph\Runwire\RequestDeadline::afterSeconds(2.0, hrtime(true)), $worker);
        } catch (Throwable $error) {
            $this->retire($worker, $error);
        }
    }

    /** @throws \Throwable */
    private function completeFileClose(int $id, int $jobId, mixed $value, ?Throwable $error): void
    {
        if ($error !== null || $value !== true || ($this->fileSessions[$id] ?? null) !== 0) {
            $this->retire($id, $error ?? new RuntimeException('Invalid file close acknowledgement.'));

            return;
        }
        unset($this->fileSessions[$id]);
        $this->releaseWorkerJob($id);
        $this->settle($jobId, true, null);
    }

    /**
     * Publish decoded results and transfer file-session ownership before callbacks.
     * @throws \Throwable
     */
    private function completeWorkerResponse(int $id, int $jobId, mixed $value, ?Throwable $error): void
    {
        if ($this->jobs[$jobId]['deadline']?->expired()) {
            $this->expire($jobId);

            return;
        }
        $operation = $this->jobs[$jobId]['operation'];
        if ($operation === 'file_close') {
            $this->completeFileClose($id, $jobId, $value, $error);

            return;
        }
        $opened = $operation === 'file_open' && $error === null;
        if ($opened) {
            if ($value !== true) {
                $this->retire($id, new RuntimeException('Executor returned an invalid file session result.'));

                return;
            }
            $this->fileSessions[$id] = $jobId;
            $value = $jobId;
        }
        $this->releaseWorkerJob($id);

        try {
            $this->settle($jobId, $value, $error);
        } catch (Throwable $failure) {
            if ($opened) {
                $this->retire($id, $failure);
            }

            throw $failure;
        }
    }

    /**
     * @return array{mixed, ?Throwable}
     * @throws \RuntimeException
     */
    private function decodeResponse(int $jobId, string $payload): array
    {
        $response = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($response) || ($response['id'] ?? null) !== $jobId || !is_bool($response['ok'] ?? null)) {
            throw new RuntimeException('Executor returned an invalid response.');
        }
        if (!$response['ok']) {
            $message = $response['error'] ?? null;

            return [null, new RuntimeException(is_string($message) ? $message : 'Executor operation failed.')];
        }

        $value = $response['value'] ?? null;
        if (in_array($this->jobs[$jobId]['operation'], ['read', 'file_read'], true)) {
            $value = is_string($value) ? base64_decode($value, true) : false;
            if ($value === false) {
                throw new RuntimeException('Executor returned invalid file data.');
            }
        }

        return [$value, null];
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

    /** Whether any native process or loop handle still requires retirement. */
    private function hasPendingRetirement(): bool
    {
        return $this->retiringProcesses !== [] || $this->retiringHandles !== [];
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

    /** @param resource $pipe */
    private function readPipe(mixed $pipe): string|false
    {
        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            return fread($pipe, self::IO_CHUNK_BYTES);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @throws \Throwable
     */
    private function readWorker(int $id): void
    {
        if (!isset($this->workers[$id])) {
            return;
        }
        $chunk = $this->readPipe($this->workers[$id]['output']);
        if ($chunk === false || ($chunk === '' && feof($this->workers[$id]['output']))) {
            $this->retire($id, new RuntimeException('Executor subprocess exited or closed its output.'));

            return;
        }
        if ($chunk === '') {
            return;
        }
        $this->workers[$id]['outputBuffer'] .= $chunk;
        $buffer = $this->workers[$id]['outputBuffer'];
        if (strlen($buffer) > self::MAX_PACKET_BYTES) {
            $this->retire($id, new RuntimeException('Executor subprocess exceeded response limits.'));

            return;
        }
        $newline = strpos($buffer, "\n");
        if ($newline === false) {
            return;
        }
        $jobId = $this->workers[$id]['job'];
        if ($jobId === null || $newline !== strlen($buffer) - 1) {
            $this->retire($id, new RuntimeException('Unexpected executor response frame.'));

            return;
        }

        if ($this->jobs[$jobId]['deadline']?->expired()) {
            $this->expire($jobId);

            return;
        }

        try {
            [$value, $error] = $this->decodeResponse($jobId, substr($buffer, 0, $newline));
        } catch (Throwable $error) {
            $this->retire($id, $error);

            return;
        }

        $this->completeWorkerResponse($id, $jobId, $value, $error);
    }

    /** @throws \Throwable */
    private function reapRetired(): void
    {
        $before = count($this->retiringProcesses);
        $this->reapRetiredPass();
        $this->scheduleReap();
        if (count($this->retiringProcesses) < $before) {
            $this->notifyDrained();
            $this->schedulePump();
        }
    }

    /** Poll only owned, terminal direct children. */
    private function reapRetiredPass(): void
    {
        $remaining = [];
        foreach ($this->retiringProcesses as $process) {
            if (!ProcessTerminator::reapStopped($process)) {
                $remaining[] = $process;
            }
        }
        $this->retiringProcesses = $remaining;
        if ($remaining === []) {
            $this->reapDeadline = null;
            $this->reapFailure = null;
        }
    }

    /**
     * Explicit shutdown fallback is bounded and remains retryable on failure.
     * @throws \Throwable
     */
    private function reapRetiredSynchronously(): void
    {
        if ($this->reapTimer !== null) {
            $this->cancelRetiringHandle($this->reapTimer);
            $this->reapTimer = null;
        }
        $deadline = MonotonicTime::deadlineAfterSeconds(MonotonicTime::nowNanoseconds(), 1.0);
        foreach ($this->retiringProcesses as $process) {
            ProcessTerminator::force($process);
        }
        while ($this->retiringProcesses !== []) {
            $this->reapRetiredPass();
            if ($this->retiringProcesses === []) {
                return;
            }
            $remaining = $deadline - MonotonicTime::nowNanoseconds();
            if ($remaining <= 0) {
                $this->reapFailure = new RuntimeException('Executor worker remained live after the shutdown reap deadline.');

                throw $this->reapFailure;
            }
            usleep(min(10_000, (int) ceil($remaining / 1_000)));
        }
    }

    /** @throws \LogicException */
    private function releaseWorkerJob(int $id): void
    {
        $worker = $this->workers[$id] ?? throw new \LogicException('Executor response lost its worker ownership.');
        $worker['outputBuffer'] = '';
        $worker['job'] = null;
        $this->workers[$id] = $worker;
    }

    /**
     * @throws \Throwable
     */
    private function retire(int $id, Throwable $reason): void
    {
        $worker = $this->workers[$id] ?? null;
        if ($worker === null) {
            return;
        }
        unset($this->workers[$id], $this->fileSessions[$id]);
        $failure = $this->cancelRetiringHandle($worker['readWatcher']);
        if ($worker['writeWatcher'] !== null) {
            $writeFailure = $this->cancelRetiringHandle($worker['writeWatcher']);
            $failure ??= $writeFailure;
        }
        fclose($worker['input']);
        fclose($worker['output']);

        try {
            $this->retireProcess($worker['process']);
        } catch (Throwable $error) {
            $reason = $error;
        }
        if ($worker['job'] !== null) {
            $this->settle($worker['job'], null, $reason);
        } else {
            $pending = array_find_key($this->jobs, static fn(array $job): bool => $job['affinity'] === $id);
            if ($pending !== null) {
                $this->settle($pending, null, $reason);
            }
        }
        $this->schedulePump();
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** First unresolved retirement failure, independently of native reaping progress. */
    private function retirementFailure(): ?Throwable
    {
        $first = array_key_first($this->retiringHandles);

        return $this->reapFailure ?? ($first === null ? null : $this->retiringHandles[$first]);
    }

    /**
     * @param resource $process
     * @throws \Throwable
     */
    private function retireProcess(mixed $process): void
    {
        if (ProcessTerminator::reapStopped($process)) {
            return;
        }
        $this->retiringProcesses[] = $process;
        ProcessTerminator::force($process);
        if (!$this->closed || $this->asynchronousClose) {
            $this->scheduleReap();
        }
    }

    /** @throws \Throwable */
    private function retryRetiringHandles(): void
    {
        $failure = null;
        foreach (array_keys($this->retiringHandles) as $id) {
            $error = $this->cancelRetiringHandle($id);
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @throws \Throwable */
    private function scheduleReap(): void
    {
        if ($this->reapTimer !== null || $this->retiringProcesses === []) {
            return;
        }

        if ($this->reapFailure !== null) {
            throw $this->reapFailure;
        }
        $now = MonotonicTime::nowNanoseconds();
        $this->reapDeadline ??= MonotonicTime::deadlineAfterSeconds($now, 1.0);
        if ($now >= $this->reapDeadline) {
            $this->reapFailure = new RuntimeException('Executor worker remained live after the asynchronous reap deadline.');

            throw $this->reapFailure;
        }

        try {
            $this->reapTimer = $this->loop->delay(0.01, function (int $timer): void {
                if ($this->reapTimer !== $timer) {
                    return;
                }

                $this->reapTimer = null;
                $this->reapRetired();
            });
        } catch (Throwable $error) {
            // Keep the native ownership and capacity; never block a failed reactor registration.
            $this->reapFailure = $error;

            throw $error;
        }
    }

    private function sessionBusy(int $worker): bool
    {
        return $this->workers[$worker]['job'] !== null
            || array_any($this->jobs, static fn(array $job): bool => $job['affinity'] === $worker);
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function startWorker(): int
    {
        if ($this->nextWorkerId === PHP_INT_MAX) {
            throw new RuntimeException('Executor worker generation identifiers exhausted.');
        }
        $script = dirname(__DIR__, 3) . '/runtime/executor-worker.php';
        $pipes = [];
        $nullDevice = '/dev/null';
        $key = hash_hmac('sha256', 'worker:' . $this->nextWorkerId, $this->ipcKey);
        $environment = getenv();
        $environment['RUNWIRE_EXECUTOR_IPC_KEY'] = $key;
        $process = proc_open(
            [$this->phpBinary, '-d', 'display_errors=stderr', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $nullDevice, 'a']],
            $pipes,
            null,
            $environment,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start executor subprocess.');
        }
        $id = $this->nextWorkerId++;

        try {
            if (!stream_set_blocking($pipes[0], false) || !stream_set_blocking($pipes[1], false)) {
                throw new RuntimeException('Unable to configure executor pipes as non-blocking.');
            }
            $readWatcher = $this->loop->onReadable($pipes[1], function () use ($id): void {
                $this->readWorker($id);
            });
        } catch (Throwable $error) {
            fclose($pipes[0]);
            fclose($pipes[1]);

            try {
                $this->retireProcess($process);
            } catch (Throwable) {
                // Native ownership remains in the retirement queue; preserve acquisition failure.
            }

            throw $error;
        }
        $this->workers[$id] = [
            'process' => $process,
            'input' => $pipes[0],
            'output' => $pipes[1],
            'key' => $key,
            'sequence' => 0,
            'readWatcher' => $readWatcher,
            'writeWatcher' => null,
            'inputBuffer' => '',
            'inputOffset' => 0,
            'outputBuffer' => '',
            'job' => null,
        ];

        return $id;
    }

    /** @param resource $pipe */
    private function writePipe(mixed $pipe, string $payload): int|false
    {
        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            return fwrite($pipe, $payload);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @throws \Throwable
     */
    private function writeWorker(int $id): void
    {
        if (!isset($this->workers[$id])) {
            return;
        }
        $worker = $this->workers[$id];
        $jobId = $worker['job'];
        if ($jobId !== null && $this->jobs[$jobId]['deadline']?->expired()) {
            $this->expire($jobId);

            return;
        }
        $sent = $this->writePipe($worker['input'], substr($worker['inputBuffer'], $worker['inputOffset'], self::IO_CHUNK_BYTES));
        if ($sent === false || ($sent === 0 && feof($worker['input']))) {
            $this->retire($id, new RuntimeException('Executor subprocess input closed.'));

            return;
        }
        $offset = $worker['inputOffset'] + $sent;
        if ($offset < strlen($worker['inputBuffer'])) {
            $this->workers[$id]['inputOffset'] = $offset;

            return;
        }
        $this->workers[$id]['inputBuffer'] = '';
        $this->workers[$id]['inputOffset'] = 0;
        if ($worker['writeWatcher'] !== null) {
            try {
                $this->loop->cancel($worker['writeWatcher']);
            } catch (Throwable $error) {
                $this->retire($id, $error);

                return;
            }
            $this->workers[$id]['writeWatcher'] = null;
        }
    }
}
