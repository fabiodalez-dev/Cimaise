<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Home page templates: the built-in ones plus those added by plugins through
 * the available_home_templates filter.
 *
 * A plugin entry needs value and template_file (the Twig file to render);
 * label, description and view_data (extra template variables) are optional.
 */
final class HomeTemplates
{
    public const BUILT_IN = [
        'classic', 'modern', 'parallax', 'masonry', 'snap', 'gallery',
        'editorial', 'justified', 'slideshow', 'split', 'bento', 'filmstrip',
    ];

    /** @return array<string, array<string, mixed>> plugin templates by value */
    public static function custom(): array
    {
        $templates = [];
        foreach ((array) Hooks::applyFilter('available_home_templates', []) as $template) {
            $value = is_array($template) ? ($template['value'] ?? null) : null;
            if (is_string($value) && $value !== '' && !in_array($value, self::BUILT_IN, true)
                && is_string($template['template_file'] ?? null)) {
                $templates[$value] = $template;
            }
        }

        return $templates;
    }

    /** @return array<string, mixed>|null null for built-in and missing templates */
    public static function find(string $value): ?array
    {
        return in_array($value, self::BUILT_IN, true) ? null : (self::custom()[$value] ?? null);
    }
}
