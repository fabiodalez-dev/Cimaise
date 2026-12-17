<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SettingsService;

/**
 * Addresses of the pages whose slug the administrator can change. Routes,
 * links, canonical URLs and the sitemap must all take them from here: a slug
 * that cannot be served falls back to the default address everywhere, so a
 * link never points to a page that does not answer.
 *
 * The default addresses always stay registered.
 */
final class PagePermalinks
{
    /** page => [setting key, default slug]. On a duplicate the first one keeps it. */
    public const PAGES = [
        'about' => ['about.slug', 'about'],
        'galleries' => ['galleries.slug', 'galleries'],
        'license' => ['license.slug', 'license'],
        'privacy' => ['privacy.slug', 'privacy-policy'],
        'cookie' => ['cookie.slug', 'cookie-policy'],
    ];

    /**
     * First path segments that belong to the application (a test keeps the list
     * in step with the routes) or that the web server answers or blocks itself.
     */
    public const RESERVED = [
        'admin', 'admin-login', 'album', 'albums', 'api', 'categories', 'category', 'collection', 'collections',
        'download', 'feed', 'fonts', 'gallery', 'install', 'login', 'logout', 'media', 'nsfw', 'nsfw-global-confirm',
        'search', 'tag', 'tags',
        'app', 'assets', 'bin', 'build', 'config', 'database', 'design-system', 'docker', 'docs', 'node-modules',
        'plugins', 'public', 'release-patches', 'reports', 'resources', 'screenshot', 'scripts', 'storage', 'tests', 'vendor',
    ];

    /** @return array<string, string> page => slug that is actually served */
    public static function all(SettingsService $settings): array
    {
        $wanted = [];
        foreach (self::PAGES as $page => [$key, $default]) {
            $value = $settings->get($key, $default);
            $wanted[$page] = is_scalar($value) ? (string) $value : $default;
        }

        return self::resolve($wanted);
    }

    public static function slug(SettingsService $settings, string $page): string
    {
        return self::all($settings)[$page];
    }

    /**
     * @param array<string, string> $wanted page => slug as configured
     * @return array<string, string>
     */
    public static function resolve(array $wanted): array
    {
        $slugs = [];
        foreach (self::PAGES as $page => [, $default]) {
            $slug = self::normalize($wanted[$page] ?? '');
            $slugs[$page] = $slug !== '' && self::isAvailable($page, $slug) && !in_array($slug, $slugs, true) ? $slug : $default;
        }

        return $slugs;
    }

    /** One lowercase path segment: letters, digits and single dashes. */
    public static function normalize(string $slug): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($slug))), '-');
    }

    /** False for application addresses and for the default address of another page. */
    public static function isAvailable(string $page, string $slug): bool
    {
        if (in_array($slug, self::RESERVED, true)) {
            return false;
        }
        foreach (self::PAGES as $other => [, $default]) {
            if ($slug === $default) {
                return $other === $page;
            }
        }

        // An existing public/ directory is answered by the web server.
        return !is_dir(dirname(__DIR__, 2) . '/public/' . $slug);
    }
}
