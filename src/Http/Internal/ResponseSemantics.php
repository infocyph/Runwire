<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Headers;
use InvalidArgumentException;

/**
 * Centralizes protocol-independent final-response body semantics.
 */
final readonly class ResponseSemantics
{
    /**
     * Reject framing metadata that contradicts a content-free final response.
     * @throws \InvalidArgumentException
     */
    public static function assertContentLength(int $status, ?int $contentLength): void
    {
        if ($status === 205 && $contentLength !== null && $contentLength !== 0) {
            throw new InvalidArgumentException('HTTP 205 responses may declare only a zero Content-Length.');
        }
    }

    /**
     * Reject informational and invalid codes where the writer accepts one final response.
     * @throws \InvalidArgumentException
     */
    public static function assertFinalStatus(int $status): void
    {
        if ($status < 200 || $status > 599) {
            throw new InvalidArgumentException('Final HTTP response status must be between 200 and 599.');
        }
    }

    /**
     * Return one validated response Content-Length value when declared.
     * @throws \InvalidArgumentException
     */
    public static function contentLength(Headers $headers): ?int
    {
        $lengths = [];
        foreach ($headers->all('content-length') as $value) {
            $value = trim($value);
            if ($value === '' || preg_match('/^[0-9]+$/D', $value) !== 1) {
                throw new InvalidArgumentException('Invalid response Content-Length.');
            }

            $normalized = ltrim($value, '0');
            $normalized = $normalized === '' ? '0' : $normalized;
            $max = (string) PHP_INT_MAX;
            if (strlen($normalized) > strlen($max)
                || (strlen($normalized) === strlen($max) && strcmp($normalized, $max) > 0)) {
                throw new InvalidArgumentException('Response Content-Length exceeds platform integer range.');
            }

            $lengths[] = (int) $normalized;
        }

        if (count(array_unique($lengths, SORT_REGULAR)) > 1) {
            throw new InvalidArgumentException('Conflicting response Content-Length fields are forbidden.');
        }

        return $lengths[0] ?? null;
    }

    /** Return a nonempty reason phrase, including for application-defined final statuses. */
    public static function reasonPhrase(int $status): string
    {
        return match ($status) {
            200 => 'OK',
            201 => 'Created',
            202 => 'Accepted',
            204 => 'No Content',
            205 => 'Reset Content',
            206 => 'Partial Content',
            301 => 'Moved Permanently',
            302 => 'Found',
            304 => 'Not Modified',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            408 => 'Request Timeout',
            413 => 'Content Too Large',
            414 => 'URI Too Long',
            417 => 'Expectation Failed',
            419 => 'Page Expired',
            426 => 'Upgrade Required',
            429 => 'Too Many Requests',
            431 => 'Request Header Fields Too Large',
            500 => 'Internal Server Error',
            501 => 'Not Implemented',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            default => 'Status',
        };
    }


    /**
     * Determine whether HTTP semantics prohibit response content on the wire.
     */
    public static function suppressesBody(bool $headRequest, int $status): bool
    {
        return $headRequest || in_array($status, [204, 205, 304], true);
    }
}
