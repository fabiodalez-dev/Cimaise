<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\Logger;

/**
 * Page-level JSON caching for frontend pages (home, galleries, albums).
 *
 * Supports two storage backends:
 * - 'database': Stores compressed data in page_cache table (default, recommended)
 * - 'file': Legacy file-based storage in storage/cache/pages/
 *
 * Database storage benefits:
 * - 3-5x faster read/write operations
 * - Atomic writes (no race conditions)
 * - ~85% storage reduction via gzip compression
 * - Unified backup with database
 * - Index-based invalidation queries
 */
class PageCacheService
{
    // Keep multi-photo series first in both the live archive and its warmed pages.
    public const SERIES_ORDER = '(SELECT COUNT(*) FROM images series_image WHERE series_image.album_id = a.id) DESC, a.published_at DESC';

    /** ORDER BY of each archive order. An album without a shooting date is shown under its publication date. */
    public const GALLERY_ORDERS = [
        'series' => self::SERIES_ORDER,
        'published_desc' => 'a.published_at DESC',
        'published_asc' => 'a.published_at ASC',
        'title_asc' => 'a.title ASC',
        'title_desc' => 'a.title DESC',
        'shoot_date_desc' => 'COALESCE(a.shoot_date, a.published_at) DESC',
        'shoot_date_asc' => 'COALESCE(a.shoot_date, a.published_at) ASC',
    ];

    public const GALLERIES_PER_PAGE = 24;

    private const CACHE_VERSION = 1;
    private const DEFAULT_TTL = 86400; // 24 hours
    private const COMPRESSION_LEVEL = 6;

