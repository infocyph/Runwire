<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Coroutine\Internal;

use Closure;
use Infocyph\Runwire\Coroutine\Channel;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Coroutine\Deferred;
use Infocyph\Runwire\Coroutine\Future;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** @internal Bounded task and borrowed-future composition on the existing scope. */
final class ScopeComposition
{
    /**
     * Await borrowed futures in input order without taking cancellation ownership.
     *
     * @param array<int, Future> $futures
     * @return list<mixed>
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public static function awaitAll(array $futures): array
    {
        self::validateFutureList($futures);
        $results = [];
        foreach ($futures as $future) {
            $results[] = $future->await();
        }

        return $results;
    }

    /**
     * Await the first settled borrowed future. Already settled inputs use list order.
     * The selected failure is thrown; other futures remain owned by their callers.
     *
     * @param array<int, Future> $futures
     * @return array{index:int,value:mixed}
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public static function awaitFirst(CoroutineScope $scope, array $futures): array
    {
        self::validateFutureList($futures);
        if ($futures === []) {
            throw new \InvalidArgumentException('Await-first requires at least one future.');
        }

        foreach ($futures as $index => $future) {
            if ($future->isComplete()) {
                return ['index' => $index, 'value' => $future->result()];
            }
        }

        $selection = $scope->deferred();
        $subscriptions = [];

        try {
            foreach ($futures as $index => $future) {
                $handle = $future->subscribe(static function () use ($selection, $index): void {
                    self::resolveIfPending($selection, $index);
                });
                if ($handle === null) {
                    self::resolveIfPending($selection, $index);

                    break;
                }
                $subscriptions[$index] = $handle;
            }
            $index = $selection->future()->await();
            if (!is_int($index) || !isset($futures[$index])) {
                throw new LogicException('Invalid future selection.');
            }

            return ['index' => $index, 'value' => $futures[$index]->result()];
        } finally {
            foreach ($subscriptions as $index => $handle) {
                $futures[$index]->unsubscribe($handle);
            }
        }
    }

    /**
     * Map a bounded input list using structured, cooperatively scheduled workers.
     * Results follow input order; any failed worker cancels and joins siblings.
     *
     * @template TValue
     * @template TResult
     * @param array<int, TValue> $values
     * @param callable(TValue): TResult $callback
     * @return list<TResult>
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public static function map(CoroutineScope $scope, array $values, callable $callback, int $concurrency): array
    {
        if (!array_is_list($values) || count($values) > 100_000 || $concurrency < 1 || $concurrency > 1_024) {
            throw new \InvalidArgumentException('Concurrent map requires a bounded list and concurrency between 1 and 1024.');
        }
        if ($values === []) {
            return [];
        }

        $operation = Closure::fromCallable($callback);

        return $scope->group(static fn(CoroutineScope $scope): array => self::mapWorkers($scope, $values, $operation, $concurrency));
    }

    /**
     * Run a bounded list of callbacks and return or throw the first settled outcome.
     * Losing tasks are cancelled and joined before this method returns.
     *
     * @template TResult
     * @param array<int, callable(): TResult> $callbacks
     * @return TResult
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public static function race(CoroutineScope $scope, array $callbacks): mixed
    {
        if ($callbacks === [] || !array_is_list($callbacks) || count($callbacks) > 1_024) {
            throw new \InvalidArgumentException('Coroutine race requires 1 to 1024 callbacks.');
        }

        /** @var TResult $result */
        $result = $scope->group(static function (CoroutineScope $scope) use ($callbacks): mixed {
            $winner = $scope->deferred();
            foreach ($callbacks as $callback) {
                $scope->spawn(static function () use ($winner, $callback): void {
                    if (!$winner->future()->isComplete()) {
                        self::settleRace($winner, $callback);
                    }
                });
            }

            try {
                return $winner->future()->await();
            } finally {
                $scope->cancelChildren(CancellationReason::HOST_CANCELLED);
            }
        });

