<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\Logger;
use App\Support\QueryCache;

/**
 * Settings management service with multi-level caching.
 *
 * Caching strategy:
 * 1. Static in-memory cache (request-scoped) - avoids repeated array lookups
 * 2. QueryCache (APCu/file) - persists across requests for 5 minutes
 *
 * Performance: Single DB query cached in APCu instead of query per request
 */
class SettingsService
{
    private const CACHE_KEY = 'all_settings';
    private const CACHE_TTL = 300; // 5 minutes

    /** @var array|null In-memory cache for current request */
    private static ?array $cache = null;
    private static bool $usingDefaults = false;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Clear all settings caches (in-memory + APCu).
     */
    public function clearCache(): void
    {
        self::$cache = null;
        QueryCache::getInstance()->forget(self::CACHE_KEY);
    }

    /**
     * Load settings into cache using QueryCache for cross-request persistence.
     */
    private function loadCache(): void
    {
        if (self::$cache !== null) {
            return;
        }

        // Try APCu/file cache first (cross-request)
        $cache = QueryCache::getInstance();
        $cached = $cache->get(self::CACHE_KEY);
        if (\is_array($cached)) {
            self::$cache = $cached;
            self::$usingDefaults = false;
            return;
        }
        $loaded = $this->loadFromDatabase();
        self::$usingDefaults = $loaded === null;
        if ($loaded !== null) {
            $cache->set(self::CACHE_KEY, $loaded, self::CACHE_TTL);
        }
        // After a failed read the defaults serve this request only: cached,
        // a moment's lock would reset the whole site for five minutes.
        self::$cache = $loaded ?? $this->defaults();
    }

    /** True when the settings could not be read, so values derived from them must not be cached. */
    public static function usingDefaults(): bool
    {
        return self::$usingDefaults;
    }

    /**
     * Load settings directly from database.
     *
     * @return array<string, mixed>|null Null when they could not be read.
     */
    private function loadFromDatabase(): ?array
    {
        try {
            $stmt = $this->db->query('SELECT `key`, `value` FROM settings');
            $dbSettings = [];
            foreach ($stmt->fetchAll() as $row) {
                $dbSettings[$row['key']] = $this->decodeValue($row['value'] ?? null);
            }
            return array_merge($this->defaults(), $dbSettings);
        } catch (\Throwable $e) {
            Logger::warning('SettingsService: Failed to load settings from database', ['error' => $e->getMessage()], 'settings');
            return null;
        }
    }

    private function decodeValue(?string $raw): mixed
    {
        $decoded = json_decode($raw ?? 'null', true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        return $raw;
    }

    public function all(): array
    {
        $this->loadCache();
        return self::$cache;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->loadCache();
        return self::$cache[$key] ?? $default;
    }

    /**
     * Normalize settings-backed flags regardless of whether they came from a
     * schema seed (JSON boolean) or an admin form save (string "true"/"false").
     */
    public static function boolean(mixed $value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $replace = $this->db->replaceKeyword();
        $now = $this->db->nowExpression();
        $sql = "{$replace} INTO settings(`key`,`value`,`type`,`updated_at`) VALUES(:k, :v, :t, {$now})";
        // JSON_INVALID_UTF8_SUBSTITUTE: a stray byte in a pasted value (custom
        // CSS/JS, texts) must not make json_encode() return FALSE — that was
        // persisted as an empty string and the setting silently vanished.
        $encodedValue = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encodedValue === false) {
            Logger::warning('SettingsService: value could not be JSON-encoded, setting not saved', ['key' => $key, 'error' => json_last_error_msg()], 'settings');
            $this->loadCache();
            return;
        }
        $type = $value === null ? 'null' : (\is_bool($value) ? 'boolean' : (\is_numeric($value) ? 'number' : 'string'));
        $this->db->execute($sql, [':k' => $key, ':v' => $encodedValue, ':t' => $type]);

        // Invalidate after committing so concurrent reads cannot retain a pre-save cache.
        $this->clearCache();

        // Invalidate TwigGlobalsCache since settings affect Twig globals
        TwigGlobalsCache::invalidate();

        // Reload cache with fresh data from database
        $this->loadCache();
    }

