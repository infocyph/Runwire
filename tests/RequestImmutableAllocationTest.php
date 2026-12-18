<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\RuntimeContext;

it('shares immutable default descriptors without sharing request cancellation or runtime metrics', function (): void {
    $first = RuntimeContext::standalone();
    $second = RuntimeContext::standalone();
    expect($first)->not->toBe($second)
        ->and($first->capabilities)->toBe($second->capabilities)
        ->and($first->metrics)->not->toBe($second->metrics)
        ->and($first->pid)->toBe($second->pid)
        ->and(RequestDeadline::unlimited())->toBe(RequestDeadline::unlimited());
    $left = RequestContext::standalone();
    $right = RequestContext::standalone();
    $left->cancel(CancellationReason::HOST_CANCELLED);
    expect($left->cancelled())->toBeTrue()
        ->and($right->cancelled())->toBeFalse()
        ->and($left->requestId)->not->toBe($right->requestId);
});
