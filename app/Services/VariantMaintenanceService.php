<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\ImageProcessingLock;
use App\Support\Logger;

class VariantMaintenanceService
{
    private const SETTINGS_KEY = 'maintenance.variants_daily_last_run';
    private const LOCK_FILE = '/storage/tmp/variants_daily.lock';
    private const ATTACHED_REPAIR_KEY = 'repair.attached_variants';
    private const LAST_RUN_CACHE_FILE = '/storage/tmp/variants_daily_lastrun.txt';

    public function __construct(private readonly Database $db)
    {
    }

    public function runDaily(): void
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        $this->ensureCacheDirectory();
        $settings = new SettingsService($this->db);

        // FAST CHECK: Read last run from file cache first (no database query)
        $cacheFile = dirname(__DIR__, 2) . self::LAST_RUN_CACHE_FILE;
        $cachedLastRun = @file_get_contents($cacheFile);
        if ($cachedLastRun !== false) {
            $cachedLastRun = trim($cachedLastRun);
        }
        // Already ran today - only rerun if we detect missing variants
        if ($cachedLastRun === $today && !$this->hasMissingVariants($settings)) {
            return;
        }

        $settings->clearCache();
        $lastRun = (string)$settings->get(self::SETTINGS_KEY, '');

        // If already ran today (per database), just update file cache and return
        if ($lastRun === $today && !$this->hasMissingVariants($settings)) {
            $written = @file_put_contents($cacheFile, $today, LOCK_EX);
            if ($written === false) {
                Logger::warning('Failed to write variant maintenance cache', ['cache_file' => $cacheFile], 'maintenance');
            }
            return;
        }

        $lockHandle = $this->acquireLock();
        if ($lockHandle === null) {
            return;
        }

