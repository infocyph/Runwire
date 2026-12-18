<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Host;

use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\RuntimeApplicationInterface;
use RuntimeException;

/**
 * Creates response writers backed by PHP's native response APIs and output stream.
 */
final class NativePhpResponseWriterFactory
{
    /**
     * Creates a bounded native PHP response writer for the request method.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function create(string $method, int $maxBodyBytes, ?RequestContext $requestContext = null): CallbackResponseWriter
    {
        $output = self::openOutput();

        try {
            return $this->writer($output, $method, $maxBodyBytes, $requestContext);
        } catch (\Throwable $error) {
            fclose($output);

            throw $error;
        }
    }

    /**
     * Dispatch a native PHP host request with scoped transport-abort observation.
     * @throws \Throwable
     */
    public function dispatch(RuntimeApplicationInterface $application, HttpRequest $request, int $maxBodyBytes): void
    {
        $previous = ignore_user_abort(true);
        $output = null;

        try {
            $output = self::openOutput();
            $writer = $this->writer($output, $request->method, $maxBodyBytes, $request->context);
            $application->handle($request, $writer, completeResponse: true);
        } finally {
            try {
                if (is_resource($output)) {
                    fclose($output);
                }
            } finally {
                ignore_user_abort($previous !== 0);
            }
        }
    }

    /**
     * @return resource
     * @throws \RuntimeException
     */
    private static function openOutput(): mixed
    {
        $output = fopen('php://output', 'wb');
        if (!is_resource($output)) {
            throw new RuntimeException('Unable to open the host response output stream.');
        }

        return $output;
    }

    /**
     * Only immutable HeaderField instances that passed constructor validation
     * can reach this sink. Names cannot contain separators and values cannot
     * contain CR, LF, NUL or other forbidden control bytes.
     */
    private static function validatedHeaderLine(HeaderField $field): string
    {
        return $field->name . ': ' . $field->value;
    }

    /**
     * @param resource $output
     * @throws \RuntimeException
     */
    private static function writeChunk(mixed $output, string $chunk, bool $observeAbort): void
    {
        while ($chunk !== '') {
            $written = fwrite($output, $chunk);
            if ($observeAbort && connection_aborted() !== 0) {
                fclose($output);

                throw new CancelledException(CancellationReason::TRANSPORT_CANCELLED);
            }
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to write the complete host response body.');
            }
            $chunk = substr($chunk, $written);
        }
    }

    /**
     * @param resource $output
     * @throws \InvalidArgumentException
     */
    private function writer(mixed $output, string $method, int $maxBodyBytes, ?RequestContext $requestContext): CallbackResponseWriter
    {
        $observeAbort = $requestContext !== null;

        return new CallbackResponseWriter(
            static function (int $status, Headers $headers): void {
                http_response_code($status);
                foreach ($headers->fields() as $field) {
                    header(self::validatedHeaderLine($field), false);
                }
            },
            static function (string $chunk) use ($output, $observeAbort): void {
                self::writeChunk($output, $chunk, $observeAbort);
            },
            static function () use ($output, $observeAbort): void {
                fclose($output);
                if ($observeAbort && connection_aborted() !== 0) {
                    throw new CancelledException(CancellationReason::TRANSPORT_CANCELLED);
                }
            },
            $maxBodyBytes,
            $method === 'HEAD',
            $requestContext,
        );
    }
}
