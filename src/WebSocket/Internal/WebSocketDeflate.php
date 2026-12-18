<?php

declare(strict_types=1);

namespace Infocyph\Runwire\WebSocket\Internal;

use InflateContext;
use Infocyph\Runwire\Network\Internal\ByteBudget;
use RuntimeException;

/** @internal Strict no-context-takeover RFC 7692 coding with bounded native inflation turns. */
final class WebSocketDeflate
{
    public const string OFFER = 'permessage-deflate; server_no_context_takeover; client_no_context_takeover';

    private const int CONTEXT_BUDGET_BYTES = 131_072;

    private const int INPUT_SLICE = 128;

    private const string TAIL = "\x00\x00\xff\xff";

    private ?InflateContext $context = null;

    private bool $contextReserved = false;

    private int $decoded = 0;

    private int $encoded = 0;

    private bool $finished = false;

    /**
     * Create a single-message decoder with independent wire and decoded limits.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     */
    public function __construct(
        private readonly int $maxDecoded,
        private readonly int $maxEncoded,
        private readonly ?ByteBudget $budget = null,
    ) {
        if ($budget !== null) {
            if (!$budget->reserve(self::CONTEXT_BUDGET_BYTES)) {
                throw new WebSocketProtocolException(1009, 'WebSocket worker budget cannot admit another deflate context.');
            }
            $this->contextReserved = true;
        }
    }

    /** Release native context admission on abandoned fragmented messages. */
    public function __destruct()
    {
        $this->retireContext();
    }

    /**
     * Encode exactly one message with a fresh dictionary and stripped sync-flush tail.
     * @throws \RuntimeException
     */
    public static function encode(string $payload): string
    {
        if (strlen($payload) > 1_048_576) {
            throw new RuntimeException('WebSocket deflate input exceeds its frame budget.');
        }
        if ($payload === '') {
            return "\x00";
        }
        $context = deflate_init(ZLIB_ENCODING_RAW);
        if ($context === false) {
            throw new RuntimeException('Unable to initialize WebSocket deflate.');
        }
        $encoded = deflate_add($context, $payload, ZLIB_SYNC_FLUSH);
        if ($encoded === false || !str_ends_with($encoded, self::TAIL)) {
            throw new RuntimeException('Unable to finish WebSocket deflate message.');
        }

        return substr($encoded, 0, -4);
    }

    /**
     * Select only the bounded profile, never context takeover or window-bit alternatives.
     * @param list<string> $values
     */
    public static function offered(array $values): bool
    {
        foreach ($values as $value) {
            if (str_contains($value, '"')) {
                continue;
            }
            foreach (explode(',', $value) as $offer) {
                if (self::profile($offer)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Recognize precisely the supported extension and two unique valueless parameters. */
    public static function profile(string $value): bool
    {
        $parts = array_map(trim(...), explode(';', $value));
        if (array_shift($parts) !== 'permessage-deflate') {
            return false;
        }
        sort($parts, SORT_STRING);

        return $parts === ['client_no_context_takeover', 'server_no_context_takeover'];
    }

    /** Detect every native function needed by the opt-in codec. */
    public static function supported(): bool
    {
        return extension_loaded('zlib') && function_exists('deflate_init') && function_exists('deflate_add')
            && function_exists('inflate_init') && function_exists('inflate_add')
            && function_exists('inflate_get_read_len') && function_exists('inflate_get_status');
    }

    /**
     * Decode one frame, preserving the dictionary only within this fragmented message.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     */
    public function decode(string $payload, bool $final): string
    {
        if ($this->finished || strlen($payload) > $this->maxEncoded - $this->encoded) {
            $this->retireContext();

            throw new WebSocketProtocolException(1009, 'Compressed WebSocket message exceeds its wire budget.');
        }
        $this->encoded += strlen($payload);
        $wire = $final ? $payload . self::TAIL : $payload;
        $decoded = '';
        $reserved = 0;

        try {
            $length = strlen($wire);
            $offset = 0;
            while ($offset < $length) {
                [$chunk, $consumed] = $this->inflate(substr($wire, $offset, self::INPUT_SLICE));
                $offset += $consumed;
                $bytes = strlen($chunk);
                $this->reserveDecoded($bytes);
                $reserved += $bytes;
                $this->decoded += $bytes;
                $decoded .= $chunk;
            }
            if ($final && ($this->context === null || inflate_get_status($this->context) !== ZLIB_OK)) {
                throw new WebSocketProtocolException(1002, 'Compressed WebSocket message ended with malformed deflate framing.');
            }
        } catch (WebSocketProtocolException $error) {
            $this->retireContext();

            throw $error;
        } finally {
            $this->budget?->release($reserved);
            if ($final) {
                $this->retireContext();
            }
        }

        return $decoded;
    }

    /**
     * @return array{string,int}
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     */
    private function inflate(string $slice): array
    {
        $context = $this->context ?? $this->newContext();
        $before = inflate_get_read_len($context);
        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            $output = inflate_add($context, $slice, ZLIB_SYNC_FLUSH);
        } finally {
            restore_error_handler();
        }
        $consumed = inflate_get_read_len($context) - $before;
        if ($output === false || $consumed < 1 || $consumed > strlen($slice)) {
            throw new WebSocketProtocolException(1002, 'Malformed WebSocket deflate payload.');
        }
        if (inflate_get_status($context) === ZLIB_STREAM_END) {
            // RFC 7692 also permits a BFINAL block followed by another byte-aligned block.
            $this->context = null;
        } elseif ($consumed !== strlen($slice)) {
            throw new WebSocketProtocolException(1002, 'Unexpected unconsumed WebSocket deflate input.');
        }

        return [$output, $consumed];
    }

    /** @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException */
    private function newContext(): InflateContext
    {
        $context = inflate_init(ZLIB_ENCODING_RAW);
        if ($context === false) {
            throw new WebSocketProtocolException(1011, 'Unable to initialize WebSocket inflate.');
        }

        return $this->context = $context;
    }

    /**
     * @param non-negative-int $bytes
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Runwire\WebSocket\Internal\WebSocketProtocolException
     */
    private function reserveDecoded(int $bytes): void
    {
        if ($bytes > $this->maxDecoded - $this->decoded
            || ($this->budget !== null && !$this->budget->reserve($bytes))) {
            throw new WebSocketProtocolException(1009, 'Compressed WebSocket message exceeds its decoded byte budget.');
        }
    }

    private function retireContext(): void
    {
        $this->finished = true;
        $this->context = null;
        if ($this->contextReserved) {
            $this->contextReserved = false;
            $this->budget?->release(self::CONTEXT_BUDGET_BYTES);
        }
    }
}
