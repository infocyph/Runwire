<?php

declare(strict_types=1);

use Infocyph\Runwire\Coroutine\CoroutinePolicy;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * @return array{php_heap_bytes:int,php_allocated_bytes:int,rss_kib:int,virtual_kib:int}
 * @throws RuntimeException
 */
function fiberLifecycleMemory(): array
{
    $status = file_get_contents('/proc/self/status');
    if (!is_string($status) || preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $rss) !== 1
        || preg_match('/^VmSize:\s+(\d+)\s+kB$/m', $status, $virtual) !== 1) {
        throw new RuntimeException('Linux process memory observation is unavailable.');
    }

    return [
        'php_heap_bytes' => memory_get_usage(false),
        'php_allocated_bytes' => memory_get_usage(true),
        'rss_kib' => (int) $rss[1],
        'virtual_kib' => (int) $virtual[1],
    ];
}

/**
 * @param list<\Infocyph\Runwire\Coroutine\Task<mixed>> $tasks
 * @throws Throwable
 */
function fiberLifecycleRetire(array $tasks): void
{
    foreach ($tasks as $task) {
        $task->cancel(CancellationReason::HOST_CANCELLED);
    }
    foreach ($tasks as $task) {
        try {
            $task->await();

            throw new RuntimeException('Suspended sample task unexpectedly completed.');
        } catch (CancelledException $error) {
            if ($error->reason !== CancellationReason::HOST_CANCELLED) {
                throw $error;
            }
        }
    }
}

/**
 * @param list<WeakReference<stdClass>> $references
 * @throws RuntimeException
 */
function fiberLifecycleAssertRetired(CoroutineRuntime $runtime, array $references, int $cleaned, int $count): void
{
    foreach ($references as $reference) {
        if ($reference->get() !== null) {
            throw new RuntimeException('Terminal Fiber retained its captured task owner.');
        }
    }
    $snapshot = $runtime->diagnostics();
    if ($cleaned !== $count || $snapshot->activeTasks !== 0 || $snapshot->readyQueueDepth !== 0
        || $snapshot->loopTimersActive !== 0 || $snapshot->loopDeferredBacklog !== 0
        || $snapshot->cancelledTotal !== $count) {
        throw new RuntimeException('Fiber lifecycle did not retire every sampled task and loop reference.');
    }

}

/**
 * @return array{tasks:int,suspended:array<string,int>,baseline:array<string,int>,retired:array<string,int>,peak_heap_bytes:int,peak_allocated_bytes:int}
 * @throws Throwable
 */
function fiberLifecycleSample(int $count): array
{
    $runtime = new CoroutineRuntime(policy: new CoroutinePolicy(maxTasks: $count + 1, maxReadyBacklog: $count + 1));
    gc_collect_cycles();
    memory_reset_peak_usage();
    $baseline = fiberLifecycleMemory();
    $suspended = [];
    $references = [];
    $cleaned = 0;

    $runtime->run(static function (CoroutineScope $scope) use ($count, $runtime, &$suspended, &$references, &$cleaned): void {
        $future = $scope->deferred()->future();
        $tasks = [];
        for ($index = 0; $index < $count; ++$index) {
            $owner = new stdClass();
            $references[] = WeakReference::create($owner);
            $tasks[] = $scope->spawn(static function () use ($owner, $future, &$cleaned): void {
                try {
                    $future->await();
                } finally {
                    $owner->released = true;
                    ++$cleaned;
                }
            });
            unset($owner);
        }
        $scope->yieldNow();
        if ($runtime->diagnostics()->suspendedTasks !== $count) {
            throw new RuntimeException('Fiber sample did not establish the requested suspended task count.');
        }
        $suspended = fiberLifecycleMemory();
        fiberLifecycleRetire($tasks);
    });

    gc_collect_cycles();
    fiberLifecycleAssertRetired($runtime, $references, $cleaned, $count);

    return [
        'tasks' => $count,
        'baseline' => $baseline,
        'suspended' => $suspended,
        'retired' => fiberLifecycleMemory(),
        'peak_heap_bytes' => memory_get_peak_usage(false),
        'peak_allocated_bytes' => memory_get_peak_usage(true),
    ];
}

fwrite(STDOUT, json_encode([
    'php' => PHP_VERSION,
    'configured_fiber_stack_size' => ini_get('fiber.stack_size'),
    'samples' => [fiberLifecycleSample(32), fiberLifecycleSample(128)],
    'scope' => 'Linux process-level heap/RSS/virtual memory, not isolated native stack accounting',
    'correctness_passed' => true,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
