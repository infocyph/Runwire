<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Network;

use InvalidArgumentException;
use RuntimeException;

/**
 * Secure outbound TLS policy, deliberately separate from server identity options.
 *
 * Peer chain and hostname verification are mandatory. OpenSSL is optional
 * for plain TCP, but required explicitly whenever this policy is applied.
 */
final readonly class TlsClientOptions
{
    /**
     * @param list<string> $alpnProtocols
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $peerName,
        public ?string $caFile = null,
        public ?string $caPath = null,
        public array $alpnProtocols = ['h2', 'http/1.1'],
        public float $handshakeTimeoutSeconds = 10.0,
        public ?string $clientCertificate = null,
        public ?string $clientPrivateKey = null,
        public ?string $clientPassphrase = null,
    ) {
        self::validateIdentity($peerName, $caFile, $caPath);
        self::validateClientIdentity($clientCertificate, $clientPrivateKey, $clientPassphrase);
        self::validateProtocols($alpnProtocols);
        if (!is_finite($handshakeTimeoutSeconds) || $handshakeTimeoutSeconds <= 0) {
            throw new InvalidArgumentException('Client TLS handshake timeout must be finite and positive.');
        }
    }

    /**
     * Secure stream context: no opt-out of peer or hostname verification.
     *
     * @return array<string, bool|int|string>
     * @throws \RuntimeException
     */
    public function context(): array
    {
        if (!extension_loaded('openssl') || !function_exists('stream_socket_enable_crypto')) {
            throw new RuntimeException('Client TLS requires ext-openssl and available crypto primitives; no plaintext downgrade is allowed.');
        }

        $options = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $this->peerName,
            'SNI_enabled' => true,
            'SNI_server_name' => $this->peerName,
            'allow_self_signed' => false,
            'capture_peer_cert' => true,
            'disable_compression' => true,
            'verify_depth' => 8,
            'crypto_method' => $this->method(),
        ];
        if ($this->caFile !== null) {
            $options['cafile'] = $this->caFile;
        }
        if ($this->caPath !== null) {
            $options['capath'] = $this->caPath;
        }
        if ($this->alpnProtocols !== []) {
            $options['alpn_protocols'] = implode(',', $this->alpnProtocols);
        }
        if ($this->clientCertificate !== null) {
            $certificate = realpath($this->clientCertificate);
            $options['local_cert'] = $certificate === false ? $this->clientCertificate : $certificate;
        }
        if ($this->clientPrivateKey !== null) {
            $privateKey = realpath($this->clientPrivateKey);
            $options['local_pk'] = $privateKey === false ? $this->clientPrivateKey : $privateKey;
        }
        if ($this->clientPassphrase !== null) {
            $options['passphrase'] = $this->clientPassphrase;
        }

        return $options;
    }

    /**
     * Accept TLS 1.2 and 1.3 client methods only, never legacy SSL methods.
     * @throws \RuntimeException
     */
    public function method(): int
    {
        if (!defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')
            || !defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            throw new RuntimeException('TLS 1.2/1.3 OpenSSL crypto methods are unavailable.');
        }

        return STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validateClientIdentity(
        ?string $certificate,
        ?string $privateKey,
        ?string $passphrase,
    ): void {
        if ($certificate === null && ($privateKey !== null || $passphrase !== null)) {
            throw new InvalidArgumentException('Client TLS identity must include a certificate.');
        }
        if ($certificate !== null && ($certificate === '' || !is_file($certificate))) {
            throw new InvalidArgumentException('Client TLS certificate must exist.');
        }
        if ($privateKey !== null && ($privateKey === '' || !is_file($privateKey))) {
            throw new InvalidArgumentException('Client TLS private key must exist.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validateIdentity(string $peerName, ?string $caFile, ?string $caPath): void
    {
        if (strlen($peerName) > 253
            || (filter_var($peerName, FILTER_VALIDATE_IP) === false
                && filter_var($peerName, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false)) {
            throw new InvalidArgumentException('Client TLS peer hostname must be nonempty and valid.');
        }
        if ($caFile !== null && ($caFile === '' || !is_file($caFile))) {
            throw new InvalidArgumentException('Client TLS CA file must exist.');
        }
        if ($caPath !== null && ($caPath === '' || !is_dir($caPath))) {
            throw new InvalidArgumentException('Client TLS CA directory must exist.');
        }
    }

    /**
     * @param list<string> $alpnProtocols
     * @throws \InvalidArgumentException
     */
    private static function validateProtocols(array $alpnProtocols): void
    {
        foreach ($alpnProtocols as $protocol) {
            if ($protocol === '' || strlen($protocol) > 255
                || str_contains($protocol, ',') || str_contains($protocol, "\0")) {
                throw new InvalidArgumentException('Client TLS ALPN identifiers must be distinct, valid tokens.');
            }
        }
        if (count(array_unique($alpnProtocols)) !== count($alpnProtocols)) {
            throw new InvalidArgumentException('Client TLS ALPN identifiers must not repeat.');
        }
    }
}
