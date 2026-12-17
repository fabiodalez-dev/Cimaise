<?php

declare(strict_types=1);

namespace App\Support;

final class Str
{
    public static function slug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('~[\p{Zs}]+~u', '-', $value) ?? $value; // spaces to dash
        $value = preg_replace('~[^a-z0-9\-]+~', '', $value) ?? $value; // strip non-alnum
        $value = preg_replace('~-+~', '-', $value) ?? $value; // collapse dashes
        return trim($value, '-');
    }

    /**
     * A slug that is never empty. Names without Latin letters or digits are
     * transliterated where PHP can do it; otherwise the prefix and a short
     * hash of the name are used.
     */
    public static function slugOr(string $value, string $prefix): string
    {
        $slug = self::slug($value);
        if ($slug === '' && class_exists(\Transliterator::class)) {
            $latin = \Transliterator::create('Any-Latin; Latin-ASCII')?->transliterate($value);
            $slug = self::slug(is_string($latin) ? $latin : '');
        }
        return $slug !== '' ? $slug : $prefix . '-' . substr(md5($value), 0, 8);
    }
}
