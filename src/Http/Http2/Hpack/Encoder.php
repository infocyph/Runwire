<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Http2\Hpack;

/**
 * Encodes HTTP headers into HPACK blocks while maintaining dynamic-table state.
 */
final class Encoder
{
    /** @var array<string, true> */
    private const array NEVER_INDEX = [
        'authorization' => true,
        'cookie' => true,
        'set-cookie' => true,
        'proxy-authorization' => true,
    ];

    private readonly DynamicTable $dynamic;

    private readonly HuffmanCodec $huffman;

    private ?int $pendingMinimumTableSize = null;

    private ?int $pendingTableSize = null;

    /**
     * Create an HPACK encoder with a dynamic-table capacity.
     * @throws \InvalidArgumentException
     */
    public function __construct(int $maxDynamicTableBytes = 4_096)
    {
        if ($maxDynamicTableBytes < 0) {
            throw new \InvalidArgumentException('HPACK encoder table size cannot be negative.');
        }
        $this->dynamic = new DynamicTable($maxDynamicTableBytes);
        $this->huffman = new HuffmanCodec();
    }

    /**
     * Return the current dynamic-table byte usage.
     */
    public function dynamicTableBytes(): int
    {
        return $this->dynamic->bytes();
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @throws \InvalidArgumentException
     */
    public function encode(array $headers, bool $useHuffman = true): string
    {
        $encoded = $this->encodePendingTableSize();

        foreach ($headers as [$rawName, $value]) {
            $encoded .= $this->encodeField(strtolower($rawName), $value, $useHuffman);
        }

        return $encoded;
    }

    /**
     * Update the dynamic-table capacity advertised by the peer.
     * @throws \InvalidArgumentException
     */
    public function setPeerMaxDynamicTableBytes(int $bytes): void
    {
        if ($bytes < 0) {
            throw new \InvalidArgumentException('HPACK peer table size cannot be negative.');
        }
        if ($bytes === $this->dynamic->maxBytes()) {
            return;
        }
        $this->dynamic->setMaxBytes($bytes);
        $this->pendingMinimumTableSize = min($this->pendingMinimumTableSize ?? $bytes, $bytes);
        $this->pendingTableSize = $bytes;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function encodeField(string $name, string $value, bool $useHuffman): string
    {
        $neverIndex = isset(self::NEVER_INDEX[$name]);
        $exact = $neverIndex ? null : $this->exactIndex($name, $value);
        if ($exact !== null) {
            return IntegerCodec::encode($exact, 7, 0x80);
        }

        $nameIndex = $this->nameIndex($name);
        $encoded = IntegerCodec::encode($nameIndex ?? 0, $neverIndex ? 4 : 6, $neverIndex ? 0x10 : 0x40);
        if ($nameIndex === null) {
            $encoded .= $this->encodeString($name, $useHuffman);
        }
        $encoded .= $this->encodeString($value, $useHuffman);
        if (!$neverIndex) {
            $this->dynamic->add($name, $value);
        }

        return $encoded;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function encodePendingTableSize(): string
    {
        $encoded = '';
        if ($this->pendingTableSize !== null) {
            if ($this->pendingMinimumTableSize !== null && $this->pendingMinimumTableSize < $this->pendingTableSize) {
                $encoded .= IntegerCodec::encode($this->pendingMinimumTableSize, 5, 0x20);
            }
            $encoded .= IntegerCodec::encode($this->pendingTableSize, 5, 0x20);
            $this->pendingTableSize = null;
            $this->pendingMinimumTableSize = null;
        }

        return $encoded;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function encodeString(string $value, bool $useHuffman): string
    {
        if (!$useHuffman || $value === '') {
            return IntegerCodec::encode(strlen($value), 7) . $value;
        }
        $huffman = $this->huffman->encode($value);
        if (strlen($huffman) >= strlen($value)) {
            return IntegerCodec::encode(strlen($value), 7) . $value;
        }

        return IntegerCodec::encode(strlen($huffman), 7, 0x80) . $huffman;
    }

    private function exactIndex(string $name, string $value): ?int
    {
        foreach (StaticTable::ENTRIES as $offset => $entry) {
            if ($entry[0] === $name && $entry[1] === $value) {
                return $offset + 1;
            }
        }
        $dynamic = $this->dynamic->exactIndex($name, $value);

        return $dynamic === null ? null : count(StaticTable::ENTRIES) + $dynamic;
    }

    private function nameIndex(string $name): ?int
    {
        foreach (StaticTable::ENTRIES as $offset => $entry) {
            if ($entry[0] === $name) {
                return $offset + 1;
            }
        }
        $dynamic = $this->dynamic->nameIndex($name);

        return $dynamic === null ? null : count(StaticTable::ENTRIES) + $dynamic;
    }
}