        try {
            // Clear cache to get fresh DB value and double-check after acquiring lock
            $settings->clearCache();
            $lastRun = (string)$settings->get(self::SETTINGS_KEY, '');
            if ($lastRun === $today) {
                $written = @file_put_contents($cacheFile, $today, LOCK_EX);
                if ($written === false) {
                    Logger::warning('Failed to write variant maintenance cache after lock', ['cache_file' => $cacheFile], 'maintenance');
                }
                return;
            }

            // First: until a copy owns its files, its album decides where the source's files live.
            $this->repairAttachedVariants();
            $this->reconcileProtectedStorage();
            $stats = $this->generateMissingVariants($settings);
            $settings->set(self::SETTINGS_KEY, $today);

            // Update file cache for fast subsequent checks
            $written = @file_put_contents($cacheFile, $today, LOCK_EX);
            if ($written === false) {
                Logger::warning('Failed to update variant maintenance cache', ['cache_file' => $cacheFile], 'maintenance');
            }

            Logger::info('Variant maintenance completed', $stats, 'maintenance');
        } catch (\Throwable $e) {
            Logger::warning('Variant maintenance failed', ['error' => $e->getMessage()], 'maintenance');
        } finally {
            $this->releaseLock($lockHandle);
        }
    }

    /**
     * Versions before 1.5.2 gave attached photos the variant files of their
     * source, so access was decided by the source's album. Give every such row
     * a file of its own. Safe to run again: repaired rows no longer match.
     *
     * @param int $timeBudget Seconds after which no further row starts (0: until done).
     * @return array{repaired: int, queued: int, failed: int, remaining: int}
     */
    public function repairAttachedVariants(int $timeBudget = 0): array
    {
        $pdo = $this->db->pdo();
        $prefix = $this->db->isSqlite() ? "'media/' || iv.image_id || '_'" : "CONCAT('media/', iv.image_id, '_')";
        $stmt = $pdo->query(
            "SELECT iv.id, iv.image_id, iv.variant, iv.format, iv.path
             FROM image_variants iv
             WHERE INSTR(iv.path, {$prefix}) = 0
             ORDER BY iv.image_id, iv.id"
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => preg_match('/^\d+_/', basename((string) $row['path'])) === 1));

        $stats = ['repaired' => 0, 'queued' => 0, 'failed' => 0, 'remaining' => 0];
        if ($rows === []) {
            return $stats;
        }
        $deadline = $timeBudget > 0 ? microtime(true) + $timeBudget : null;
        $storage = new ProtectedMediaStorage($this->db);
        $attachments = new ImageAttachmentService($this->db);
        $queue = new ImageJobQueue($this->db);
        $current = $pdo->prepare('SELECT path FROM image_variants WHERE id = ?');
        $oldPaths = [];
        $incomplete = [];

        foreach ($rows as $index => $row) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                $stats['remaining'] = count($rows) - $index;
                break;
            }
            $imageId = (int) $row['image_id'];
            try {
                $path = ImageProcessingLock::run($imageId, function () use ($pdo, $current, $queue, $storage, $attachments, $row, $imageId): string|false|null {
                    // Regenerated since the list was read: its new file must stay.
                    $current->execute([$row['id']]);
                    $currentPath = $current->fetchColumn();
                    $current->closeCursor();
                    if ($currentPath !== $row['path']) {
                        return false;
                    }
                    $path = $attachments->copyVariant($row, $imageId, $storage->isImageProtected($imageId));
                    if ($path === null) {
                        // Queued first: without its row nothing would look for this image again.
                        $queue->enqueue($imageId);
                        $pdo->prepare('DELETE FROM image_variants WHERE id = ? AND path = ?')->execute([$row['id'], $row['path']]);
                    } else {
                        $pdo->prepare('UPDATE image_variants SET path = ? WHERE id = ? AND path = ?')->execute([$path, $row['id'], $row['path']]);
                    }
                    return $path;
                });
                $oldPaths[(string) $row['path']] = true;
                if ($path === null) {
                    $incomplete[$imageId] = true;
                } elseif ($path !== false) {
                    $stats['repaired']++;
                }
            } catch (\Throwable $e) {
                $stats['failed']++;
                Logger::warning('Attached photo variant not repaired', ['image_id' => $imageId, 'path' => $row['path'], 'error' => $e->getMessage()], 'maintenance');
            }
        }

        $stats['queued'] = count($incomplete);
        $this->releaseSourceFiles($storage, array_map(strval(...), array_keys($oldPaths)));
        Logger::info('Attached photo variants repaired', $stats, 'maintenance');
        return $stats;
    }

    /**
     * Files no longer shared: remove those whose photo is gone, and take back
     * out of public/ those of a protected album that a public copy kept there.
     *
     * @param string[] $paths
     */
    private function releaseSourceFiles(ProtectedMediaStorage $storage, array $paths): void
    {
        $albumOf = $this->db->pdo()->prepare('SELECT album_id FROM images WHERE id = ?');
        $albums = [];
        foreach ($paths as $path) {
            $sourceId = (int) basename($path);
            $albumOf->execute([$sourceId]);
            $albumId = $albumOf->fetchColumn();
            $albumOf->closeCursor();
            if ($albumId === false) {
                $storage->deleteVariantCopies($path);
            } elseif ($storage->isImageProtected($sourceId)) {
                $albums[(int) $albumId] = true;
            }
        }
        foreach (array_keys($albums) as $albumId) {
            $storage->relocateAlbumVariants($albumId, true);
        }
    }

    /** One-time upgrade step for installs without cron, run from the admin. */
    public function repairAttachedVariantsOnce(int $timeBudget = 3): void
    {
        $settings = new SettingsService($this->db);
        if ($settings->get(self::ATTACHED_REPAIR_KEY) === 'done') {
            return;
        }
        $lock = $this->acquireLock();
        if ($lock === null) {
            return;
        }
        try {
            $stats = $this->repairAttachedVariants($timeBudget);
            if ($stats['remaining'] === 0 && $stats['failed'] === 0) {
                $settings->set(self::ATTACHED_REPAIR_KEY, 'done');
            }
        } catch (\Throwable $e) {
            Logger::warning('Attached photo repair failed, will be retried', ['error' => $e->getMessage()], 'maintenance');
        } finally {
            $this->releaseLock($lock);
        }
    }

    private function ensureCacheDirectory(): void
    {
        $cacheFile = dirname(__DIR__, 2) . self::LAST_RUN_CACHE_FILE;
        $cacheDir = dirname($cacheFile);
        if (!is_dir($cacheDir) && (!@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir))) {
            Logger::warning('Failed to create cache directory for variant maintenance', ['directory' => $cacheDir], 'maintenance');
        }
    }

    private function acquireLock(): mixed
    {
        $lockPath = dirname(__DIR__, 2) . self::LOCK_FILE;
        $lockDir = dirname($lockPath);
        if (!is_dir($lockDir) && (!@mkdir($lockDir, 0775, true) && !is_dir($lockDir))) {
            Logger::warning('Failed to create lock directory for variant maintenance', ['directory' => $lockDir], 'maintenance');
            return null;
        }

        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            Logger::warning('Failed to open lock file for variant maintenance', ['lock_file' => $lockPath], 'maintenance');
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }

    private function releaseLock(mixed $handle): void
    {
        if (!is_resource($handle)) {
            return;
        }
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Re-enforce the storage location of every protected album's variants.
     * Sharp variants of password/NSFW albums can reappear under public/media
     * (e.g. regenerated while the album was temporarily public, or via a CLI
     * run that read different flags); the lazy quarantine in
     * ProtectedMediaStorage::resolveVariantPath() only runs on AUTHORIZED
     * requests, so this daily reconciliation keeps public/ clean regardless.
     */
    private function reconcileProtectedStorage(): void
    {
        try {
            $summary = (new ProtectedMediaStorage($this->db))->relocateAllProtectedAlbums();
            if ($summary['moved'] > 0 || $summary['deleted'] > 0) {
                Logger::info('Protected media reconciliation relocated variants', $summary, 'maintenance');
            }
        } catch (\Throwable $e) {
            Logger::warning('Protected media reconciliation failed', ['error' => $e->getMessage()], 'maintenance');
        }
    }

    private function generateMissingVariants(SettingsService $settings): array
    {
        $pdo = $this->db->pdo();
        $uploadService = new UploadService($this->db);
        [$enabledFormats, $variants] = $this->resolveEnabledFormatsAndVariants($settings);
        if ($enabledFormats === [] || $variants === []) {
            return [
                'images_checked' => 0,
                'variants_generated' => 0,
                'variants_skipped' => 0,
                'variants_failed' => 0,
                'blur_generated' => 0,
                'blur_failed' => 0,
            ];
        }

        // Inlined below: SQLite compares a count with a bound (text) value as always smaller.
        $expected = count($enabledFormats) * count($variants);
        $formatPlaceholders = implode(',', array_fill(0, count($enabledFormats), '?'));
        $variantPlaceholders = implode(',', array_fill(0, count($variants), '?'));
        $sql = "
            SELECT i.id, COUNT(iv.id) as variant_count
            FROM images i
            LEFT JOIN image_variants iv
                ON iv.image_id = i.id
                AND iv.variant IN ({$variantPlaceholders})
                AND iv.format IN ({$formatPlaceholders})
            GROUP BY i.id
            HAVING COUNT(iv.id) < {$expected}
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge($variants, $enabledFormats));
        $images = $stmt->fetchAll() ?: [];

        $stats = [
            'images_checked' => count($images),
            'variants_generated' => 0,
            'variants_skipped' => 0,
            'variants_failed' => 0,
            'blur_generated' => 0,
            'blur_failed' => 0,
        ];

        foreach ($images as $image) {
            try {
                $result = $uploadService->generateVariantsForImage((int)$image['id'], false);
                $stats['variants_generated'] += (int)($result['generated'] ?? 0);
                $stats['variants_skipped'] += (int)($result['skipped'] ?? 0);
                $stats['variants_failed'] += (int)($result['failed'] ?? 0);
            } catch (\Throwable) {
                $stats['variants_failed']++;
            }
        }

        // Generate blur variants for NSFW and password-protected albums
        $blurStmt = $pdo->prepare("
            SELECT i.id
            FROM images i
            JOIN albums a ON a.id = i.album_id
            LEFT JOIN image_variants iv ON iv.image_id = i.id AND iv.variant = 'blur'
            WHERE (a.is_nsfw = 1 OR (a.password_hash IS NOT NULL AND a.password_hash != '')) AND iv.id IS NULL
        ");
        $blurStmt->execute();
        $blurImages = $blurStmt->fetchAll() ?: [];

        foreach ($blurImages as $image) {
            try {
                $blurPath = $uploadService->generateBlurredVariant((int)$image['id'], false);
                if ($blurPath !== null) {
                    $stats['blur_generated']++;
                }
            } catch (\Throwable) {
                $stats['blur_failed']++;
            }
        }

        return $stats;
    }

    private function hasMissingVariants(SettingsService $settings): bool
    {
        [$enabledFormats, $variants] = $this->resolveEnabledFormatsAndVariants($settings);
        if ($enabledFormats === [] || $variants === []) {
            return false;
        }

        $pdo = $this->db->pdo();
        // Inlined below: SQLite compares a count with a bound (text) value as always smaller.
        $expected = count($enabledFormats) * count($variants);
        $formatPlaceholders = implode(',', array_fill(0, count($enabledFormats), '?'));
        $variantPlaceholders = implode(',', array_fill(0, count($variants), '?'));
        $sql = "
            SELECT i.id
            FROM images i
            LEFT JOIN image_variants iv
                ON iv.image_id = i.id
                AND iv.variant IN ({$variantPlaceholders})
                AND iv.format IN ({$formatPlaceholders})
            GROUP BY i.id
            HAVING COUNT(iv.id) < {$expected}
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge($variants, $enabledFormats));
        if ($stmt->fetchColumn() !== false) {
            return true;
        }

        // Check for missing blur variants in NSFW and password-protected albums
        $blurStmt = $pdo->prepare("
            SELECT i.id
            FROM images i
            JOIN albums a ON a.id = i.album_id
            LEFT JOIN image_variants iv ON iv.image_id = i.id AND iv.variant = 'blur'
            WHERE (a.is_nsfw = 1 OR (a.password_hash IS NOT NULL AND a.password_hash != '')) AND iv.id IS NULL
            LIMIT 1
        ");
        $blurStmt->execute();
        return $blurStmt->fetchColumn() !== false;
    }

    /**
     * Formats this runtime can encode and the configured breakpoints.
     *
     * @return array{0: string[], 1: array<int, int|string>}
     */
    public function resolveEnabledFormatsAndVariants(SettingsService $settings): array
    {
        $defaults = $settings->defaults();

        $formats = $settings->get('image.formats', $defaults['image.formats']);
        if (!is_array($formats) || !$formats) {
            $formats = $defaults['image.formats'];
        }
        // jpg is the mandatory baseline. A legacy/corrupt record can be a NON-empty
        // array with every value false ({avif:false,webp:false,jpg:false}) — that
        // passes the guard above yet silently disables ALL variant generation.
        if (!array_filter($formats)) {
            $formats['jpg'] = true;
        }
        $breakpoints = $settings->get('image.breakpoints', $defaults['image.breakpoints']);
        if (!is_array($breakpoints) || !$breakpoints) {
            $breakpoints = $defaults['image.breakpoints'];
        }

        // Count only formats generateVariantsForImage() can actually emit in
        // THIS runtime (UploadService::canGenerateFormat mirrors its encoder
        // chain, including the CIMAISE_DISABLE_IMAGICK opt-out). 'jxl' is
        // deliberately not counted: it is best-effort (CLI cjxl route, or
        // libvips+libjxl) — counting it here made every image perpetually
        // "missing" and forced a full re-scan (with repeated failed encodes)
        // on every run.
        $enabledFormats = [];
        foreach ($formats as $format => $enabled) {
            if (is_string($enabled)) {
                $enabled = filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
            }
            if ($enabled && UploadService::canGenerateFormat((string)$format)) {
                $enabledFormats[] = (string)$format;
            }
        }

        return [$enabledFormats, array_keys($breakpoints)];
    }
}
