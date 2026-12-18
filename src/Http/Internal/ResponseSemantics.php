<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Headers;
use InvalidArgumentException;
use OverflowException;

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
     * Validate a bounded provisional response before final-response admission.
     * @throws \RuntimeException
     */
    public static function assertInformational(int $status, Headers $headers, bool $endStream, int $count): void
    {
        if ($status < 100 || $status >= 200 || $status === 101 || $endStream || $headers->has('content-length') || $headers->has('transfer-encoding')) {
            throw new \RuntimeException('Informational HTTP response cannot switch protocols, end the stream or declare framing.');
        }
        if ($count > 16) {
            throw new \RuntimeException('HTTP informational response budget exceeded.');
        }
    }

    /**
     * Return one validated response Content-Length value when declared.
     * @throws \InvalidArgumentException
     */
    public static function contentLength(Headers $headers): ?int
    {
        $length = null;
        foreach ($headers->fields() as $field) {
            if ($field->name === 'content-length') {
                $length = self::mergeContentLength($length, $field->value);
            }
        }

        return $length;
    }

    /**
     * Validate and fold one field into the shared response framing decision.
     * @throws \InvalidArgumentException
     */
    public static function mergeContentLength(?int $length, string $value): int
    {
        try {
            $parsed = ContentLengthParser::parse($value);
        } catch (OverflowException $error) {
            throw new InvalidArgumentException('Response Content-Length exceeds platform integer range.', 0, $error);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('Invalid response Content-Length.', 0, $error);
        }
        if ($length !== null && $length !== $parsed) {
            throw new InvalidArgumentException('Conflicting response Content-Length fields are forbidden.');
        }

        return $parsed;
    }

    /** Return a nonempty reason phrase, including for application-defined final statuses. */
    public static function reasonPhrase(int $status): string
    {
        return match ($status) {
            100 => 'Continue',
            102 => 'Processing',
            103 => 'Early Hints',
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
