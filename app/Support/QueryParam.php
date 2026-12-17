<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Untrusted request values as the type the code expects. `?q[]=x` arrives as an
 * array and `?q=%FF` as invalid UTF-8: the first breaks typed string functions,
 * the second json_encode() and MySQL. Both count as "not given".
 */
final class QueryParam
{
    private const MAX_LIST_ITEMS = 200;
    private const MAX_PAGE = 100000;

    /** Trimmed valid UTF-8 text without NUL bytes, '' for anything else. */
    public static function text(mixed $value, int $maxLength = 255): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }
        $value = trim((string) $value);

        return str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')
            ? ''
            : mb_substr($value, 0, $maxLength);
    }

    /** Whether a value can only come from a broken or hostile request. */
    public static function isMalformed(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_array($item) || self::isMalformed($item)) {
                    return true;
                }
            }
            return false;
        }

        return is_string($value) && (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8'));
    }

    public static function int(mixed $value, int $default = 0): int
    {
        return is_scalar($value) ? (int) $value : $default;
    }

    /** 1-based page number, bounded so that the SQL offset cannot overflow. */
    public static function page(mixed $value): int
    {
        return max(1, min(self::MAX_PAGE, self::int($value, 1)));
    }

    /**
     * Values of a multi-choice parameter: an array or a comma-separated string.
     *
     * @return list<string>
     */
    public static function list(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', self::text($value, 4096));
        $items = array_map(static fn (mixed $item): string => self::text($item), array_slice($items, 0, self::MAX_LIST_ITEMS));

        return array_values(array_filter($items, static fn (string $item): bool => $item !== ''));
    }

    /**
     * Unique positive ids from an array or a comma-separated string.
     *
     * @return list<int>
     */
    public static function ids(mixed $value, int $max): array
    {
        $items = is_array($value) ? $value : explode(',', is_string($value) ? $value : '');
        $ids = [];
        foreach ($items as $item) {
            $id = self::int($item);
            if ($id > 0) {
                $ids[$id] = $id;
            }
            if (count($ids) >= $max) {
                break;
            }
        }

        return array_values($ids);
    }
}
