<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client;

use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpCompressionPolicy;
use Infocyph\Runwire\Http\Internal\AcceptEncoding;
use Infocyph\Runwire\Http\Internal\ContentBodyTransfer;
use Infocyph\Runwire\Http\Internal\ResponseSemantics;
use Infocyph\Runwire\Network\Internal\ConnectionCallbackDispatcher;
use LogicException;
use RuntimeException;
use Throwable;

/** Owns consumption of one policy-selected representation returned by a pull exchange. */
final class ClientDecodedResponse
{
    private readonly ContentCoding $coding;

    private bool $consumed = false;

    /**
     * Select the validated wire representation before exposing decoded metadata.
     * The caller owns the response until this constructor succeeds.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        ClientRequest $request,
        private readonly ClientResponseInterface $response,
        private readonly HttpCompressionPolicy $policy,
    ) {
        $status = $response->status();
        $headers = $response->headers();
        $this->coding = ResponseSemantics::suppressesBody(strtoupper($request->method) === 'HEAD', $status)
            ? ContentCoding::IDENTITY
            : ContentCoding::fromHeaders($headers);

        if ($this->coding !== ContentCoding::IDENTITY
            && (!$policy->canDecode($this->coding) || $status === 206 || $headers->has('content-range')
                || !AcceptEncoding::permits($request->headers, $this->coding))) {
            throw new RuntimeException('The exchange did not authorize decoding this HTTP representation.');
        }
    }

    /**
     * Deliver bounded decoded slices and return trailers after integrity validation.
     * The consumer commits application data only after this method returns.
     * @param callable(string): void $consumer
     * @throws \Throwable
     */
    public function consume(CoroutineScope $scope, callable $consumer): ?Headers
    {
        if ($this->consumed) {
            throw new LogicException('Decoded HTTP body is single-use.');
        }
        $this->consumed = true;

        try {
            $trailers = ContentBodyTransfer::consume($scope, $this->response->body(), $this->coding, $this->policy, $consumer);

            return $trailers === null ? null : $this->decodedMetadata($trailers);
        } catch (Throwable $error) {
            ConnectionCallbackDispatcher::retire($error, $this->response->close(...));

            throw $error;
        }
    }

    /** Return headers that describe the bytes delivered to the decoded consumer. */
    public function headers(): Headers
    {
        return $this->decodedMetadata($this->wireHeaders());
    }

    /** Return the transport-validated representation metadata received from the peer. */
    public function wireHeaders(): Headers
    {
        return $this->response->headers();
    }

    private function decodedMetadata(Headers $headers): Headers
    {
        if ($this->coding === ContentCoding::IDENTITY) {
            return $headers;
        }

        return new Headers(array_values(array_filter(
            $headers->fields(),
            static fn(HeaderField $field): bool => !in_array($field->name, [
                'content-encoding', 'content-length', 'content-range', 'etag', 'content-digest', 'repr-digest',
                'digest', 'content-md5', 'trailer', 'accept-ranges',
            ], true),
        )));
    }
}