    private readonly string $cacheDir;
    private readonly bool $enabled;
    private string $backend;
    private readonly bool $compressionEnabled;
    private readonly int $compressionLevel;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ?Database $db = null
    ) {
        $this->enabled = (bool) $this->settings->get('cache.pages_enabled', true);
        $this->backend = (string) $this->settings->get('cache.storage_backend', 'database');
        $this->compressionEnabled = (bool) $this->settings->get('cache.compression_enabled', true);
        $this->compressionLevel = (int) $this->settings->get('cache.compression_level', self::COMPRESSION_LEVEL);

        // File-based storage setup (for legacy backend)
        $this->cacheDir = dirname(__DIR__, 2) . '/storage/cache/pages';
        if ($this->enabled && $this->backend === 'file') {
            if (!is_dir($this->cacheDir) && (!mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir))) {
                Logger::warning("PageCacheService: Failed to create cache directory: {$this->cacheDir}");
            }
            if (!is_dir($this->cacheDir . '/albums') && (!mkdir($this->cacheDir . '/albums', 0775, true) && !is_dir($this->cacheDir . '/albums'))) {
                Logger::warning("PageCacheService: Failed to create albums cache directory: {$this->cacheDir}/albums");
            }
        }
    }

    /**
     * Get cached page data.
     *
     * @param string $type Page type: 'home', 'galleries', or a key such as albumPageKey()
     * @param bool $allowStale If true, returns stale data instead of null when expired
     * @return array|null Cached data or null on miss
     */
    public function get(string $type, bool $allowStale = false): ?array
    {
        if (!$this->enabled) {
            return null;
        }

        return $this->backend === 'database'
            ? $this->getFromDatabase($type, $allowStale)
            : $this->getFromFile($type, $allowStale);
    }

    /**
     * Check if cache is expired (but may still have stale data).
     *
     * @param string $type Page type
     * @return bool True if expired or missing
     */
    public function isExpired(string $type): bool
    {
        if (!$this->enabled) {
            return true;
        }

        return $this->backend === 'database'
            ? $this->isExpiredInDatabase($type)
            : $this->isExpiredInFile($type);
    }

    /**
     * Set cached page data.
     *
     * @param string $type Page type: 'home', 'galleries', or a key such as albumPageKey()
     * @param array $data Page data to cache
     * @param int|null $ttl Time to live in seconds (null = use default)
     * @return bool Success
     */
    public function set(string $type, array $data, ?int $ttl = null): bool
    {
        if (!$this->enabled) {
            return false;
        }

        return $this->backend === 'database'
            ? $this->setToDatabase($type, $data, $ttl)
            : $this->setToFile($type, $data, $ttl);
    }

    /**
     * Invalidate cache for specific page type.
     *
     * @param string $type Page type: 'home', 'galleries', a key such as albumPageKey(), or 'all'
     * @return int Number of cache entries deleted
     */
    public function invalidate(string $type): int
    {
        if ($type === 'all') {
            return $this->clearAll();
        }

        return $this->backend === 'database'
            ? $this->invalidateInDatabase($type)
            : $this->invalidateInFile($type);
    }

    /**
     * Invalidate all caches related to a specific album.
     * Called when album is modified/deleted.
     *
     * @param string $slug Album slug
     * @return int Number of cache entries deleted
     */
    public function invalidateAlbum(string $slug): int
    {
        $deleted = 0;

        // Album pages are keyed by album id (see albumPageKey()); the tag also
        // covers the per-template variants of the same album.
        $albumId = $this->albumIdForSlug($slug);
        if ($albumId !== null) {
            $deleted += $this->invalidateByTag(CacheTags::album($albumId));
            $deleted += $this->invalidate(self::albumPageKey($albumId));
        }

        // Home and galleries may show this album
        $deleted += $this->invalidate('home');

        return $deleted + $this->invalidate('galleries');
    }

    /**
     * Single-flight guard for the stale-while-revalidate paths.
     *
     * Invalidation is soft: the row is only marked expired, so the stale copy
     * stays readable. The request that wins this lock rebuilds the page and
     * stores it; concurrent requests keep serving the stale copy until then.
     * Without a rebuild trigger an edited page kept its old public version
     * until the expired row was garbage-collected a day later.
     *
     * Keys are hashed into a fixed number of lock files so storage/tmp does not
     * grow with the catalogue; a collision only costs one extra stale response.
     */
    public function claimRegeneration(string $cacheKey): bool
    {
        $dir = dirname(__DIR__, 2) . '/storage/tmp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($dir . '/page_regen_' . (crc32($cacheKey) % 64) . '.lock', 'c');
        if ($fh === false) {
            return true; // cannot lock: rebuild rather than serve stale indefinitely
        }
        if (!@flock($fh, LOCK_EX | LOCK_NB)) {
            @fclose($fh);
            return false; // another request is already rebuilding
        }
        register_shutdown_function(static function () use ($fh): void {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        });
        return true;
    }

    /**
     * Cache key of an album page.
     *
     * One key per album (plus one per gallery-template variant requested via
     * ?template=N). It is keyed by id, not slug, so a rename never strands an
     * entry. PageController writes it, CacheMiddleware derives the ETag from
     * it, and invalidation targets it: all three must agree on this format.
     */
    public static function albumPageKey(int $albumId, int $templateId = 0): string
    {
        return 'album_' . $albumId . ($templateId > 0 ? '_t' . $templateId : '');
    }

    /**
     * Cache key of the galleries listing for the admin-selected template.
     *
     * The key embeds the template so a template switch can never serve a page
     * cached for another one. GalleriesController writes it and
     * CacheMiddleware derives the ETag from it: both must use this method.
     */
    public static function galleriesPageKey(string $templateSlug): string
    {
        return $templateSlug === 'classic' || $templateSlug === '' ? 'galleries' : 'galleries_' . $templateSlug;
    }

    /**
     * Resolve the album page cache key from the public slug (null if unknown).
     */
    public function albumPageKeyForSlug(string $slug): ?string
    {
        // Used by CacheMiddleware to build the validator that lets a request
        // skip the controller (HtmlPageCache hit / early 304). Only albums that
        // may be served with NO access check qualify, read at serve time: a
        // late page_cache write must never revive a protected/unpublished page.
        if ($slug === '' || !$this->db instanceof \App\Support\Database) {
            return null;
        }
        try {
            $stmt = $this->db->query(
                "SELECT id FROM albums WHERE slug = ? AND is_published = 1 AND (is_nsfw = 0 OR is_nsfw IS NULL) AND (password_hash IS NULL OR password_hash = '') LIMIT 1",
                [$slug]
            );
            $row = $stmt->fetch();
            $stmt->closeCursor();
            return $row ? self::albumPageKey((int) $row['id']) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function albumIdForSlug(string $slug): ?int
    {
        if ($slug === '' || !$this->db instanceof \App\Support\Database) {
            return null;
        }

        try {
            $stmt = $this->db->query('SELECT id FROM albums WHERE slug = ? LIMIT 1', [$slug]);
            $row = $stmt->fetch();
            $stmt->closeCursor();
            return $row ? (int) $row['id'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Invalidate home-related caches.
     */
    public function invalidateHome(bool $allowStale = true): int
    {
        // A home rebuild that is already running read the albums before this
        // change; if it stored its page after the invalidation, the old home
        // (e.g. with an album that was just hidden) would be served until the
        // TTL. Rebuilds hold home_cache_warm.lock, so wait for a running one
        // to finish before invalidating; the next rebuild then sees the change.
        $lock = self::waitForHomeRebuild();
        try {
            if (!$allowStale && $this->backend === 'database' && $this->db !== null) {
                $cacheKey = $this->getCacheKey('home');
                $this->deleteTags($cacheKey);
                return $this->db->execute('DELETE FROM page_cache WHERE cache_key = ?', [$cacheKey]);
            }

            return $this->invalidate('home');
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Take the home rebuild lock, waiting up to $timeout seconds for a
     * running rebuild. Returns the held handle, or null when the lock is
     * unavailable (the invalidation then proceeds without it).
     *
     * @return resource|null
     */
    private static function waitForHomeRebuild(float $timeout = 10.0)
    {
        $dir = dirname(__DIR__, 2) . '/storage/tmp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $handle = @fopen($dir . '/home_cache_warm.lock', 'c');
        if ($handle === false) {
            return null;
        }
        $deadline = microtime(true) + $timeout;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                Logger::warning('PageCacheService: home rebuild still running, invalidating without waiting');
                fclose($handle);
                return null;
            }
            usleep(50000);
        }
        return $handle;
    }

    /**
     * Invalidate galleries-related caches.
     */
    public function invalidateGalleries(): int
    {
        $deleted = 0;
        $deleted += $this->invalidate('galleries');
        // Admin-selectable listing templates cache under per-template keys
        // ('galleries_<slug>'). The exact-key invalidate('galleries') above
        // only clears the classic listing, so the non-classic ones must be
        // dropped too — otherwise callers that rely on this method (tag edits,
        // filter-settings changes, the manual cache-clear button) leave them
        // serving a stale filter bar.
        if ($this->backend === 'database') {
            // DB backend: every listing entry is tagged CacheTags::GALLERIES.
            $deleted += $this->invalidateByTag(CacheTags::GALLERIES);
        } else {
            // File backend has no tag index, so sweep the per-template files
            // directly (galleries.json itself is already handled above and
            // does not match the underscore pattern).
            foreach (glob($this->cacheDir . '/galleries_*.json') ?: [] as $file) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }
        // Home may also show gallery preview
        $deleted += $this->invalidate('home');
        return $deleted;
    }

    /**
     * Clear all page caches.
     *
     * @return int Number of cache entries deleted
     */
    public function clearAll(): int
    {
        // Rendered-HTML entries are validated against page_cache anyway; drop
        // them too so "clear everything" really starts from scratch.
        HtmlPageCache::forApp()->clear();

        return $this->backend === 'database'
            ? $this->clearAllFromDatabase()
            : $this->clearAllFromFiles();
    }

    /**
     * Get cache statistics.
     *
     * @return array Stats: entries, total_size, oldest, newest
     */
    public function getStats(): array
    {
        return $this->backend === 'database'
            ? $this->getStatsFromDatabase()
            : $this->getStatsFromFiles();
    }

    /**
     * Check if caching is enabled.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Get current storage backend.
     */
    public function getBackend(): string
    {
        return $this->backend;
    }

    /**
     * Get cache file path for a page type.
     * Public for ETag generation in CacheMiddleware.
     */
    public function getCacheFilePath(string $type): string
    {
        return $this->cacheDir . '/' . preg_replace('/[^a-z0-9_-]/i', '_', $type) . '.json';
    }

    /**
     * Get data hash for ETag generation (database backend only).
     */
    public function getHash(string $type): ?string
    {
        if (!$this->enabled || $this->backend !== 'database' || !$this->db instanceof \App\Support\Database) {
            return null;
        }

        $cacheKey = $this->getCacheKey($type);
        // Filter expired entries in SQL so callers don't receive a hash for stale cache.
        // expires_at is stored as UTC via gmdate() in setToDatabase(), so compare against gmdate('Y-m-d H:i:s').
        $stmt = $this->db->query(
            'SELECT data_hash FROM page_cache WHERE cache_key = ? AND version = ? AND expires_at > ?',
            [$cacheKey, self::CACHE_VERSION, gmdate('Y-m-d H:i:s')]
        );
        $row = $stmt->fetch();
        $stmt->closeCursor();

        return $row ? $row['data_hash'] : null;
    }

    // =========================================================================
    // Database Backend Methods
    // =========================================================================

    private function getFromDatabase(string $type, bool $allowStale): ?array
    {
        if (!$this->db instanceof \App\Support\Database) {
            return null;
        }

        $cacheKey = $this->getCacheKey($type);

        $stmt = $this->db->query(
            "SELECT id, data, is_compressed, expires_at FROM page_cache WHERE cache_key = ? AND version = ?",
            [$cacheKey, self::CACHE_VERSION]
        );
        $row = $stmt->fetch();
        $stmt->closeCursor();

        if (!$row) {
            return null;
        }

        // Check expiration (parse as UTC to match gmdate() storage)
        $expiresTs = strtotime($row['expires_at'] . ' UTC');
        $isExpired = ($expiresTs !== false ? $expiresTs : 0) < time();
        if ($isExpired && !$allowStale) {
            return null;
        }

        // Update access stats (inline, low overhead)
        $this->updateAccessStats((int) $row['id']);

        // Decompress data
        $jsonString = $this->decompress($row['data'], (bool) $row['is_compressed']);
        $data = json_decode($jsonString, true);

        return is_array($data) ? $data : null;
    }

    private function isExpiredInDatabase(string $type): bool
    {
        if (!$this->db instanceof \App\Support\Database) {
            return true;
        }

        $cacheKey = $this->getCacheKey($type);
        $stmt = $this->db->query(
            'SELECT expires_at FROM page_cache WHERE cache_key = ? AND version = ?',
            [$cacheKey, self::CACHE_VERSION]
        );
        $row = $stmt->fetch();
        $stmt->closeCursor();

        if (!$row) {
            return true;
        }

        // Parse as UTC to match gmdate() storage
        $expiresTs = strtotime($row['expires_at'] . ' UTC');
        return ($expiresTs !== false ? $expiresTs : 0) < time();
    }

    private function setToDatabase(string $type, array $data, ?int $ttl): bool
    {
        if (!$this->db instanceof \App\Support\Database) {
            return false;
        }

        $ttl ??= (int) $this->settings->get('cache.pages_ttl', self::DEFAULT_TTL);
        $cacheKey = $this->getCacheKey($type);
        $cacheType = $this->getCacheType($type);
        $relatedId = $this->getRelatedId($type);

        $jsonString = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonString === false) {
            Logger::warning("Failed to JSON encode page cache data: {$type} - " . json_last_error_msg());
            return false;
        }
        $sizeBytes = strlen($jsonString);
        $dataHash = hash('sha256', $jsonString);

        // Compress data
        $compressedData = $this->compress($jsonString);
        $isCompressed = $compressedData !== $jsonString;

        $now = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $ttl);

        try {
            if ($this->db->isSqlite()) {
                // SQLite UPSERT
                $this->db->execute(
                    'INSERT INTO page_cache (cache_key, cache_type, related_id, version, data, data_hash, size_bytes, is_compressed, created_at, expires_at, access_count)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
                     ON CONFLICT(cache_key) DO UPDATE SET
                         data = excluded.data,
                         data_hash = excluded.data_hash,
                         size_bytes = excluded.size_bytes,
                         is_compressed = excluded.is_compressed,
                         created_at = excluded.created_at,
                         expires_at = excluded.expires_at,
                         access_count = 0',
                    [$cacheKey, $cacheType, $relatedId, self::CACHE_VERSION, $compressedData, $dataHash, $sizeBytes, $isCompressed ? 1 : 0, $now, $expiresAt]
                );
            } else {
                // MySQL UPSERT. VALUES(), not a row alias: MariaDB and MySQL < 8.0.19 have no alias.
                $this->db->execute(
                    'INSERT INTO page_cache (cache_key, cache_type, related_id, version, data, data_hash, size_bytes, is_compressed, created_at, expires_at, access_count)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
                     ON DUPLICATE KEY UPDATE
                         data = VALUES(data),
                         data_hash = VALUES(data_hash),
                         size_bytes = VALUES(size_bytes),
                         is_compressed = VALUES(is_compressed),
                         created_at = VALUES(created_at),
                         expires_at = VALUES(expires_at),
                         access_count = 0',
                    [$cacheKey, $cacheType, $relatedId, self::CACHE_VERSION, $compressedData, $dataHash, $sizeBytes, $isCompressed ? 1 : 0, $now, $expiresAt]
                );
            }
            return true;
        } catch (\Throwable $e) {
            Logger::warning("Failed to write page cache to database: {$type} - " . $e->getMessage());
            return false;
        }
    }

    private function invalidateInDatabase(string $type): int
    {
        if (!$this->db instanceof \App\Support\Database) {
            return 0;
        }

        $cacheKey = $this->getCacheKey($type);

        // Delete associated tags first (they are re-saved on regeneration via setWithTags)
        $this->deleteTags($cacheKey);

        // Soft-invalidate: mark the row expired instead of hard-deleting it.
        // This keeps the entry available to get($type, allowStale: true), so the
        // stale-while-revalidate path (PageController home/album + regeneration
        // lock) can serve stale content while ONE process rebuilds — a hard
        // DELETE here made every concurrent visitor rebuild simultaneously
        // (cache stampede). Hard deletes still happen in clearAllFromDatabase()
        // (explicit admin "clear cache") and in cleanupExpired() (GC of rows
        // that have been expired for over a day).
        // expires_at is stored as UTC via gmdate() (see setToDatabase), so we
        // write a UTC timestamp 1s in the past — portable across SQLite/MySQL.
        return $this->db->execute(
            'UPDATE page_cache SET expires_at = ? WHERE cache_key = ?',
            [gmdate('Y-m-d H:i:s', time() - 1), $cacheKey]
        );
    }

    private function clearAllFromDatabase(): int
    {
        if (!$this->db instanceof \App\Support\Database) {
            return 0;
        }

        // Delete all tags first
        try {
            $this->db->execute('DELETE FROM cache_tags');
        } catch (\Throwable) {
            // Table might not exist yet - non-critical
        }

        return $this->db->execute('DELETE FROM page_cache');
    }

    private function getStatsFromDatabase(): array
    {
        $stats = [
            'enabled' => $this->enabled,
            'backend' => 'database',
            'entries' => 0,
            'total_size' => 0,
            'total_size_compressed' => 0,
            'compression_ratio' => 0,
            'items' => [],
        ];

        if (!$this->db instanceof \App\Support\Database) {
            return $stats;
        }

        try {
            // Get totals
            $stmt = $this->db->query('SELECT COUNT(*) as cnt, COALESCE(SUM(size_bytes), 0) as total_size FROM page_cache');
            $totals = $stmt->fetch();
            $stmt->closeCursor();

            $stats['entries'] = (int) ($totals['cnt'] ?? 0);
            $stats['total_size'] = (int) ($totals['total_size'] ?? 0);

            // Get compressed size
            $stmt = $this->db->query('SELECT COALESCE(SUM(LENGTH(data)), 0) as compressed_size FROM page_cache');
            $compressed = $stmt->fetch();
            $stmt->closeCursor();

            $stats['total_size_compressed'] = (int) ($compressed['compressed_size'] ?? 0);

            if ($stats['total_size'] > 0) {
                $stats['compression_ratio'] = round((1 - $stats['total_size_compressed'] / $stats['total_size']) * 100, 1);
            }

            // Get items (use UTC for consistency with gmdate() storage)
            $now = $this->db->isSqlite() ? "datetime('now')" : 'UTC_TIMESTAMP()';
            $stmt = $this->db->query("
                SELECT
                    cache_key as type,
                    size_bytes as size,
                    LENGTH(data) as compressed_size,
                    created_at as generated_at,
                    expires_at,
                    CASE WHEN expires_at < {$now} THEN 1 ELSE 0 END as expired,
                    access_count,
                    last_accessed_at
                FROM page_cache
                ORDER BY cache_type, cache_key
            ");

            while ($row = $stmt->fetch()) {
                $stats['items'][] = [
                    'type' => $row['type'],
                    'size' => (int) $row['size'],
                    'compressed_size' => (int) $row['compressed_size'],
                    'generated_at' => $row['generated_at'],
                    'expires_at' => $row['expires_at'],
                    'expired' => (bool) $row['expired'],
                    'access_count' => (int) $row['access_count'],
                    'last_accessed_at' => $row['last_accessed_at'],
                ];
            }
            $stmt->closeCursor();

        } catch (\Throwable $e) {
            Logger::warning("Failed to get page cache stats: " . $e->getMessage());
        }

        return $stats;
    }

    /**
     * Sample rate for access stats updates: 1 in N hits is persisted.
     * Tradeoff: lower stats fidelity in exchange for eliminating the read+write
     * pattern on every cache hit (which serializes SQLite under load).
     */
    private const ACCESS_STATS_SAMPLE_RATE = 100;

    private function updateAccessStats(int $id): void
    {
        if (!$this->db instanceof \App\Support\Database) {
            return;
        }

        // Probabilistic sampling: amortize the write cost across many reads
        // so cache hits don't take a write lock on every request.
        try {
            if (\random_int(1, self::ACCESS_STATS_SAMPLE_RATE) !== 1) {
                return;
            }
        } catch (\Throwable) {
            // If CSPRNG fails, skip the update entirely rather than block the read
            return;
        }

        try {
            // Use UTC for consistency with gmdate() storage.
            // Increment by the sample rate so the stored count remains an unbiased
            // estimate of total accesses (E[increment] == 1 hit on average).
            $now = $this->db->isSqlite() ? "datetime('now')" : 'UTC_TIMESTAMP()';
            $this->db->execute(
                "UPDATE page_cache SET last_accessed_at = {$now}, access_count = access_count + ? WHERE id = ?",
                [self::ACCESS_STATS_SAMPLE_RATE, $id]
            );
        } catch (\Throwable) {
            // Non-critical, ignore errors
        }
    }

    // =========================================================================
    // File Backend Methods (Legacy)
    // =========================================================================

    private function getFromFile(string $type, bool $allowStale): ?array
    {
        $file = $this->getCacheFilePath($type);
        if (!file_exists($file)) {
            return null;
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            return null;
        }

        $cached = json_decode($content, true);
        if (!is_array($cached) || !isset($cached['version'], $cached['expires_at'], $cached['data'])) {
            @unlink($file);
            return null;
        }

        // Check version compatibility
        if ($cached['version'] !== self::CACHE_VERSION) {
            @unlink($file);
            return null;
        }

        // Check expiration
        $isExpired = strtotime($cached['expires_at']) < time();
        if ($isExpired && !$allowStale) {
            @unlink($file);
            return null;
        }

        return $cached['data'];
    }

    private function isExpiredInFile(string $type): bool
    {
        $file = $this->getCacheFilePath($type);
        if (!file_exists($file)) {
            return true;
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            return true;
        }

        $cached = json_decode($content, true);
        if (!is_array($cached) || !isset($cached['expires_at'])) {
            return true;
        }

        return strtotime((string) $cached['expires_at']) < time();
    }

    private function setToFile(string $type, array $data, ?int $ttl): bool
    {
        $ttl ??= (int) $this->settings->get('cache.pages_ttl', self::DEFAULT_TTL);

        $cached = [
            'version' => self::CACHE_VERSION,
            'generated_at' => gmdate('c'),
            'expires_at' => gmdate('c', time() + $ttl),
            'type' => $type,
            'data' => $data,
        ];

        $file = $this->getCacheFilePath($type);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        // Atomic write: write to temp file first, then rename
        $tmpFile = $file . '.tmp';
        $jsonString = json_encode($cached, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonString === false) {
            Logger::warning("Failed to JSON encode page cache file: {$type} - " . json_last_error_msg());
            return false;
        }
        $result = @file_put_contents($tmpFile, $jsonString, LOCK_EX);

        if ($result === false) {
            Logger::warning("Failed to write page cache: {$type}");
            return false;
        }

        return @rename($tmpFile, $file);
    }

    private function invalidateInFile(string $type): int
    {
        $file = $this->getCacheFilePath($type);
        if (file_exists($file) && @unlink($file)) {
            return 1;
        }
        return 0;
    }

    private function clearAllFromFiles(): int
    {
        $deleted = 0;

        // Every page entry is one JSON file in the cache dir (home, galleries,
        // album_<id>, category_<slug>, tag_<slug>). albums/ is the layout of
        // releases up to 1.4.23 and is only swept so old files do not linger.
        foreach ([$this->cacheDir, $this->cacheDir . '/albums'] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.json') ?: [] as $file) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    private function getStatsFromFiles(): array
    {
        $stats = [
            'enabled' => $this->enabled,
            'backend' => 'file',
            'entries' => 0,
            'total_size' => 0,
            'items' => [],
        ];

        if (!is_dir($this->cacheDir)) {
            return $stats;
        }

        // One JSON file per page entry; the file name is the cache key.
        $files = glob($this->cacheDir . '/*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $stat = @stat($file);
            $content = @file_get_contents($file);
            $cached = $content ? json_decode($content, true) : null;

            $stats['entries']++;
            $stats['total_size'] += $stat ? $stat['size'] : 0;
            $stats['items'][] = [
                'type' => basename($file, '.json'),
                'size' => $stat ? $stat['size'] : 0,
                'generated_at' => $cached['generated_at'] ?? null,
                'expires_at' => $cached['expires_at'] ?? null,
                'expired' => isset($cached['expires_at']) && strtotime((string) $cached['expires_at']) < time(),
            ];
        }

        return $stats;
    }

    // =========================================================================
    // Helper Methods
    // =========================================================================

    /**
     * Compress JSON string using gzip.
     */
    private function compress(string $json): string
    {
        if (!$this->compressionEnabled || !function_exists('gzencode')) {
            return $json;
        }

        $compressed = gzencode($json, $this->compressionLevel);
        return $compressed !== false ? $compressed : $json;
    }

    /**
     * Decompress data (handles both compressed and uncompressed).
     */
    private function decompress(string $data, bool $isCompressed): string
    {
        if (!$isCompressed) {
            return $data;
        }

        if (!function_exists('gzdecode')) {
            return $data;
        }

        $decompressed = @gzdecode($data);
        return $decompressed !== false ? $decompressed : $data;
    }

    /**
     * Generate cache key from type.
     */
    private function getCacheKey(string $type): string
    {
        // Sanitize key to prevent injection
        return preg_replace('/[^a-z0-9:_-]/i', '_', $type);
    }

    /**
     * Extract cache type from full type string.
     */
    private function getCacheType(string $type): string
    {
        return preg_match('/^(album|category|tag)_/', $type, $m) ? $m[1] : $type;
    }

    /**
     * Extract the related album id from an album page key (album_<id>[_t<n>]).
     * Returns null for every other cache type.
     */
    private function getRelatedId(string $type): ?int
    {
        return preg_match('/^album_(\d+)/', $type, $m) ? (int) $m[1] : null;
    }

    /**
     * Grace period (seconds) before an expired row is garbage-collected.
     * Invalidation is expiry-based (see invalidateInDatabase()), so freshly
     * expired rows must survive long enough to be served as stale content
     * during regeneration. One day comfortably covers any rebuild window.
     */
    private const GC_GRACE_PERIOD = 86400;

    /**
     * Clean up cache entries that have been expired for longer than the grace
     * period (for scheduled maintenance). Recently expired rows are kept as
     * stale-while-revalidate sources and are normally refreshed in place by
     * the UPSERT in setToDatabase().
     */
    public function cleanupExpired(): int
    {
        if ($this->backend !== 'database' || !$this->db instanceof \App\Support\Database) {
            return 0;
        }

        // expires_at is stored as UTC via gmdate() — compare against a UTC cutoff
        return $this->db->execute(
            'DELETE FROM page_cache WHERE expires_at < ?',
            [gmdate('Y-m-d H:i:s', time() - self::GC_GRACE_PERIOD)]
        );
    }

    /**
     * Migrate cache data from files to database.
     */
    public function migrateFromFiles(): array
    {
        $stats = ['migrated' => 0, 'failed' => 0, 'skipped' => 0];

        if (!$this->db instanceof \App\Support\Database) {
            return $stats;
        }

        // Save current backend setting
        $originalBackend = $this->backend;
        $this->backend = 'file';

        // Get all file-based cache entries
        $fileStats = $this->getStatsFromFiles();

        // Switch to database backend for writing
        $this->backend = 'database';

        foreach ($fileStats['items'] as $item) {
            $type = $item['type'];

            // Read from file
            $this->backend = 'file';
            $data = $this->getFromFile($type, true); // Allow stale data
            $this->backend = 'database';

            if ($data === null) {
                $stats['skipped']++;
                continue;
            }

            // Write to database
            if ($this->setToDatabase($type, $data, null)) {
                $stats['migrated']++;

                // Remove file after successful migration
                $this->backend = 'file';
                $this->invalidateInFile($type);
                $this->backend = 'database';
            } else {
                $stats['failed']++;
            }
        }

        // Restore original backend
        $this->backend = $originalBackend;

        return $stats;
    }

    // =========================================================================
    // Tag-Based Invalidation Methods
    // =========================================================================

    /**
     * Set cached page data with associated tags.
     *
     * Tags enable efficient invalidation of related cache entries.
     * Example: When an album is updated, invalidate all caches tagged with that album.
     *
     * @param string $type Page type: 'home', 'galleries', or a key such as albumPageKey()
     * @param array $data Page data to cache
     * @param array $tags List of tags to associate with this cache entry
     * @param int|null $ttl Time to live in seconds (null = use default)
     * @return bool Success
     */
    public function setWithTags(string $type, array $data, array $tags, ?int $ttl = null): bool
    {
        $success = $this->set($type, $data, $ttl);

        if ($success && $tags !== [] && $this->db instanceof \App\Support\Database) {
            $cacheKey = $this->getCacheKey($type);
            $this->saveTags($cacheKey, $tags);
        }

        return $success;
    }

    /**
     * Invalidate all cache entries with a specific tag.
     *
     * @param string $tag Tag to invalidate (e.g., CacheTags::HOME)
     * @return int Number of cache entries deleted
     */
    public function invalidateByTag(string $tag): int
    {
        if (!$this->db instanceof \App\Support\Database) {
            return 0;
        }

        $deleted = 0;

        try {
            // Find all cache keys with this tag
            $stmt = $this->db->query(
                'SELECT cache_key FROM cache_tags WHERE tag = ?',
                [$tag]
            );

            $cacheKeys = [];
            while ($row = $stmt->fetch()) {
                $cacheKeys[] = $row['cache_key'];
            }
            $stmt->closeCursor();

            // Delete each cache entry
            foreach ($cacheKeys as $cacheKey) {
                $deleted += $this->invalidate($cacheKey);
            }

            // Remove tag entries
            $this->db->execute('DELETE FROM cache_tags WHERE tag = ?', [$tag]);

        } catch (\Throwable $e) {
            Logger::warning("PageCacheService: Failed to invalidate by tag {$tag}: " . $e->getMessage());
        }

        return $deleted;
    }

    /**
     * Invalidate all cache entries with any of the specified tags.
     *
     * @param array $tags List of tags to invalidate
     * @return int Total number of cache entries deleted
     */
    public function invalidateByTags(array $tags): int
    {
        $deleted = 0;
        foreach ($tags as $tag) {
            $deleted += $this->invalidateByTag($tag);
        }
        return $deleted;
    }

    /**
     * Save tags for a cache key.
     */
    private function saveTags(string $cacheKey, array $tags): void
    {
        if (!$this->db instanceof \App\Support\Database || $tags === []) {
            return;
        }

        try {
            // First remove existing tags for this cache key
            $this->db->execute('DELETE FROM cache_tags WHERE cache_key = ?', [$cacheKey]);

            // Insert new tags
            foreach ($tags as $tag) {
                if ($this->db->isSqlite()) {
                    $this->db->execute(
                        'INSERT OR IGNORE INTO cache_tags (cache_key, tag) VALUES (?, ?)',
                        [$cacheKey, $tag]
                    );
                } else {
                    $this->db->execute(
                        'INSERT IGNORE INTO cache_tags (cache_key, tag) VALUES (?, ?)',
                        [$cacheKey, $tag]
                    );
                }
            }
        } catch (\Throwable $e) {
            // Non-critical - cache still works without tags
            Logger::warning("PageCacheService: Failed to save tags for {$cacheKey}: " . $e->getMessage());
        }
    }

    /**
     * Delete tags for a cache key when cache is invalidated.
     */
    private function deleteTags(string $cacheKey): void
    {
        if (!$this->db instanceof \App\Support\Database) {
            return;
        }

        try {
            $this->db->execute('DELETE FROM cache_tags WHERE cache_key = ?', [$cacheKey]);
        } catch (\Throwable) {
            // Non-critical - orphan tags will be cleaned up later
        }
    }

    /**
     * Get all tags associated with a cache entry.
     *
     * @param string $type Page type
     * @return array List of tags
     */
    public function getTags(string $type): array
    {
        if (!$this->db instanceof \App\Support\Database) {
            return [];
        }

        $cacheKey = $this->getCacheKey($type);

        try {
            $stmt = $this->db->query(
                'SELECT tag FROM cache_tags WHERE cache_key = ?',
                [$cacheKey]
            );

            $tags = [];
            while ($row = $stmt->fetch()) {
                $tags[] = $row['tag'];
            }
            $stmt->closeCursor();

            return $tags;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Clean up orphan tags (tags without corresponding cache entries).
     *
     * @return int Number of orphan tags deleted
     */
    public function cleanupOrphanTags(): int
    {
        if (!$this->db instanceof \App\Support\Database) {
            return 0;
        }

        try {
            // Delete tags where cache_key doesn't exist in page_cache
            return $this->db->execute(
                'DELETE FROM cache_tags WHERE cache_key NOT IN (SELECT cache_key FROM page_cache)'
            );
        } catch (\Throwable $e) {
            Logger::warning("PageCacheService: Failed to cleanup orphan tags: " . $e->getMessage());
            return 0;
        }
    }
}
