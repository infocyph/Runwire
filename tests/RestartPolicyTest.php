<?php

declare(strict_types=1);

use Infocyph\Runwire\Supervisor\RestartPolicy;

it('preserves the default bounded exponential restart policy', function (): void {
    $policy = new RestartPolicy(5, 60.0, 0.25, 1.25);

    expect($policy->windowSeconds)->toBe(60.0)
        ->and($policy->maxRestarts)->toBe(5)
        ->and(array_map($policy->backoffForAttempt(...), [0, 1, 2, 3, 4, 5]))
        ->toBe([0.0, 0.25, 0.5, 1.0, 1.25, 1.25]);
});

it('retains zero backoff and rejects invalid restart policy bounds', function (): void {
    expect((new RestartPolicy(initialBackoffSeconds: 0.0))->backoffForAttempt(PHP_INT_MAX))->toBe(0.0)
        ->and(fn () => new RestartPolicy(maxRestarts: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RestartPolicy(windowSeconds: INF))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RestartPolicy(initialBackoffSeconds: -1.0))->toThrow(InvalidArgumentException::class);
});
