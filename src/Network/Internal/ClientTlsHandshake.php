<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network\Internal;

use Closure;
use Infocyph\Runwire\Loop\LoopInterface;
use Infocyph\Runwire\Network\TlsClientOptions;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** @internal Drives verified client TLS over an already-connected raw TCP stream. */
final class ClientTlsHandshake
{
    private bool $finished = false;

    private ?TlsHandshakeReadiness $readiness = null;

    /** @var resource|closed-resource|null */
    private mixed $stream;

    /**
     * @param resource $stream
     * @param Closure(?string):void $onSuccess
     * @param Closure(Throwable):void $onFailure
     */
    private function __construct(
        private readonly LoopInterface $loop,
        mixed $stream,
        private readonly TlsClientOptions $policy,
        private readonly Closure $onSuccess,
        private readonly Closure $onFailure,
    ) {
        $this->stream = $stream;
    }

    /**
     * Start the handshake without blocking or taking socket-close ownership.
     *
     * @param callable(?string):void $onSuccess
     * @param callable(Throwable):void $onFailure
     * @throws \InvalidArgumentException
     */
    public static function start(
        LoopInterface $loop,
        mixed $stream,
        TlsClientOptions $policy,
        callable $onSuccess,
        callable $onFailure,
    ): self {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('Client TLS requires a live connected TCP stream.');
        }
        $self = new self(
            $loop,
            $stream,
            $policy,
            Closure::fromCallable($onSuccess),
            Closure::fromCallable($onFailure),
        );
        $loop->defer(static function () use ($self): void {
            $self->begin();
        });

        return $self;
    }

    /**
     * Cancel readiness watchers without transferring or closing socket ownership.
     * @throws \Throwable
     */
    public function cancel(): void
    {
        $this->finish();
    }

    /**
     * Apply native stream configuration without assuming the optional extension succeeded.
     * @param resource $stream
     */
    private static function configureContextOption(mixed $stream, string $key, mixed $value): bool
    {
        return stream_context_set_option($stream, 'ssl', $key, $value);
    }

    /** Report the warning recorded by the extension's error handler, if any. */
    private static function warningOrDefault(?string $warning): string
    {
        return $warning ?? 'TLS peer verification or handshake failed.';
    }

    /**
     * The TLS warning handler may replace the nullable warning during crypto negotiation.
     */
    private function attempt(): void
    {
        $stream = $this->stream;
        if ($this->finished || !is_resource($stream)) {
            return;
        }
        $warning = null;
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            if ($level === E_WARNING) {
                $warning = $message;

                return true;
            }

            return false;
        });

        try {
            $result = stream_socket_enable_crypto($stream, true, $this->policy->method());
        } catch (Throwable $error) {
            $this->fail($error);

            return;
        } finally {
            restore_error_handler();
        }
        if ($result === 0) {
            return;
        }
        if ($result === false) {
            $this->fail(new RuntimeException(self::warningOrDefault($warning)));

            return;
        }

        try {
            $alpn = $this->verifiedProtocol($stream);
            $this->retireReadiness();
        } catch (Throwable $error) {
            $this->fail($error);

            return;
        }
        $this->finished = true;
        $this->stream = null;
        ($this->onSuccess)($alpn);
    }

    /**
     * The SSL context setter can fail for an extension-provided resource.
     */
    private function begin(): void
    {
        $stream = $this->stream;
        if ($this->finished || !is_resource($stream)) {
            return;
        }

        try {
            $options = $this->policy->context();
            foreach ($options as $key => $value) {
                if (!self::configureContextOption($stream, $key, $value)) {
                    throw new RuntimeException('Unable to configure verified outbound TLS stream.');
                }
            }
            if (!stream_set_blocking($stream, false)) {
                throw new RuntimeException('TLS requires nonblocking stream mode.');
            }
            $this->readiness = new TlsHandshakeReadiness($this->loop);
            $this->readiness->start(
                $stream,
                $this->policy->handshakeTimeoutSeconds,
                fn() => $this->attempt(),
                fn() => $this->fail(new RuntimeException('Outbound TLS handshake timeout.')),
                true,
            );
            $this->attempt();
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    private function fail(Throwable $error): void
    {
        if ($this->finished) {
            return;
        }

        $this->finished = true;
        $this->stream = null;
        ConnectionCallbackDispatcher::retire($error, $this->retireReadiness(...));

        try {
            ($this->onFailure)($error);
        } finally {
            ConnectionCallbackDispatcher::retire($error, $this->retireReadiness(...));
        }
    }

    /** @throws \Throwable */
    private function finish(): void
    {
        $this->finished = true;
        $this->stream = null;
        $this->retireReadiness();
    }

    /** @throws \Throwable */
    private function retireReadiness(): void
    {
        $this->readiness?->close();
        $this->readiness = null;
    }

    /**
     * @param resource $stream
     * @throws \RuntimeException
     */
    private function verifiedProtocol(mixed $stream): ?string
    {
        $ssl = stream_context_get_options($stream)['ssl'] ?? null;
        $certificate = is_array($ssl) ? ($ssl['peer_certificate'] ?? null) : null;
        if (!$certificate instanceof \OpenSSLCertificate) {
            throw new RuntimeException('Verified TLS handshake did not expose its peer certificate.');
        }

        $meta = stream_get_meta_data($stream);
        /** @var array<string, mixed>|null $crypto Native TLS metadata can include negotiated ALPN. */
        $crypto = $meta['crypto'] ?? null;
        $alpn = null;
        if (is_array($crypto) && array_key_exists('alpn_protocol', $crypto)) {
            $alpn = $crypto['alpn_protocol'];
        }

        if (is_string($alpn) && !in_array($alpn, $this->policy->alpnProtocols, true)) {
            throw new RuntimeException('TLS negotiated an unoffered ALPN protocol.');
        }


        return is_string($alpn) ? $alpn : null;
    }
}
