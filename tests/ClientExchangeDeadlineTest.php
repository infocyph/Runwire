<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Tests;

use Infocyph\Runwire\CancellationSource;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Client\Internal\ClientExchangeDeadline;
use Infocyph\Runwire\Http\Client\Internal\RetryAfterPolicy;
use Infocyph\Runwire\Network\DialOptions;
use Infocyph\Runwire\RequestDeadline;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use RuntimeException;

it('preserves independent exchange and absolute logical deadline budgets', function (): void {
    $now = hrtime(true);
    $source = new CancellationSource(RequestDeadline::afterSeconds(30.0, $now));
    $request = new ClientRequest('GET', 'https://example.test/', cancellation: $source->token());
    $options = new DialOptions(connectTimeoutSeconds: 0.01, deadline: RequestDeadline::afterSeconds(2.0, $now));
    try {
        expect(ClientExchangeDeadline::seconds($request, 'HTTP/1.1'))->toBe(10.0)
            ->and(ClientExchangeDeadline::seconds($request, 'HTTP/2'))->toBe(10.0)
            ->and(RetryAfterPolicy::remaining($request, $options))->toBeLessThanOrEqual(2.0)
            ->and(ClientExchangeDeadline::totalRemaining($request))->toBeGreaterThan(10.0);
        $limited = new ClientRequest('GET', 'https://example.test/', cancellation: $source->token(), deadline: RequestDeadline::afterSeconds(1.0, $now));
        expect(ClientExchangeDeadline::seconds($limited, 'HTTP/2'))->toBeGreaterThan(0.0)
            ->and(ClientExchangeDeadline::seconds($limited, 'HTTP/2'))->toBeLessThanOrEqual(1.0);
        expect(fn() => ClientExchangeDeadline::seconds(new ClientRequest('GET', 'https://example.test/', deadline: new RequestDeadline(0)), 'HTTP/2'))
            ->toThrow(RuntimeException::class, 'deadline has expired');
        $source->cancel(CancellationReason::HOST_CANCELLED);
        expect(fn() => ClientExchangeDeadline::seconds($request, 'HTTP/1.1'))->toThrow(CancelledException::class);
    } finally {
        $source->dispose();
    }
});
