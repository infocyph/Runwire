<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use DateTimeImmutable;
use DateTimeZone;
use Infocyph\Runwire\Http\Client\ClientRedirectRetryPolicy;
use Infocyph\Runwire\Http\Client\ClientRequest;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Network\DialOptions;

/** @internal Strict, bounded Retry-After admission for an unpublished safe response. */
final readonly class RetryAfterPolicy
{
    /**
     * Return the effective remaining delay budget without extending any caller deadline.
     */
    public static function remaining(ClientRequest $request, ?DialOptions $options): float
    {
        return min(
            $request->deadline?->remainingSeconds() ?? INF,
            $request->cancellation?->deadline()->remainingSeconds() ?? INF,
            $options?->deadline?->remainingSeconds() ?? INF,
            $options?->cancellation?->deadline()->remainingSeconds() ?? INF,
        );
    }

    /**
     * Return a delay only for explicitly opted-in, unpublished 429/503 responses.
     */
    public static function seconds(
        ClientRequest $request,
        ClientRedirectRetryPolicy $policy,
        ?DialOptions $options,
        int $retries,
        ?int $maximum,
        int $status,
        Headers $headers,
        ?int $wallTime = null,
    ): ?int {
        if ($maximum === null || !in_array($status, [429, 503], true)
            || $retries >= $policy->maxRetries || !in_array($request->method, ['GET', 'HEAD'], true)
            || $request->body !== null || ($request->cancellation?->isCancelled() ?? false)
            || ($options?->cancellation?->isCancelled() ?? false)) {
            return null;
        }
        if ($request->deadline?->monotonicNanoseconds === null
            && $request->cancellation?->deadline()->monotonicNanoseconds === null) {
            return null;
        }
        $values = $headers->all('retry-after');
        if (count($values) !== 1) {
            return null;
        }
        $seconds = self::parse($values[0], $wallTime ?? time());
        $remaining = self::remaining($request, $options);

        return $seconds !== null && $seconds <= $maximum && is_finite($remaining) && $seconds < $remaining
            ? $seconds : null;
    }

    private static function parse(string $value, int $wallTime): ?int
    {
        $value = trim($value, " \t");
        if (preg_match('/^[0-9]+$/D', $value) === 1) {
            $digits = ltrim($value, '0');

            return strlen($digits) <= 3 ? (int) $digits : null;
        }
        $date = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('D, d M Y H:i:s \G\M\T') !== $value) {
            return null;
        }

        return max(0, $date->getTimestamp() - $wallTime);
    }
}
