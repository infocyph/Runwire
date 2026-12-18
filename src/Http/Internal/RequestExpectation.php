<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Headers;

/** @internal Shared HTTP request expectation admission. */
final readonly class RequestExpectation
{
    /**
     * Return 0 for no expectation, 100 for Continue, or 417 for unsupported expectations.
     */
    public static function status(Headers $headers): int
    {
        $values = $headers->all('expect');
        if ($values === []) {
            return 0;
        }

        return count($values) === 1 && strtolower(trim($values[0], " \t")) === '100-continue' ? 100 : 417;
    }
}
