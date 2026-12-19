<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Internal\BodyReader;
use Infocyph\Runwire\Http\Internal\ContentEncoder;
use Infocyph\Runwire\Http\Internal\ContentEncoderFactory;
use Infocyph\Runwire\Http\Internal\ResponseDrainWaiter;
use Infocyph\Runwire\Http\Internal\ResponseSemantics;
use Infocyph\Runwire\Network\WriteResult;
use LogicException;
use RuntimeException;

/** Streams an explicitly eligible response through an existing native or hosted writer. */
final class HttpCompressedResponse
{
    /**
     * Negotiate and stream a response before any headers have been sent.
     * Pass eligibility only after classifying the complete representation as safe to compress.
     * @throws \Throwable
     */
    public static function send(
        CoroutineScope $scope,
        HttpRequest $request,
        ResponseWriterInterface $writer,
        RequestBodyInterface $body,
        HttpCompressionPolicy $policy,
        bool $eligible = false,
        int $status = 200,
        Headers $headers = new Headers(),
    ): void {
        $scope->cancellation()->throwIfCancelled();
        if ($writer->isStarted() || $writer->isEnded()) {
            throw new LogicException('HTTP compression requires an unstarted response writer.');
        }
        if ($headers->has('trailer')) {
            throw new LogicException('The response transfer contract cannot emit response trailers.');
        }
        ResponseSemantics::assertFinalStatus($status);

        if (ResponseSemantics::suppressesBody(strtoupper($request->method) === 'HEAD', $status)) {
            self::assertWrite($writer->start($status, $headers));
            self::assertWrite($writer->end());

            return;
        }

        $length = ResponseSemantics::contentLength($headers);
        $mayEncode = $eligible && self::eligible($request, $status, $headers);
        $coding = $headers->has('content-encoding') ? ContentCoding::IDENTITY : $policy->selectResponse($request->headers, $mayEncode, $length);
        if ($coding === null) {
            self::assertWrite($writer->start(406, self::vary(new Headers())));
            self::assertWrite($writer->end());

            return;
        }
        if ($mayEncode || !$headers->has('content-encoding')) {
            $headers = self::vary($headers);
        }
        $encoder = $coding === ContentCoding::IDENTITY ? null : ContentEncoderFactory::open($coding, $policy);
        if ($encoder !== null) {
            $fields = array_values(array_filter($headers->fields(), static fn(HeaderField $field): bool => $field->name !== 'content-length'));
            $fields[] = new HeaderField('content-encoding', $coding->value);
            $headers = new Headers($fields);
        }

        try {
            $start = $writer->start($status, $headers);
            self::assertWrite($start);
            $drain = null;
            if ($start->pressured()) {
                $drain = new ResponseDrainWaiter($writer);
                $drain->await($scope);
            }
            self::pump($scope, $writer, $body, $encoder, $length, $policy->maxWireBytes, $drain);
        } finally {
            $encoder?->close();
        }
    }

    /** @throws \RuntimeException */
    private static function assertWrite(WriteResult $result): void
    {
        if (!$result->accepted()) {
            throw new RuntimeException('HTTP representation write failed with state ' . $result->state->value . '.');
        }
    }

    private static function eligible(HttpRequest $request, int $status, Headers $headers): bool
    {
        if ($status !== 200 || $request->headers->has('authorization') || $request->headers->has('cookie') || $request->headers->has('range')) {
            return false;
        }
        foreach (['set-cookie', 'content-encoding', 'content-range', 'etag', 'content-digest', 'repr-digest', 'digest', 'content-md5', 'trailer', 'transfer-encoding'] as $field) {
            if ($headers->has($field)) {
                return false;
            }
        }
        foreach ([...$request->headers->all('cache-control'), ...$headers->all('cache-control')] as $field) {
            if (preg_match('/(?:^|,)[ \t]*(?:no-transform|private)[ \t]*(?:[,=]|$)/iD', $field) === 1) {
                return false;
            }
        }

        $types = $headers->all('content-type');
        if (count($types) !== 1) {
            return false;
        }
        $type = strtolower(trim(explode(';', $types[0], 2)[0]));

        return str_starts_with($type, 'text/') || in_array($type, ['application/json', 'application/javascript', 'application/xml', 'image/svg+xml'], true);
    }

    /** @throws \Throwable */
    private static function pump(
        CoroutineScope $scope,
        ResponseWriterInterface $writer,
        RequestBodyInterface $body,
        ?ContentEncoder $encoder,
        ?int $length,
        int $remainingWire,
        ?ResponseDrainWaiter $drain,
    ): void {
        $reader = new BodyReader($scope, $body);
        $reader->closeWhen($writer);
        $turn = 0;

        while (($bytes = $reader->read(ContentEncoder::MAX_INPUT_SLICE)) !== null) {
            if ($length !== null && ($length -= strlen($bytes)) < 0) {
                throw new RuntimeException('HTTP representation exceeded its declared Content-Length.');
            }
            $wire = $encoder?->push($bytes) ?? $bytes;
            $remainingWire -= strlen($wire);
            if ($remainingWire < 0) {
                throw new RuntimeException('HTTP representation exceeded its wire budget.');
            }
            $result = $writer->write($wire);
            self::assertWrite($result);
            if ($result->pressured()) {
                ($drain ??= new ResponseDrainWaiter($writer))->await($scope);
                $turn = 0;
            } elseif (++$turn >= 8) {
                $scope->yieldNow();
                $turn = 0;
            }
        }
        if ($length !== null && $length !== 0) {
            throw new RuntimeException('HTTP representation ended before its declared Content-Length.');
        }

        self::assertWrite($writer->end($encoder?->push('', final: true) ?? ''));
    }

    /** @throws \InvalidArgumentException */
    private static function vary(Headers $headers): Headers
    {
        foreach ($headers->all('vary') as $value) {
            $names = array_map(trim(...), explode(',', strtolower($value)));
            if (in_array('*', $names, true) || in_array('accept-encoding', $names, true)) {
                return $headers;
            }
        }
        $fields = $headers->fields();
        $fields[] = new HeaderField('vary', 'Accept-Encoding');

        return new Headers($fields);
    }
}