    /**
     * Save a form atomically; publish fresh caches only after the whole batch commits.
     * @param array<string, mixed> $values
     */
    public function setMany(array $values): void
    {
        if ($values === []) {
            return;
        }
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Settings batches must own their transaction');
        }
        $encoded = [];
        foreach ($values as $key => $value) {
            $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                throw new \InvalidArgumentException('Cannot encode setting: ' . $key);
            }
            $encoded[$key] = [$json, $value === null ? 'null' : (\is_bool($value) ? 'boolean' : (\is_numeric($value) ? 'number' : 'string'))];
        }
        // Roll back before retrying: a busy SQLite snapshot requires replaying the whole batch.
        $changed = \App\Support\SqliteRetry::run($pdo, function () use ($pdo, $encoded): bool {
            $pdo->beginTransaction();
            try {
                $stmt = $this->db->query('SELECT `key`, `value`, `type` FROM settings');
                $stored = [];
                foreach ($stmt->fetchAll() as $row) {
                    $stored[$row['key']] = [$row['value'], $row['type']];
                }
                $stmt->closeCursor();
                $changed = false;
                $replace = $this->db->replaceKeyword();
                $now = $this->db->nowExpression();
                foreach ($encoded as $key => [$json, $type]) {
                    if (($stored[$key] ?? null) === [$json, $type]) {
                        continue;
                    }
                    $this->db->execute("{$replace} INTO settings(`key`,`value`,`type`,`updated_at`) VALUES(?, ?, ?, {$now})", [$key, $json, $type]);
                    $changed = true;
                }
                $pdo->commit();
                return $changed;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        });
        if ($changed) {
            $this->clearCache();
            TwigGlobalsCache::invalidate();
            $this->loadCache();
        }
    }

    public function defaults(): array
    {
        return [
            'image.formats' => ['avif' => true, 'webp' => true, 'jpg' => true, 'jxl' => false],
            'image.quality' => ['avif' => 50, 'webp' => 75, 'jpg' => 85, 'jxl' => 60],
            'image.breakpoints' => ['sm' => 768, 'md' => 1200, 'lg' => 1920, 'xl' => 2560, 'xxl' => 3840],
            'image.preview' => ['width' => 480, 'height' => null],
            'image.variants_async' => true,
            'gallery.default_template_id' => null,
            'site.title' => 'Cimaise',
            'site.logo' => null,
            'site.description' => 'Professional Photography Portfolio',
            'site.copyright' => '© {year} Photography Portfolio',
            'site.email' => '',
            'site.language' => 'en',
            'admin.language' => 'en',
            'date.format' => 'Y-m-d',
            'pagination.limit' => 12,
            'admin.debug_logs' => false,
            // Privacy & Cookie Banner
            'privacy.cookie_banner_enabled' => true,
            'privacy.custom_js_essential' => '',
            'privacy.custom_js_analytics' => '',
            'privacy.custom_js_marketing' => '',
            'cookie_banner.show_analytics' => false,
            'cookie_banner.show_marketing' => false,
            'privacy.nsfw_global_warning' => false,
            'frontend.disable_right_click' => true,
            'frontend.dark_mode' => false,
            'frontend.custom_css' => '',
            'navigation.show_tags_in_header' => false,
            // Performance & Cache Settings
            'performance.compression_enabled' => true,
            'performance.compression_type' => 'auto', // auto, brotli, gzip
            'performance.compression_level' => 6, // 0-11 for brotli, 1-9 for gzip
            'performance.cache_enabled' => true,
            'performance.static_cache_max_age' => 31536000, // 1 year for static assets
            'performance.media_cache_max_age' => 86400, // 1 day for media
            'performance.html_cache_max_age' => 3600, // 1 hour for HTML pages
        ];
    }
}
