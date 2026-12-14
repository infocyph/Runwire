<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Runtime\Internal;

/** @internal Parse bounded Linux process resource files without guessing missing values. */
final class ProcMemoryFields
{
    /**
     * Parse PID, parent and start identity from a complete proc stat record.
     * @return array{parent:int,start:string}|null
     */
    public static function identity(?string $record, int $pid): ?array
    {
        if ($record === null || !str_starts_with($record, $pid . ' (')) {
            return null;
        }
        $end = strrpos($record, ')');
        if ($end === false) {
            return null;
        }
        $fields = explode(' ', trim(substr($record, $end + 1)));
        if (!isset($fields[19]) || in_array($fields[0], ['Z', 'X', 'x'], true)
            || $fields[19] === '' || strspn($fields[19], '0123456789') !== strlen($fields[19])) {
            return null;
        }
        $parent = filter_var($fields[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return is_int($parent) ? ['parent' => $parent, 'start' => $fields[19]] : null;
    }

    /** Read one exact kernel kilobyte field and convert safely to bytes. */
    public static function kilobytes(?string $record, string $field): ?int
    {
        if ($record === null || preg_match('/^' . preg_quote($field, '/') . ':[ \t]+([0-9]+)[ \t]+kB[ \t]*$/m', $record, $match) !== 1) {
            return null;
        }
        $value = filter_var($match[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => intdiv(PHP_INT_MAX, 1_024)]]);

        return is_int($value) ? $value * 1_024 : null;
    }
}
