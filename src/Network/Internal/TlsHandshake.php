<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\TlsOptions;
use InvalidArgumentException;
use Throwable;

/**
 * Drives a non-blocking server-side TLS handshake on the event loop.
 */
final class TlsHandshake
{
    private bool $finished = false;

    private ?TlsHandshakeReadiness $readiness = null;

    /** @var resource|null */
    private mixed $stream;

    /**
     * @param resource $stream
     * @param Closure(resource, ?string): void $onSuccess
     * @param Closure(): void $onFailure
     */
    private function __construct(
        private readonly LoopInterface $loop,
        mixed $stream,
        private readonly TlsOptions $options,
        private readonly Closure $onSuccess,
        private readonly Closure $onFailure,
    ) {
        $this->stream = $stream;
    }

    /**
     * @param callable(resource, ?string): void $onSuccess
     * @param callable(): void $onFailure
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public static function start(
        LoopInterface $loop,
        mixed $stream,
        TlsOptions $options,
        callable $onSuccess,
        callable $onFailure,
    ): self {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('TLS handshake requires a live stream resource.');
        }
        $successClosure = Closure::fromCallable($onSuccess);
        $failureClosure = Closure::fromCallable($onFailure);

        $handshake = new self(
            $loop,
            $stream,
            $options,
            $successClosure,
            $failureClosure,
        );

        try {
            $loop->defer(function () use ($handshake): void {
                $handshake->begin();
            });
        } catch (Throwable $error) {
            fclose($stream);

            throw $error;
        }

        return $handshake;
    }

    /**
     * Cancels the handshake and triggers failure cleanup if it is still active.
     * @throws \Throwable
     */
    public function cancel(): void
    {
        if (!$this->finished) {
            $this->fail();

            return;
        }
        $this->retireReadiness();
    }

    /** @param resource $stream */
    private function acceptsCertificate(mixed $stream): bool
    {
        if (!$this->options->requireClientCertificate) {
            return true;
        }
        $ssl = stream_context_get_options($stream)['ssl'] ?? null;
        $certificate = is_array($ssl) ? ($ssl['peer_certificate'] ?? null) : null;

        return $certificate instanceof \OpenSSLCertificate;
    }

    /** @throws \Throwable */
    private function attempt(): void
    {
        $stream = $this->stream;
        if ($this->finished || !is_resource($stream)) {
            return;
        }
        $result = $this->enableCrypto($stream);
        if ($result === 0) {
            return;
        }
        if ($result === false) {
            $this->fail();

            return;
        }

        if (!$this->acceptsCertificate($stream)) {
            $this->fail();

            return;
        }

        $meta = stream_get_meta_data($stream);
        /** @var array<string, mixed>|null $crypto Native TLS metadata can include negotiated ALPN. */
        $crypto = $meta['crypto'] ?? null;
        $protocol = null;
        if (is_array($crypto) && array_key_exists('alpn_protocol', $crypto)) {
            $protocol = $crypto['alpn_protocol'];
        }

        if (is_string($protocol) && !in_array($protocol, $this->options->alpnProtocols, true)) {
            $this->fail();

            return;
        }

        try {
            $this->retireReadiness();
        } catch (Throwable $error) {
            $this->fail($error);

            return;
        }
        $this->finished = true;
        $this->stream = null;
        ($this->onSuccess)($stream, is_string($protocol) ? $protocol : null);
    }

    /**
     * @throws \Throwable
     */
    private function begin(): void
    {
        $stream = $this->stream;
        if ($this->finished || !is_resource($stream)) {
            return;
        }
        if (!stream_set_blocking($stream, false)) {
            $this->fail();

            return;
        }
        $this->readiness = new TlsHandshakeReadiness($this->loop);

        try {
            $this->readiness->start(
                $stream,
                $this->options->handshakeTimeoutSeconds,
                fn() => $this->attempt(),
                fn() => $this->fail(),
                false,
            );
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    /**
     * Keep peer-triggered OpenSSL warnings inside this native handshake.
     * @param resource $stream
     */
    private function enableCrypto(mixed $stream): bool|int
    {
        $warning = false;
        set_error_handler(static function (int $severity) use (&$warning): bool {
            if ($severity !== E_WARNING) {
                return false;
            }
            $warning = true;

            return true;
        });
        try {
            $result = stream_socket_enable_crypto($stream, true, $this->options->method());
        } finally {
            restore_error_handler();
        }

        return $warning ? false : $result;
    }

    /** @throws \Throwable */
    private function fail(?Throwable $primary = null): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $stream = $this->stream;
        $this->stream = null;
        $failure = ConnectionCallbackDispatcher::retire($primary, $this->retireReadiness(...));
        if (is_resource($stream)) {
            fclose($stream);
        }
        if ($failure !== null) {
            ConnectionCallbackDispatcher::retire($failure, $this->retireReadiness(...));
        }
        $failure = ConnectionCallbackDispatcher::retire($failure, $this->onFailure);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @throws \Throwable */
    private function retireReadiness(): void
    {
        $this->readiness?->close();
        $this->readiness = null;
    }
}
