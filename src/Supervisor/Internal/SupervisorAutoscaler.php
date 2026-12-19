<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Supervisor\AutoscalePolicy;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use Throwable;

/**
 * Owns native supervisor autoscale observation windows, timers and slot changes.
 *
 * Supervisor callbacks retain sole ownership of actual fork/restart/stop process
 * operations; this coordinator never creates workers outside the owning master.
 */
final class SupervisorAutoscaler
{
    /** @var Closure(string):WorkerGroup */
    private readonly Closure $getGroup;

    /** @var Closure():bool */
    private readonly Closure $isBlocked;

    private readonly AutoscaleMemoryAdmission $memoryAdmission;

    /** @var Closure():float */
    private readonly Closure $now;

    /** @var Closure(WorkerGroup):void */
    private readonly Closure $putGroup;

    /** @var Closure(string,int):void */
    private readonly Closure $retire;

    /** @var Closure(string,int):bool */
    private readonly Closure $slotOccupied;

    /** @var Closure(WorkerGroup,int):void */
    private readonly Closure $spawn;

    /** @var array<string, array{controller:AutoscaleWindowController,policy:AutoscalePolicy,sample:Closure,memoryAware:bool}> */
    private array $configurations = [];

    private bool $observing = false;

    /** @var array<string, int> */
    private array $timers = [];

    /**
     * @param callable():bool $isBlocked
     * @param callable(string):WorkerGroup $getGroup
     * @param callable(WorkerGroup):void $putGroup
     * @param callable(string,int):bool $slotOccupied
     * @param callable(WorkerGroup,int):void $spawn
     * @param callable(string,int):void $retire
     * @param callable():float $now
     */
    public function __construct(
        private readonly LoopInterface $loop,
        callable $isBlocked,
        callable $getGroup,
        callable $putGroup,
        callable $slotOccupied,
        callable $spawn,
        callable $retire,
        callable $now,
    ) {
        $this->isBlocked = Closure::fromCallable($isBlocked);
        $this->getGroup = Closure::fromCallable($getGroup);
        $this->putGroup = Closure::fromCallable($putGroup);
        $this->slotOccupied = Closure::fromCallable($slotOccupied);
        $this->spawn = Closure::fromCallable($spawn);
        $this->retire = Closure::fromCallable($retire);
        $this->now = Closure::fromCallable($now);
        $this->memoryAdmission = new AutoscaleMemoryAdmission();
    }

    /**
     * Bind the owning supervisor's authoritative reservation settlement query.
     * @param callable(string, int): bool $settled
     */
    public function bindMemoryReservations(callable $settled): void
    {
        $this->memoryAdmission->bind($settled);
    }

    /**
     * @param callable():array{cpuRatio:float,queued:int,successfulRps:float,p99Milliseconds:float,memoryHeadroomBytes?:int|null,workerMemoryBytes?:int|null} $sample
     * @throws \InvalidArgumentException
     */
    public function configure(string $name, AutoscalePolicy $policy, callable $sample): void
    {
        $this->configurations[$name] = [
            'controller' => new AutoscaleWindowController($policy),
            'policy' => $policy,
            'sample' => Closure::fromCallable($sample),
            'memoryAware' => false,
        ];
    }

    /**
     * Register recurring observations atomically, rolling back partial registration.
     * @throws \Throwable
     */
    public function start(): void
    {
        if ($this->observing) {
            return;
        }
        $this->stop();

        try {
            foreach ($this->configurations as $name => $configuration) {
                $this->scheduleSample($name, $configuration['policy']->sampleSeconds);
            }
        } catch (Throwable $error) {
            try {
                $this->stop();
            } catch (Throwable) {
                // Retain failed cancellation handles for the next cleanup attempt.
            }

            throw $error;
        }
        $this->observing = true;
    }

    /**
     * Revoke observation authority before independently cancelling every timer.
     * @throws \Throwable
     */
    public function stop(): void
    {
        $this->observing = false;
        $failure = null;
        foreach ($this->timers as $name => $timer) {
            $this->configurations[$name]['controller']->invalidateSample();

            try {
                $this->loop->cancel($timer);
                unset($this->timers[$name]);
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param array{controller:AutoscaleWindowController,policy:AutoscalePolicy,sample:Closure,memoryAware:bool} $configuration
     */
    private function observe(string $name, array &$configuration, int $current): ?int
    {
        try {
            $this->memoryAdmission->reconcile();
            $metrics = ($configuration['sample'])();
            if (is_array($metrics)) {
                $configuration['memoryAware'] = $configuration['memoryAware']
                    || array_key_exists('memoryHeadroomBytes', $metrics)
                    || array_key_exists('workerMemoryBytes', $metrics);
            }
            if (($this->isBlocked)() || !is_array($metrics)
                || !is_float($metrics['cpuRatio'] ?? null)
                || !is_int($metrics['queued'] ?? null)
                || !is_float($metrics['successfulRps'] ?? null)
                || !is_float($metrics['p99Milliseconds'] ?? null)) {
                $configuration['controller']->invalidateSample();

                return null;
            }

            $capacity = $this->memoryAdmission->capacity($metrics, $current, $configuration['memoryAware']);
            if ($capacity === null) {
                $configuration['controller']->invalidateSample();

                return null;
            }

            $target = $configuration['controller']->observeWithinCapacity(
                currentWorkers: $current,
                cpuRatio: $metrics['cpuRatio'],
                queued: $metrics['queued'],
                successfulRps: $metrics['successfulRps'],
                p99Milliseconds: $metrics['p99Milliseconds'],
                observedAtSeconds: ($this->now)(),
                maxAffordableWorkers: $capacity['limit'],
            );
            $this->memoryAdmission->reserve($name, $current, $target, $capacity['workerBytes']);

            return $target;
        } catch (Throwable) {
            // Missing or invalid measurements must never grant fork/kill authority.
            $configuration['controller']->invalidateSample();

            return null;
        }
    }

    private function ownsObservation(string $name, int $timer): bool
    {
        return $this->observing && ($this->timers[$name] ?? null) === $timer;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function resize(WorkerGroup $group, int $target): void
    {
        $old = $group->count;
        $next = $group->withCount($target);
        ($this->putGroup)($next);
        if ($target > $old) {
            for ($slot = $old; $slot < $target; ++$slot) {
                if (($this->slotOccupied)($group->name, $slot)) {
                    continue;
                }
                ($this->spawn)($next, $slot);
            }

            return;
        }

        for ($slot = $target; $slot < $old; ++$slot) {
            ($this->retire)($group->name, $slot);
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\SupervisorException
     */
    private function sample(string $name): void
    {
        $configuration = $this->configurations[$name];
        if (($this->isBlocked)()) {
            $configuration['controller']->invalidateSample();

            return;
        }
        $group = ($this->getGroup)($name);
        $target = $this->observe($name, $this->configurations[$name], $group->count);
        if ($target === null || $target === $group->count) {
            return;
        }

        $this->resize($group, $target);
    }

    /** @throws \Throwable */
    private function scheduleSample(string $name, float $interval): void
    {
        // A fixed-rate tick can arrive too soon after a delayed observation.
        $this->timers[$name] = $this->loop->delay($interval, function (int $timer) use ($name, $interval): void {
            if (!$this->ownsObservation($name, $timer)) {
                return;
            }

            $this->sample($name);
            if ($this->ownsObservation($name, $timer)) {
                $this->scheduleSample($name, $interval);
            }
        });
    }
}
