<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Http\Internal;

use Infocyph\Runwire\Http\Enum\ContentCoding;
use Infocyph\Runwire\Http\Headers;
use InvalidArgumentException;

/** @internal Strict, bounded resolution for a route that explicitly enables content coding. */
final class AcceptEncoding
{
    private const int MAX_FIELD_BYTES = 4096;

    private const int MAX_MEMBERS = 64;

    /**
     * Determine whether the outbound caller authorized the peer to select the coding.
     * @throws \InvalidArgumentException
     */
    public static function permits(Headers $headers, ContentCoding $coding): bool
    {
        $quality = self::quality($headers->all('accept-encoding'));

        return ($quality[$coding->value] ?? $quality['*'] ?? 0) > 0;
    }

    /**
     * Select using peer quality first and the configured order to resolve coding ties.
     * @param list<ContentCoding> $codings
     * @throws \InvalidArgumentException
     */
    public static function select(Headers $headers, array $codings): ?ContentCoding
    {
        $quality = self::quality($headers->all('accept-encoding'));
        $best = $quality['identity'] ?? (($quality['*'] ?? null) === 0 ? 0 : 1000);
        $selected = $best > 0 ? ContentCoding::IDENTITY : null;
        foreach ($codings as $coding) {
            $weight = $quality[$coding->value] ?? $quality['*'] ?? 0;
            if ($weight > 0 && ($weight > $best || ($weight === $best && $selected === ContentCoding::IDENTITY))) {
                $best = $weight;
                $selected = $coding;
            }
        }

        return $selected;
    }

    /**
     * @param list<string> $fields
     * @return array<string, int>
     * @throws \InvalidArgumentException
     */
    private static function quality(array $fields): array
    {
        $quality = [];
        $remaining = self::MAX_FIELD_BYTES;
        $members = 0;

        foreach ($fields as $field) {
            $remaining -= strlen($field) + 1;
            if ($remaining < 0) {
                throw new InvalidArgumentException('Accept-Encoding exceeds its byte budget.');
            }

            foreach (explode(',', $field) as $member) {
                if (++$members > self::MAX_MEMBERS) {
                    throw new InvalidArgumentException('Accept-Encoding has too many list members.');
                }
                $member = trim($member, " \t");
                if ($member === '') {
                    continue;
                }
                self::record($member, $quality);
            }
        }

        return $quality;
    }

    /**
     * @param array<string, int> $quality
     * @throws \InvalidArgumentException
     */
    private static function record(string $member, array &$quality): void
    {
        if (preg_match("/^([!#$%&'*+.^_`|~0-9A-Za-z-]+)(?:[ \t]*;[ \t]*q=(0(?:\\.[0-9]{0,3})?|1(?:\\.0{0,3})?))?$/iD", $member, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid Accept-Encoding list member.');
        }

        $coding = strtolower($parts[1]);
        $value = $parts[2] ?? '1';
        $weight = (int) $value[0] * 1000 + (int) str_pad(substr($value, 2), 3, '0');
        if (isset($quality[$coding]) && $quality[$coding] !== $weight) {
            throw new InvalidArgumentException('Conflicting Accept-Encoding weights for one coding.');
        }
        $quality[$coding] = $weight;
    }
}
