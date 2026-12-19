<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Client\Internal;

use Infocyph\Runwire\Http\HeaderField;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\Http2\Enum\ErrorCode;
use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Frame;
use Infocyph\Runwire\Http\Http2\FrameWriter;
use Infocyph\Runwire\Http\Http2\Hpack\Encoder;
use Infocyph\Runwire\Http\Http2\Http2Connection;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Http\Http2\PeerSettings;
use Infocyph\Runwire\Http\Internal\AuthorityValidator;
use Infocyph\Runwire\Http\Internal\TrailerFieldPolicy;
use InvalidArgumentException;
use RuntimeException;

/**
 * @internal Minimal H2 outbound preface, peer SETTINGS and HEADERS bootstrap.
 *
 * This is not a multiplexed HTTP/2 client: the caller still needs verified
 * ALPN, flow control, CONTINUATION, stream lifecycle and GOAWAY ownership.
 */
final class Http2ClientHandshake
{
    private readonly Encoder $encoder;

    private readonly PeerSettings $peerSettings;

    private bool $closed = false;

    private bool $extendedConnect = false;

    private int $lastIssuedStreamId = 0;

    private ?int $peerGoAwayErrorCode = null;

    private ?int $peerGoAwayLastStreamId = null;

    private bool $receivedSettings = false;

    private bool $requestSent = false;

    private bool $started = false;

    /**
     * Prepare one new connection-scoped outbound HTTP/2 handshake owner.
     * @throws \InvalidArgumentException
     */
    public function __construct()
    {
        $this->encoder = new Encoder();
        $this->peerSettings = new PeerSettings();
    }

    /**
     * Preserve the initial one-shot request contract for the existing client.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function firstRequest(string $method, string $scheme, string $authority, string $path, ?Headers $headers = null): string
    {
        if ($this->requestSent) {
            throw new RuntimeException('HTTP/2 request must be a valid bodyless HTTPS request on a verified connection.');
        }
        $wire = $this->requestOnStream(1, $method, $scheme, $authority, $path, $headers);
        $this->requestSent = true;

        return $wire;
    }

    /** Return the peer's terminal GOAWAY error code without exposing debug bytes. */
    public function peerGoAwayErrorCode(): ?int
    {
        return $this->peerGoAwayErrorCode;
    }

    /** Expose the last stream ID reported by the peer's terminal GOAWAY. */
    public function peerGoAwayLastStreamId(): ?int
    {
        return $this->peerGoAwayLastStreamId;
    }

    /** Current peer stream send-window baseline. */
    public function peerInitialWindow(): int
    {
        return $this->peerSettings->initialWindowSize;
    }

    /** Maximum concurrent stream slots advertised by the peer; null means unspecified. */
    public function peerMaxConcurrentStreams(): ?int
    {
        return $this->peerSettings->maxConcurrentStreams;
    }

    /** Report whether peer SETTINGS were validated before request dispatch. */
    public function ready(): bool
    {
        return $this->receivedSettings && !$this->closed;
    }

    /**
     * Accept only bounded connection control frames and return wire ACK, if any.
     * @throws \RuntimeException
     */
    public function receive(Frame $frame): string
    {
        if (!$this->started) {
            throw new RuntimeException('HTTP/2 client handshake is not active.');
        }
        if (!$this->receivedSettings && ($frame->knownType() !== FrameType::SETTINGS || $frame->hasFlag(0x1))) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 server must send SETTINGS as its first frame.');
        }

