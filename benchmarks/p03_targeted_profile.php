<?php

declare(strict_types=1);

use Infocyph\Runwire\Coroutine\Enum\TaskLocalInheritance;
use Infocyph\Runwire\Coroutine\Internal\TaskLocalState;
use Infocyph\Runwire\Coroutine\TaskLocal;
use Infocyph\Runwire\Loop\Internal\TimerQueue;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\Internal\ByteQueue;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$budget = new ByteBudget(16_384);
$queue = new ByteQueue($budget);
$timers = new TimerQueue();
$callback = static function (): void {};
$state = new TaskLocalState();
$mixed = new TaskLocalState();
$keys = [];
for ($i = 0; $i < 32; ++$i) {
    $key = new TaskLocal();
    $keys[] = $key;
    $state->set($key, $i);
    $mixed->set($key, $i);
}
$private = new TaskLocal(null, TaskLocalInheritance::NONE);
$mixed->set($private, 'private');

$jobs = [
    'discard_chunks' => static function () use ($queue, $budget): void {
        for ($i = 0; $i < 64; ++$i) {
            $queue->append('0123456789abcdef');
        }
        $queue->discard(513);
        if ($queue->bytes() !== 511 || $budget->used() !== 511 || $queue->front(16) !== '123456789abcdef') {
            throw new RuntimeException('Byte queue partial discard mismatch.');
        }
        $queue->discard(511);
        if (!$queue->isEmpty() || $budget->used() !== 0) {
            throw new RuntimeException('Byte queue drain mismatch.');
        }
    },
    'repeat_timer_churn' => static function () use ($timers, $callback): void {
        for ($i = 1; $i <= 64; ++$i) {
            $timers->addRepeat($i, 1.0, $callback);
        }
        for ($i = 1; $i <= 64; ++$i) {
            if (!$timers->cancel($i)) {
                throw new RuntimeException('Timer cancellation mismatch.');
            }
        }
        if ($timers->count() !== 0 || $timers->nextDeadline() !== null) {
            throw new RuntimeException('Timer retention mismatch.');
        }
    },
    'snapshot_fork' => static function () use ($state, $keys): void {
        $child = $state->fork();
        if ($child->get($keys[31]) !== 31) {
            throw new RuntimeException('Snapshot inheritance mismatch.');
        }
    },
    'mixed_fork' => static function () use ($mixed, $private, $keys): void {
        $child = $mixed->fork();
        if ($child->has($private) || $child->get($keys[31]) !== 31 || !$mixed->has($private)) {
            throw new RuntimeException('Mixed inheritance mismatch.');
        }
    },
];
$results = [];
foreach ($jobs as $name => $job) {
    for ($i = 0; $i < 100; ++$i) {
        $job();
    }
    memory_reset_peak_usage();
    $initialBytes = memory_get_usage(false);
    $start = hrtime(true);
    for ($i = 0; $i < 5_000; ++$i) {
        $job();
    }
    $elapsed = hrtime(true) - $start;
    $results[$name] = [
        'iterations' => 5_000,
        'elapsed_ns' => $elapsed,
        'peak_heap_delta_bytes' => max(0, memory_get_peak_usage(false) - $initialBytes),
        'correctness_passed' => true,
    ];
}

echo json_encode(['php' => PHP_VERSION, 'workloads' => $results], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