        return $result;
    }

    /**
     * Select without spawning competing tasks or consuming losing values.
     * @param array<array-key, mixed> $cases
     * @return array{index:int,value:mixed}
     * @throws \Throwable
     */
    public static function selectChannels(FiberScheduler $scheduler, array $cases): array
    {
        $cases = self::validateChannelCases($scheduler, $cases);
        $cancellation = $scheduler->currentCancellation();
        $cancellation->throwIfCancelled();
        $selection = $scheduler->deferred();
        $waiters = [];
        foreach ($cases as $index => $case) {
            $waiter = new ChannelSelectionWaiter($selection, $cancellation, $index, $case['value']);
            if ($case['channel']->trySelection($waiter, $case['sending'])) {
                /** @var array{index:int,value:mixed} $result */
                $result = $selection->future()->result();

                return $result;
            }
            $waiters[] = $waiter;
        }

        $registrations = [];

        try {
            foreach ($cases as $index => $case) {
                $cancellation->throwIfCancelled();
                $registrations[$index] = $case['channel']->registerSelection($waiters[$index], $case['sending']);
            }

            // A send/receive that committed before cancellation must not lose its value.
            /** @var array{index:int,value:mixed} $result */
            $result = $selection->future()->awaitCommitted();

            return $result;
        } finally {
            foreach ($registrations as $index => $id) {
                $cases[$index]['channel']->removeSelection($id, $cases[$index]['sending']);
            }
        }
    }

    /**
     * @template TValue
     * @template TResult
     * @param list<TValue> $values
     * @param Closure(TValue): TResult $operation
     * @return list<TResult>
     * @throws \Throwable
     */
    private static function mapWorkers(CoroutineScope $scope, array $values, Closure $operation, int $concurrency): array
    {
        $count = count($values);
        $next = 0;
        $results = [];
        $workers = [];
        for ($worker = 0; $worker < min($concurrency, $count); ++$worker) {
            $workers[] = $scope->spawn(static function () use ($scope, $values, $operation, $count, &$next, &$results): void {
                while ($next < $count) {
                    $index = $next++;
                    $results[$index] = $operation($values[$index]);
                    if ($next < $count) {
                        $scope->yieldNow();
                    }
                }
            });
        }
        foreach ($workers as $task) {
            $task->await();
        }
        ksort($results);

        return array_values($results);
    }

    /** @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException */
    private static function rejectIfPending(Deferred $winner, Throwable $error): void
    {
        if (!$winner->future()->isComplete()) {
            $winner->reject($error);
        }
    }

    /** @throws \Infocyph\Runwire\Coroutine\Exception\FutureCompletedException */
    private static function resolveIfPending(Deferred $winner, mixed $value): void
    {
        if (!$winner->future()->isComplete()) {
            $winner->resolve($value);
        }
    }

    /**
     * @param callable(): mixed $callback
     * @throws \Throwable
     */
    private static function settleRace(Deferred $winner, callable $callback): void
    {
        try {
            $value = $callback();
        } catch (Throwable $error) {
            self::rejectIfPending($winner, $error);

            return;
        }
        self::resolveIfPending($winner, $value);
    }

    /**
     * Validate one case's shape and owner before registration.
     * @return array{channel:Channel,sending:bool,value:mixed}
     * @throws \InvalidArgumentException
     */
    private static function validateChannelCase(FiberScheduler $scheduler, mixed $case): array
    {
        if (!is_array($case) || !($case['channel'] ?? null) instanceof Channel) {
            throw new InvalidArgumentException('A selection case requires a channel.');
        }
        $channel = $case['channel'];
        $sending = array_key_exists('send', $case);
        if (count($case) !== ($sending ? 2 : 1) || !$channel->usesScheduler($scheduler)) {
            throw new InvalidArgumentException('Invalid selection case or foreign channel scheduler.');
        }

        return ['channel' => $channel, 'sending' => $sending, 'value' => $case['send'] ?? null];
    }

    /**
     * Validate all case shapes and scheduler identities before touching a channel.
     * @param array<array-key, mixed> $cases
     * @return list<array{channel:Channel,sending:bool,value:mixed}>
     * @throws \InvalidArgumentException
     */
    private static function validateChannelCases(FiberScheduler $scheduler, array $cases): array
    {
        if ($cases === [] || !array_is_list($cases) || count($cases) > 1_024) {
            throw new InvalidArgumentException('Channel selection requires 1 to 1024 cases.');
        }
        $validated = [];
        $seen = [];
        foreach ($cases as $case) {
            $case = self::validateChannelCase($scheduler, $case);
            $id = spl_object_id($case['channel']);
            if (isset($seen[$id])) {
                throw new InvalidArgumentException('A channel may appear only once in a selection.');
            }
            $seen[$id] = true;
            $validated[] = $case;
        }

        return $validated;
    }

    /**
     * @param array<int, Future> $futures
     * @throws \InvalidArgumentException
     */
    private static function validateFutureList(array $futures): void
    {
        if (!array_is_list($futures) || count($futures) > 1_024) {
            throw new \InvalidArgumentException('Future selection requires a list of at most 1024 futures.');
        }
    }
}