        return match ($frame->knownType()) {
            FrameType::SETTINGS => $this->settings($frame),
            FrameType::PING => $this->ping($frame),
            FrameType::GOAWAY => $this->goaway($frame),
            FrameType::WINDOW_UPDATE => $this->windowUpdate($frame),
            null => '', // RFC 9113: ignore unrecognized extension frame types.
            default => throw new RuntimeException('HTTP/2 bootstrap accepts connection control frames only.'),
        };
    }

    /**
     * Encode one conservative request on a strictly increasing odd client ID.
     * The connected transport owner must still enforce active stream slots.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function requestOnStream(
        int $streamId,
        string $method,
        string $scheme,
        string $authority,
        string $path,
        ?Headers $headers = null,
    ): string {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            throw new RuntimeException('HTTP/2 request must be a valid bodyless HTTPS request on a verified connection.');
        }

        return $this->encodeRequest($streamId, $method, $scheme, $authority, $path, $headers, false);
    }

    /** Whether GOAWAY or an unpublished HPACK block permanently retired admission. */
    public function retiring(): bool
    {
        return $this->closed;
    }

    /**
     * Return the exact H2 client connection preface and first SETTINGS.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function start(): string
    {
        if ($this->started) {
            throw new RuntimeException('HTTP/2 client preface may be emitted once only.');
        }
        $this->started = true;

        return Http2Connection::CLIENT_PREFACE
            . FrameWriter::encode(FrameWriter::settings([PeerSettings::ENABLE_PUSH => 0]));
    }

    /**
     * End an upload with DATA or trailing HEADERS using the same HPACK owner.
     * @throws \Throwable
     */
    public function uploadEnd(int $stream, ?Headers $trailers): string
    {
        $fields = $trailers?->fields() ?? [];
        if ($fields === []) {
            return FrameWriter::encode(new Frame(FrameType::DATA->value, 0x1, $stream, ''));
        }
        $list = [];
        $size = 0;
        foreach ($fields as $field) {
            $size += strlen($field->name) + strlen($field->value) + 32;
            if (count($list) >= 100 || $size > 8_192 || !TrailerFieldPolicy::allows($field->name)) {
                throw new InvalidArgumentException('HTTP/2 upload trailer limit or field policy violated.');
            }
            $list[] = [$field->name, $field->value];
        }

        try {
            return FrameWriter::encode(new Frame(FrameType::HEADERS->value, 0x5, $stream, $this->encoder->encode($list)));
        } catch (\Throwable) {
            throw new ConnectionError(ErrorCode::INTERNAL_ERROR, 'Unable to publish HTTP/2 upload trailers after HPACK advancement.');
        }
    }

    /**
     * Open a streaming upload without END_STREAM on the initial HEADERS.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function uploadRequestOnStream(int $streamId, string $method, string $scheme, string $authority, string $path, Headers $headers): string
    {
        if ($method === 'CONNECT' || preg_match("/^[!#$%&'*+.^_\x60|~0-9A-Za-z-]+$/D", $method) !== 1) {
            throw new InvalidArgumentException('Unsupported HTTP/2 upload method.');
        }

        return $this->encodeRequest($streamId, $method, $scheme, $authority, $path, $headers, true);
    }

    /** Report RFC 8441 support confirmed by the peer's SETTINGS. */
    public function webSocketConnectAvailable(): bool
    {
        return $this->ready() && $this->extendedConnect;
    }

    /**
     * Open a WebSocket CONNECT stream on a peer that advertised RFC 8441.
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function webSocketRequestOnStream(int $streamId, string $authority, string $path, Headers $headers): string
    {
        if (!$this->webSocketConnectAvailable()) {
            throw new RuntimeException('HTTP/2 peer has not enabled extended CONNECT.');
        }

        return $this->encodeRequest($streamId, 'CONNECT', 'https', $authority, $path, $headers, true, 'websocket');
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function encodeRequest(
        int $streamId,
        string $method,
        string $scheme,
        string $authority,
        string $path,
        ?Headers $headers,
        bool $upload,
        ?string $extendedProtocol = null,
    ): string {
        if (!$this->receivedSettings || $this->closed
            || $streamId < 1 || $streamId > 0x7FFF_FFFF
            || $streamId % 2 === 0 || $streamId <= $this->lastIssuedStreamId
            || $scheme !== 'https' || $authority === '' || $path === ''
            || !str_starts_with($path, '/')
            || str_contains($authority, '@') || str_contains($authority, '/')
            || preg_match('/[\\x00-\\x20\\x7F]/', $authority . $path) === 1) {
            throw new RuntimeException('HTTP/2 request must be a valid bodyless HTTPS request on a verified connection.');
        }

        $block = $this->encoder->encode($this->requestHeaders($method, $scheme, $authority, $path, $headers, $upload, $extendedProtocol));
        if (strlen($block) > min($this->peerSettings->maxFrameSize, 16_384)) {
            // The encoder has advanced without publishing this block. Drain
            // accepted responses, but never issue another request on this encoder.
            $this->closed = true;

            throw new RuntimeException('HTTP/2 request HEADERS exceeds the supported single-frame bound.');
        }
        $this->lastIssuedStreamId = $streamId;

        return FrameWriter::encode(new Frame(FrameType::HEADERS->value, $upload ? 0x4 : 0x5, $streamId, $block));
    }

    /**
     * @throws \RuntimeException
     */
    private function goaway(Frame $frame): string
    {
        if ($frame->streamId !== 0 || $frame->flags !== 0 || strlen($frame->payload) < 8) {
            throw new RuntimeException('HTTP/2 GOAWAY must contain the last stream and error.');
        }
        $last = unpack('Nlast', substr($frame->payload, 0, 4));
        $error = unpack('Nerror', substr($frame->payload, 4, 4));
        $lastId = is_array($last) ? ($last['last'] ?? null) : null;
        $errorCode = is_array($error) ? ($error['error'] ?? null) : null;
        if (!is_int($lastId) || !is_int($errorCode)) {
            throw new RuntimeException('HTTP/2 GOAWAY has invalid stream or error fields.');
        }
        $lastId &= 0x7FFF_FFFF;
        if ($this->peerGoAwayLastStreamId !== null && $lastId > $this->peerGoAwayLastStreamId) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 GOAWAY last stream ID cannot increase.');
        }
        $this->peerGoAwayLastStreamId = $lastId;
        $this->peerGoAwayErrorCode = $errorCode;
        $this->closed = true;

        return '';
    }

    /**
     * @throws \RuntimeException
     */
    private function ping(Frame $frame): string
    {
        if ($frame->streamId !== 0 || ($frame->flags & ~0x1) !== 0 || strlen($frame->payload) !== 8) {
            throw new RuntimeException('HTTP/2 PING must carry exactly eight bytes on stream zero.');
        }

        return $frame->hasFlag(0x1)
            ? ''
            : FrameWriter::encode(new Frame(FrameType::PING->value, 0x1, 0, $frame->payload));
    }

    /**
     * @return list<array{0:string,1:string}>
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function requestHeaders(
        string $method,
        string $scheme,
        string $authority,
        string $path,
        ?Headers $headers,
        bool $upload,
        ?string $extendedProtocol,
    ): array {
        $fields = [
            [':method', $method],
            [':scheme', $scheme],
            [':authority', $authority],
            [':path', $path],
        ];
        $normalizedAuthority = null;
        if ($extendedProtocol !== null) {
            $fields[] = [':protocol', $extendedProtocol];
        }
        foreach ($headers?->fields() ?? [] as $field) {
            if ($field->name === 'host') {
                $normalizedAuthority ??= AuthorityValidator::normalize($authority, $scheme);
                if (AuthorityValidator::normalize(trim($field->value, " \t"), $scheme) !== $normalizedAuthority) {
                    throw new InvalidArgumentException('HTTP/2 Host header must match the verified request authority.');
                }

                continue;
            }
            $this->validateRequestField($field, $upload);
            $fields[] = [$field->name, $field->value];
        }

        return $fields;
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function settings(Frame $frame): string
    {
        if ($frame->streamId !== 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 SETTINGS must use stream zero.');
        }
        $length = strlen($frame->payload);
        if ($frame->hasFlag(0x1)) {
            if ($length !== 0) {
                throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 SETTINGS ACK must be empty.');
            }

            return '';
        }
        if ($length % 6 !== 0) {
            throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'HTTP/2 SETTINGS payload is not a multiple of six.');
        }
        // RFC 9113 §6.5.2: a server may advertise ENABLE_PUSH=0, never a nonzero value.
        for ($offset = 0; $offset < $length; $offset += 6) {
            /** @var array{identifier: int, value: int}|false $setting */
            $setting = unpack('nidentifier/Nvalue', $frame->payload, $offset);
            if ($setting === false) {
                throw new ConnectionError(ErrorCode::FRAME_SIZE_ERROR, 'Unable to decode HTTP/2 setting.');
            }
            $this->validateServerSetting($setting['identifier'], $setting['value']);
        }
        $this->peerSettings->apply($frame->payload);
        $this->encoder->setPeerMaxDynamicTableBytes(min(4_096, $this->peerSettings->headerTableSize));
        $this->receivedSettings = true;

        return FrameWriter::encode(FrameWriter::settings([], true));
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function validateRequestField(HeaderField $field, bool $upload): void
    {
        if (in_array($field->name, [
            'connection', 'keep-alive', 'proxy-connection', 'proxy-authorization',
            'transfer-encoding', 'upgrade', 'te',
        ], true)) {
            throw new RuntimeException('HTTP/2 request has forbidden connection-specific headers.');
        }
        if ($field->name === 'content-length' && $upload) {
            throw new InvalidArgumentException('HTTP/2 streaming upload framing is owned by the serializer.');
        }
        if ($field->name === 'content-length' && trim($field->value) !== '0') {
            throw new InvalidArgumentException('Nonzero Content-Length cannot be used without an upload body.');
        }
    }

    /** @throws \Infocyph\Runwire\Http\Http2\Internal\ConnectionError */
    private function validateServerSetting(int $identifier, int $value): void
    {
        if ($identifier === PeerSettings::ENABLE_PUSH && $value !== 0) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 server ENABLE_PUSH must be zero.');
        }
        if ($identifier !== PeerSettings::ENABLE_CONNECT_PROTOCOL) {
            return;
        }
        if ($value > 1 || ($value === 0 && $this->extendedConnect)) {
            throw new ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Invalid HTTP/2 extended CONNECT capability transition.');
        }
        $this->extendedConnect = $value === 1;
    }

    /**
     * @throws \RuntimeException
     */
    private function windowUpdate(Frame $frame): string
    {
        if ($frame->streamId !== 0 || $frame->flags !== 0 || strlen($frame->payload) !== 4) {
            throw new RuntimeException('HTTP/2 connection WINDOW_UPDATE must contain four bytes on stream zero.');
        }
        $decoded = unpack('Nincrement', $frame->payload);
        $increment = $decoded['increment'] ?? null;
        if (!is_int($increment) || ($increment & 0x7FFF_FFFF) === 0) {
            throw new RuntimeException('HTTP/2 connection WINDOW_UPDATE increment cannot be zero.');
        }

        // The session-scoped upload owner applies validated connection credit.
        return '';
    }
}
