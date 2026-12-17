<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\Logger;

/**
 * Copies a photo into another album. The copy shares the original file with
 * its source (same sha1) but owns its variants: their paths carry its own
 * image ID, so media access follows the album the copy is in and deleting
 * either photo leaves the other intact.
 */
final readonly class ImageAttachmentService
{
    private const NOT_COPIED = ['id', 'album_id', 'sort_order', 'created_at', 'updated_at'];

    private ProtectedMediaStorage $storage;

    public function __construct(private Database $db)
    {
        $this->storage = new ProtectedMediaStorage($db);
    }

    /**
     * Whether a photo of $source may be copied into $target without becoming
     * easier to reach. An NSFW gate is a click, so it does not replace a password.
     *
     * @param array<string, mixed> $source Album row (is_nsfw, password_hash)
     * @param array<string, mixed> $target
     */
    public static function keepsProtection(array $source, array $target): bool
    {
        if (!empty($source['password_hash'])) {
            return !empty($target['password_hash']);
        }
        return (int) ($source['is_nsfw'] ?? 0) !== 1
            || (int) ($target['is_nsfw'] ?? 0) === 1
            || !empty($target['password_hash']);
    }

    /**
     * @param array<string, mixed> $source Full images row of the photo to copy.
     * @return array{id: int, complete: bool} The new image. Sizes that could not be
     *         copied are queued; not complete when some are neither there nor queued.
     */
    public function attach(array $source, int $albumId): array
    {
        $pdo = $this->db->pdo();
        $sourceId = (int) $source['id'];
        $copied = [];

        $pdo->beginTransaction();
        try {
            $sort = $pdo->prepare('SELECT MAX(sort_order) FROM images WHERE album_id = ?');
            $sort->execute([$albumId]);
            $last = $sort->fetchColumn();
            $sort->closeCursor();

            $values = [
                'album_id' => $albumId,
                'sort_order' => is_numeric($last) ? min((int) $last + 1, 2147483647) : 0,
            ];
            foreach ($source as $column => $value) {
                if (is_string($column) && preg_match('/^\w+$/D', $column) && !in_array($column, self::NOT_COPIED, true)) {
                    $values[$column] = $value;
                }
            }
            $pdo->prepare(sprintf(
                'INSERT INTO images(`%s`) VALUES(%s)',
                implode('`, `', array_keys($values)),
                implode(', ', array_fill(0, count($values), '?'))
            ))->execute(array_values($values));
            $newId = (int) $pdo->lastInsertId();

            $this->copyRows('image_location', 'location_id', $sourceId, $newId);
            $this->copyRows('image_custom_fields', 'field_type_id, field_value_id, custom_value, is_override', $sourceId, $newId);

            $protected = $this->storage->isImageProtected($newId);
            $variants = $pdo->prepare('SELECT * FROM image_variants WHERE image_id = ?');
            $variants->execute([$sourceId]);
            $insert = $pdo->prepare('INSERT INTO image_variants(image_id, variant, format, path, width, height, size_bytes) VALUES(?, ?, ?, ?, ?, ?, ?)');
            $hasPreview = false;
            foreach ($variants->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $path = $this->copyVariant($row, $newId, $protected);
                if ($path === null) {
                    continue;
                }
                $copied[] = $path;
                $insert->execute([$newId, $row['variant'], $row['format'], $path, $row['width'], $row['height'], $row['size_bytes']]);
                $hasPreview = $hasPreview || ($row['variant'] === 'sm' && $row['format'] === 'jpg');
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($copied as $path) {
                $this->storage->deleteVariantCopies($path);
            }
            throw $e;
        }

        return ['id' => $newId, 'complete' => $this->complete($newId, $protected, $hasPreview)];
    }

    /**
     * Give one variant row its own file, named after $imageId, in the storage
     * root that matches $protected.
     *
     * @param array<string, mixed> $row image_variants row (variant, format, path)
     * @return string|null The new database path, or null when nothing was copied.
     */
    public function copyVariant(array $row, int $imageId, bool $protected): ?string
    {
        $variant = (string) $row['variant'];
        $format = (string) $row['format'];
        // Blur belongs to protected albums only, LQIP to public ones only.
        if ($variant === ($protected ? 'lqip' : 'blur') || !preg_match('/^[a-z0-9_-]+\.[a-z]+$/iD', $variant . '.' . $format)) {
            return null;
        }
        $sourceName = basename(str_replace('\\', '/', (string) $row['path']));
        if (!preg_match('/^\d+_[a-z0-9_-]+\.[a-z]+$/iD', $sourceName)) {
            return null;
        }

        // Blur previews are public by design.
        $target = $this->storage->directoryForProtection($protected && $variant !== 'blur') . "/{$imageId}_{$variant}.{$format}";
        foreach ([true, false] as $private) {
            $source = $this->storage->directoryForProtection($private) . '/' . $sourceName;
            if (!is_file($source) || (int) filesize($source) === 0) {
                continue;
            }
            $temporary = dirname($target) . "/{$imageId}_{$variant}.tmp-" . bin2hex(random_bytes(6)) . '.' . $format;
            if (@copy($source, $temporary) && filesize($temporary) === filesize($source) && @rename($temporary, $target)) {
                return "/media/{$imageId}_{$variant}.{$format}";
            }
            UploadService::safeUnlink($temporary);
            throw new \RuntimeException('Cannot copy image variant ' . $sourceName);
        }
        return null;
    }

    /** Copy the rows of a per-image table; installs without that table have none. */
    private function copyRows(string $table, string $columns, int $sourceId, int $newId): void
    {
        try {
            $this->db->pdo()->prepare("INSERT INTO {$table}(image_id, {$columns}) SELECT {$newId}, {$columns} FROM {$table} WHERE image_id = ?")
                ->execute([$sourceId]);
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table')) {
                throw $e;
            }
        }
    }

    /**
     * The album page needs a preview at once; the queue makes everything else.
     *
     * @return bool Whether every size exists or will be made by the queue.
     */
    private function complete(int $imageId, bool $protected, bool $hasPreview): bool
    {
        $queued = $this->attempt($imageId, fn () => (new ImageJobQueue($this->db))->enqueue($imageId));
        $uploads = new UploadService($this->db);
        if (!$hasPreview) {
            $this->attempt($imageId, static fn () => $uploads->generateVariantsForImage($imageId, false, 'sm', 'jpg'));
        }
        if ($protected) {
            $this->attempt($imageId, static fn () => $uploads->generateBlurredVariant($imageId));
        }
        return $queued || $this->hasEveryVariant($imageId, $protected);
    }

    /** The photo is already saved: a failed step must not stop the next ones. */
    private function attempt(int $imageId, callable $step): bool
    {
        try {
            $step();
            return true;
        } catch (\Throwable $e) {
            Logger::warning('Attached photo not fully generated yet', ['image_id' => $imageId, 'error' => $e->getMessage()], 'upload');
            return false;
        }
    }

    private function hasEveryVariant(int $imageId, bool $protected): bool
    {
        [$formats, $variants] = (new VariantMaintenanceService($this->db))->resolveEnabledFormatsAndVariants(new SettingsService($this->db));
        $expected = $protected ? ['blur.jpg'] : [];
        foreach ($variants as $variant) {
            foreach ($formats as $format) {
                $expected[] = $variant . '.' . $format;
            }
        }
        $rows = $this->db->pdo()->prepare('SELECT variant, format FROM image_variants WHERE image_id = ?');
        $rows->execute([$imageId]);
        $existing = array_map(static fn (array $row): string => $row['variant'] . '.' . $row['format'], $rows->fetchAll(\PDO::FETCH_ASSOC));
        return array_diff($expected, $existing) === [];
    }
}
