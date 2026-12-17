<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Imaging\JpegStructure;
use App\Support\Database;
use App\Support\Logger;
use App\Traits\RegistersImageVariants;
use RuntimeException;

class UploadService
{
    use RegistersImageVariants;

    /** Maximum total pixel count accepted (decompression-bomb guard, ~40 megapixel). */
    public const MAX_IMAGE_PIXELS = 40000000;

    /**
     * Largest upload PHP accepts: the smaller of upload_max_filesize and
     * post_max_size, in bytes (0: no limit). The upload area uses it to
     * downscale in the browser only the files the server would reject.
     */
    public static function maxUploadBytes(): int
    {
        $limits = [];
        foreach (['upload_max_filesize', 'post_max_size'] as $directive) {
            $value = trim((string) ini_get($directive));
            if ($value === '' || !preg_match('/^(\d+)\s*([kmg]?)/i', $value, $match)) {
                continue;
            }
            $bytes = (int) $match[1] * match (strtolower($match[2])) {
                'g' => 1024 ** 3,
                'm' => 1024 ** 2,
                'k' => 1024,
                default => 1,
            };
            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }
        return $limits === [] ? 0 : min($limits);
    }

    // HEIC/HEIF (#109) are accepted only when the server can actually decode
    // them (ImageEngine::capabilities()['heif_read']); validateImageFile()
    // gates on that so we never store an original we can't turn into web
    // variants. Originals keep their .heic/.heif extension; variants are jpg/
    // webp/avif/jxl as usual.
    private array $allowed = [
        'image/jpeg' => '.jpg',
        'image/png'  => '.png',
        'image/webp' => '.webp',
        'image/heic' => '.heic',
        'image/heif' => '.heif',
    ];

    // Magic number signatures for image validation
    private array $magicNumbers = [
        'image/jpeg' => ["\xFF\xD8\xFF"],
        'image/png' => ["\x89\x50\x4E\x47\x0D\x0A\x1A\x0A"],
        'image/webp' => ["RIFF", "WEBP"], // RIFF...WEBP
        'image/gif' => ["GIF87a", "GIF89a"],
        // HEIC/HEIF are ISO-BMFF: the 'ftyp' box sits at byte offset 4 (not 0),
        // so it's matched specially in validateImageFile().
        'image/heic' => ["ftyp"],
        'image/heif' => ["ftyp"],
    ];

    public function __construct(private Database $db)
    {
    }

    /**
     * Apply process-global Imagick resource limits so a crafted image cannot
     * exhaust host memory/disk during decode. Static + idempotent; safe to call
     * before every Imagick instantiation. No-op when the extension is absent.
     */
    public static function applyImagickLimits(): void
    {
        if (!class_exists('\Imagick')) {
            return;
        }
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 512 * 1024 * 1024);   // 512 MB
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MAP, 1024 * 1024 * 1024);     // 1 GB
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_AREA, self::MAX_IMAGE_PIXELS);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_DISK, 2 * 1024 * 1024 * 1024); // 2 GB
    }

    /**
     * Delete a file only when it resolves inside an allowed base directory
     * (storage/, system temp, or the public media tree). Prevents a tainted
     * path from ever reaching unlink() outside these roots (CWE-22 hardening).
     */
    public static function safeUnlink(string $path): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }

        $allowedRoots = [
            realpath(dirname(__DIR__, 2) . '/storage') ?: '',
            realpath(dirname(__DIR__, 2) . '/public/media') ?: '',
            realpath(sys_get_temp_dir()) ?: '',
        ];

        foreach ($allowedRoots as $root) {
            if ($root !== '' && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                // nosemgrep: this IS the confinement guard — $real is
                // realpath()-resolved and verified to live under an allowed
                // root before deletion; callers route here precisely so the
                // unlink cannot traverse outside storage/public-media/temp.
                return @unlink($real); // nosemgrep
            }
        }

        Logger::warning('UploadService: refused unlink outside allowed roots', ['path' => $path], 'security');
        return false;
    }

    /**
     * Delete an image original from disk only when no images row still
     * references the same file. Originals are SHARED by design: identical
     * uploads dedupe onto one storage/originals/{sha1}.{ext} file and
     * attachExisting() copies original_path into the new row — a raw unlink
     * after deleting a single row would destroy the source for every
     * surviving reference (variants could never be regenerated again).
     *
     * Call AFTER the owning images row(s) have been deleted from the DB.
     * Returns true when the file is gone or intentionally kept (still
     * referenced), false when it is still on disk: the unlink failed, or the
     * file was in use and the image job queue will try again.
     */
    public static function deleteOriginalIfUnreferenced(Database $db, string $originalPath, float $wait = 5.0): bool
    {
        $originalPath = trim($originalPath);
        if ($originalPath === '') {
            return true; // legacy blank row — nothing on disk to clean up
        }

        $lock = self::lockOriginal(basename($originalPath), $wait);
        if ($lock === null) {
            Logger::warning('UploadService: original is in use, deletion postponed', ['path' => $originalPath], 'upload');
            (new ImageJobQueue($db))->postponeOriginalCleanup($originalPath);
            return false;
        }
        try {
            return self::deleteUnreferencedOriginal($db, $originalPath);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Uploading a file and deleting its last reference touch the same shared
     * original: both hold this lock. Null when it stays busy past $wait seconds.
     *
     * @return resource|null
     */
    private static function lockOriginal(string $basename, float $wait)
    {
        $dir = \App\Support\ImageProcessingLock::directory();
        ImagesService::ensureDir($dir);
        // One file per bucket, not per photo
        $bucket = substr(md5(pathinfo($basename, PATHINFO_FILENAME)), 0, 2);
        $lock = @fopen($dir . '/original-' . $bucket . '.lock', 'c');
        if ($lock === false) {
            return null;
        }
        $deadline = microtime(true) + $wait;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                return null;
            }
            usleep(50000);
        }
        return $lock;
    }

    private static function deleteUnreferencedOriginal(Database $db, string $originalPath): bool
    {
        $stmt = $db->pdo()->prepare('SELECT 1 FROM images WHERE original_path = :p LIMIT 1');
        $stmt->execute([':p' => $originalPath]);
        if ($stmt->fetchColumn() !== false) {
            return true; // still referenced by another image — keep the bytes
        }

        // Resolve against the same candidate locations generateVariantsForImage()
        // uses: legacy installs stored '/media/originals/…' (lives under public/)
        // while current ones store '/storage/originals/…'. Delete every copy we
        // find — no DB row references this original anymore.
        $root = dirname(__DIR__, 2);
        $candidates = array_unique([
            $root . '/' . ltrim($originalPath, '/'),
            $root . '/public/' . ltrim($originalPath, '/'),
            $root . '/storage/originals/' . basename($originalPath),
        ]);

        $ok = true;
        foreach ($candidates as $abs) {
            if (is_file($abs) && !self::safeUnlink($abs)) {
                $ok = false;
            }
        }
        return $ok; // true also when nothing was found (already gone)
    }

    /**
     * True when the CURRENT runtime can actually produce the given variant
     * format through generateVariantsForImage()'s encoder chain (Imagick →
     * libvips → GD). Mirrors that chain exactly — including the
     * CIMAISE_DISABLE_IMAGICK opt-out, which raw ImageEngine capabilities do
     * not know about — so maintenance never counts a format the generator
     * cannot emit (that would flag every image as perpetually "missing" and
     * re-scan the whole library on each daily run).
     */
    public static function canGenerateFormat(string $format): bool
    {
        $caps = \App\Services\Imaging\ImageEngine::capabilities();
        $raw = function_exists('envv') ? envv('CIMAISE_DISABLE_IMAGICK', 'false') : ($_ENV['CIMAISE_DISABLE_IMAGICK'] ?? 'false');
        $imagickUsable = $caps['imagick']
            && !(is_bool($raw) ? $raw : filter_var((string)$raw, FILTER_VALIDATE_BOOLEAN));

        return match ($format) {
            'jpg', 'jpeg' => true, // GD baseline — the installer requires ext-gd
            'webp' => $imagickUsable || $caps['vips'] || \function_exists('imagewebp'),
            'avif' => (($imagickUsable || $caps['vips']) && $caps['avif_write']) || \function_exists('imageavif'),
            default => false, // jxl & co. are CLI-only (images:generate)
        };
    }

    /**
     * Validates file using both MIME type detection and magic number verification
     */
    private function validateImageFile(string $filePath): string
    {
        // 1. Check if file exists and is readable
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('File not accessible');
        }

        // 2. Check file size (prevent DoS attacks)
        $fileSize = filesize($filePath);
        if ($fileSize === false || $fileSize > 50 * 1024 * 1024) { // 50MB limit
            throw new RuntimeException('File too large');
        }

        if ($fileSize < 12) { // Minimum size for valid image headers
            throw new RuntimeException('File too small to be a valid image');
        }

        // 3. Detect MIME type using fileinfo
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $filePath);
        finfo_close($finfo);

        if (!$detectedMime || !isset($this->allowed[$detectedMime])) {
            throw new RuntimeException('Unsupported file type: ' . ($detectedMime ?: 'unknown'));
        }

        // 3b. HEIC/HEIF (#109) is accepted only when the server can decode it,
        // so we never store an original we can't turn into web variants.
        $isHeif = $detectedMime === 'image/heic' || $detectedMime === 'image/heif';
        if ($isHeif && !\App\Services\Imaging\ImageEngine::capabilities()['heif_read']) {
            Logger::warning('HEIC upload rejected: no libheif / Imagick HEIC delegate', ['mime' => $detectedMime], 'upload');
            throw new RuntimeException('HEIC/HEIF is not supported on this server.');
        }

        // 4. Validate magic numbers (file header signatures)
        $fileHeader = file_get_contents($filePath, false, null, 0, 12);
        if ($fileHeader === false) {
            throw new RuntimeException('Cannot read file header');
        }

        $isValidMagic = false;
        if (isset($this->magicNumbers[$detectedMime])) {
            foreach ($this->magicNumbers[$detectedMime] as $signature) {
                if ($detectedMime === 'image/webp') {
                    // WebP has RIFF at start and WEBP at offset 8
                    if (str_starts_with($fileHeader, 'RIFF') && str_contains($fileHeader, 'WEBP')) {
                        $isValidMagic = true;
                        break;
                    }
                } elseif ($isHeif) {
                    // HEIC/HEIF are ISO-BMFF: the 'ftyp' box marker sits at byte
                    // offset 4, not at the start of the file.
                    if (substr($fileHeader, 4, 4) === 'ftyp') {
                        $isValidMagic = true;
                        break;
                    }
                } elseif (str_starts_with($fileHeader, (string) $signature)) {
                    $isValidMagic = true;
                    break;
                }
            }
        }

        if (!$isValidMagic) {
            throw new RuntimeException('File header does not match expected format');
        }

        // 5./6. Read + validate dimensions. getimagesize() can't read HEIC, so
        // readImageDimensions() falls back to Imagick for those.
        [$width, $height] = $this->readImageDimensions($filePath, $detectedMime) ?? [0, 0];
        if ($width <= 0 || $height <= 0 || $width > 20000 || $height > 20000) {
            throw new RuntimeException('Invalid image file - cannot read dimensions');
        }

        // 6b. Decompression-bomb guard: cap total pixel count before any GD/Imagick
        // decode runs. A small, highly-compressible file can declare huge dimensions
        // and exhaust memory when decoded. 40 MP is generous for photography.
        if ($width * $height > self::MAX_IMAGE_PIXELS) {
            throw new RuntimeException('Image resolution too high');
        }

        return $detectedMime;
    }

    /**
     * Read [width, height] for an image. Uses getimagesize() for standard
     * formats and falls back to Imagick (header-only ping) for HEIC/HEIF,
     * which getimagesize() cannot decode. Returns null when undeterminable.
     *
     * @return array{0:int,1:int}|null
     */
    private function readImageDimensions(string $path, string $mime): ?array
    {
        $isHeif = $mime === 'image/heic' || $mime === 'image/heif';
        if (!$isHeif) {
            $info = @getimagesize($path);
            return $info === false ? null : [(int) $info[0], (int) $info[1]];
        }
        // HEIC/HEIF: prefer libvips (header/sequential, bomb-safe) so vips-only
        // hosts can measure admitted HEIC. Aligns with the heif_read gate
        // (vips-OR-Imagick). Falls back to Imagick pingImage, then null.
        $vipsDims = \App\Services\Imaging\ImageEngine::dimensions($path);
        if ($vipsDims !== null) {
            return $vipsDims;
        }
        if (class_exists(\Imagick::class) && !$this->imagickDisabled()) {
            try {
                $im = new \Imagick();
                $im->pingImage($path); // headers only — no full decode (bomb-safe)
                $g = $im->getImageGeometry();
                $im->clear();
                $w = (int) ($g['width'] ?? 0);
                $h = (int) ($g['height'] ?? 0);
                return ($w > 0 && $h > 0) ? [$w, $h] : null;
            } catch (\Throwable) {
                return null;
            }
        }
        return null;
    }

    public function ingestAlbumUpload(int $albumId, array $file, ?string $uploadToken = null): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload error: ' . $this->getUploadErrorMessage($file['error'] ?? UPLOAD_ERR_NO_FILE));
        }

        $tmp = $file['tmp_name'];
        if (empty($tmp)) {
            throw new RuntimeException('No temporary file provided');
        }

        // SECURITY: Comprehensive file validation with magic number check
        $mime = $this->validateImageFile($tmp);

        $hash = sha1_file($tmp) ?: bin2hex(random_bytes(20));
        $ext = $this->allowed[$mime];
        $storageDir = dirname(__DIR__, 2) . '/storage/originals';
        ImagesService::ensureDir($storageDir);
        $dest = $storageDir . '/' . $hash . $ext;

        $lock = self::lockOriginal(basename($dest), 60.0);
        if ($lock === null) {
            throw new RuntimeException('The same photo is already being uploaded. Try again.');
        }
        try {
            [$imageId, $width, $height] = $this->storeOriginal($albumId, $tmp, $dest, $hash, $mime);
        } finally {
            fclose($lock);
        }
        $pdo = $this->db->pdo();
        if ($uploadToken !== null) {
            (new ImageJobQueue($this->db))->trackUpload($imageId, $uploadToken);
        }

        // Generate preview outside the web root when the album is protected.
        $albumFlagsStmt = $pdo->prepare('SELECT is_nsfw, password_hash FROM albums WHERE id = :id');
        $albumFlagsStmt->execute([':id' => $albumId]);
        $albumFlags = $albumFlagsStmt->fetch() ?: [];
        $albumFlagsStmt->closeCursor();
        $isProtectedAlbum = (int)($albumFlags['is_nsfw'] ?? 0) === 1 || !empty($albumFlags['password_hash']);
        $protectedStorage = new ProtectedMediaStorage($this->db);
        $mediaDir = $protectedStorage->directoryForProtection($isProtectedAlbum);
        ImagesService::ensureDir($mediaDir);
        $settingsSvc = new \App\Services\SettingsService($this->db);
        $defaults = $settingsSvc->defaults();

        $previewSettings = $settingsSvc->get('image.preview', $defaults['image.preview']);
        if (!is_array($previewSettings)) {
            $previewSettings = $defaults['image.preview'];
        }
        $previewW = (int)($previewSettings['width'] ?? 480);
        $previewPath = $mediaDir . '/' . $imageId . '_sm.jpg';
        $preview = ImagesService::generateJpegPreview($dest, $previewPath, $previewW);
        // generateJpegPreview() routes through GD/getimagesize() which cannot
        // read HEIC/HEIF, so it returns null for iPhone originals. Fall back to
        // the HEIC-capable variant path (ImageEngine::encode via vips/Imagick),
        // which writes the SAME jpg sm preview. Protected/NSFW media stays in
        // $mediaDir, so the path resolution is unchanged.
        $isHeifOriginal = $mime === 'image/heic' || $mime === 'image/heif';
        if (!$preview && $isHeifOriginal
            && $this->resizeWithImagickOrGd($dest, $previewPath, $previewW, 'jpg', 82)
            && is_file($previewPath)) {
            $preview = $previewPath;
        }
        if ($preview) {
            // The URL stays stable; MediaController maps it to public/ or
            // storage/protected-media after checking album access.
            $relUrl = "/media/{$imageId}_sm.jpg";
            $previewSize = @getimagesize($preview) ?: [$previewW, 0];
            $replaceKeyword = $this->db->replaceKeyword();
            $this->db->execute(sprintf('%s INTO image_variants(image_id, variant, format, path, width, height, size_bytes) VALUES(?,?,?,?,?,?,?)', $replaceKeyword), [$imageId,'sm','jpg',$relUrl,$previewW,$previewSize[1], (int)filesize($preview)]);
            $previewRel = $relUrl;
        } else {
            $previewRel = null;
        }

        // Fetch album settings for cover check
        $coverCheck = $pdo->prepare('SELECT cover_image_id FROM albums WHERE id = :id');
        $coverCheck->execute([':id' => $albumId]);
        $album = $coverCheck->fetch();
        $coverCheck->closeCursor();

        // Set as cover if album doesn't have one yet
        if ($album && !$album['cover_image_id']) {
            $this->db->execute('UPDATE albums SET cover_image_id = :imageId WHERE id = :albumId', [':imageId' => $imageId, ':albumId' => $albumId]);
        }

        $queue = new ImageJobQueue($this->db);
        if (SettingsService::boolean($settingsSvc->get('image.variants_async', true), true)) {
            $queue->enqueue($imageId);
        } else {
            try {
                $queue->runSynchronously($imageId);
            } catch (\Throwable $e) {
                Logger::warning('Synchronous variant generation failed, queued for retry', ['image_id' => $imageId, 'error' => $e->getMessage()], 'upload');
            }
        }

        return ['id' => $imageId,'path' => $dest,'mime' => $mime,'width' => $width,'height' => $height,'preview_url' => $previewRel];
    }

    /**
     * Store the uploaded file as a shared original and insert its image row.
     * The caller holds the lock of this original.
     *
     * @return array{0: int, 1: int, 2: int} Image ID, width, height
     */
    private function storeOriginal(int $albumId, string $tmp, string $dest, string $hash, string $mime): array
    {
        $relativePath = str_replace(dirname(__DIR__, 2), '', $dest);
        // A file with this hash may already be stored and hold EXIF edits made in
        // the admin: it is the same photo, so keep the stored copy.
        $reused = false;
        if (is_file($dest)) {
            try {
                $this->validateImageFile($dest);
                $reused = self::isIntactCopy($dest, $tmp, $hash, $mime);
            } catch (RuntimeException) {
                // damaged copy: replace it
            }
        }
        $uploadedExif = $reused ? (new \App\Services\ExifService($this->db))->extract($tmp) : [];

        if ($reused) {
            self::safeUnlink($tmp);
        } else {
            $this->publishOriginal($tmp, $dest);
        }

        // HEIC-aware: getimagesize() can't read HEIC, so use the helper that
        // falls back to Imagick for those originals.
        [$width, $height] = $this->readImageDimensions($dest, $mime) ?? [0, 0];
        // Extract EXIF and map lookups (best effort)
        $exifSvc = new \App\Services\ExifService($this->db);
        $exif = $exifSvc->extract($dest);
        if ($reused && (int)($uploadedExif['Orientation'] ?? 1) > 1 && !$exifSvc->hasExifBlock($dest)) {
            // Rotating with GD dropped the EXIF of the stored copy: read the new
            // upload instead. The stored pixels are already upright. A copy that
            // still has a block may hold edits, removed values included.
            $exif = ['Orientation' => 1] + $uploadedExif;
        }
        $map = $exifSvc->mapToLookups($exif);

        // Normalize image orientation if needed
        if (isset($exif['Orientation']) && $exif['Orientation'] > 1) {
            $exifSvc->normalizeOrientation($dest, (int)$exif['Orientation']);
            // Re-read dimensions after rotation via the HEIC-aware reader
            // (bare getimagesize() can't measure HEIC originals). Keep prior
            // values if the re-read fails — never zero out the dimensions.
            $redims = $this->readImageDimensions($dest, $mime);
            if ($redims !== null) {
                [$width, $height] = $redims;
            }
        }

        // Insert DB record with EXIF editor fields
        $insertSql = 'INSERT INTO images(
            album_id, original_path, file_hash, width, height, mime, alt_text, caption, exif,
            camera_id, lens_id, iso, shutter_speed, aperture, sort_order,
            exif_make, exif_model, exif_lens_maker, exif_lens_model, software,
            focal_length, exposure_bias, flash, white_balance, exposure_program,
            metering_mode, exposure_mode, date_original, color_space, contrast,
            saturation, sharpness, scene_capture_type, light_source,
            gps_lat, gps_lng, artist, copyright
        ) VALUES(
            :a, :p, :h, :w, :h2, :m, NULL, NULL, :exif,
            :cam, :lens, :iso, :sh, :ap, :s,
            :exif_make, :exif_model, :exif_lens_maker, :exif_lens_model, :software,
            :focal_length, :exposure_bias, :flash, :white_balance, :exposure_program,
            :metering_mode, :exposure_mode, :date_original, :color_space, :contrast,
            :saturation, :sharpness, :scene_capture_type, :light_source,
            :gps_lat, :gps_lng, :artist, :copyright
        )';

        $sortStmt = $this->db->pdo()->prepare('SELECT MAX(sort_order) FROM images WHERE album_id = ?');
        $sortStmt->execute([$albumId]);
        $lastPosition = $sortStmt->fetchColumn();
        $sortStmt->closeCursor();

        $values = [
            ':a' => $albumId,
            ':p' => $relativePath,
            ':h' => $hash,
            ':w' => $width,
            ':h2' => $height,
            ':m' => $mime,
            ':exif' => json_encode($exif, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}',
            ':cam' => $map['camera_id'],
            ':lens' => $map['lens_id'],
            ':sh' => self::exifText($exifSvc->formatShutterSpeed($exif['ExposureTime'] ?? null), 40),
            // Positions may not exceed a signed 32-bit INT
            ':s' => is_numeric($lastPosition) ? min((int)$lastPosition + 1, 2147483647) : 0,
        ] + self::exifColumns($exif);

        try {
            $this->db->execute($insertSql, $values);
        } catch (\Throwable $e) {
            // The lock is already held here
            self::deleteUnreferencedOriginal($this->db, $relativePath);
            throw $e;
        }

        return [(int)$this->db->pdo()->lastInsertId(), $width, $height];
    }

    /**
     * Whether the stored original may stand for an upload with the same hash.
     * Only JPEGs are edited after storing (EXIF); any other difference is damage,
     * or a rotation that is done again on the new file.
     */
    private static function isIntactCopy(string $stored, string $uploaded, string $hash, string $mime): bool
    {
        if (sha1_file($stored) === $hash) {
            return true;
        }
        // An upload that itself lacks its end cannot repair anything
        return $mime === 'image/jpeg'
            && (JpegStructure::isComplete($stored) || !JpegStructure::isComplete($uploaded));
    }

    /**
     * Move the upload beside the original and rename: other photos may share
     * this original, so it is never seen, or left, half written.
     */
    private function publishOriginal(string $tmp, string $dest): void
    {
        $staged = $dest . '.tmp-' . bin2hex(random_bytes(6));
        $size = filesize($tmp);
        try {
            // Fallback for CLI env, then copy (works across filesystems)
            if (!@move_uploaded_file($tmp, $staged) && !@rename($tmp, $staged)) {
                if (!@copy($tmp, $staged)) {
                    throw new RuntimeException('Failed to move uploaded file');
                }
                if (!self::safeUnlink($tmp)) {
                    Logger::warning('UploadService: Failed to cleanup temp file after copy', [
                        'tmp' => $tmp,
                        'dest' => $dest,
                    ], 'upload');
                }
            }
            clearstatcache();
            if (!is_file($staged) || filesize($staged) !== $size) {
                throw new RuntimeException('File upload verification failed');
            }
            // Re-validate the moved file for additional security
            try {
                $this->validateImageFile($staged);
            } catch (RuntimeException $e) {
                throw new RuntimeException('File validation failed after upload: ' . $e->getMessage(), $e->getCode(), $e);
            }
            if (!@rename($staged, $dest)) {
                throw new RuntimeException('Failed to store uploaded file');
            }
        } finally {
            if (is_file($staged)) {
                self::safeUnlink($staged);
            }
        }
    }

    /**
     * EXIF comes from the file: keep every value inside its MySQL column, so a
     * strange tag costs that tag and not the upload.
     *
     * @param array<string, mixed> $exif
     * @return array<string, mixed>
     */
    private static function exifColumns(array $exif): array
    {
        $int = static function (string $key) use ($exif): ?int {
            $value = $exif[$key] ?? null;
            $value = is_array($value) ? reset($value) : $value;
            return is_numeric($value) && abs((float)$value) <= 2147483647 ? (int)$value : null;
        };
        $decimal = static function (mixed $value, float $limit): ?float {
            return is_numeric($value) && is_finite((float)$value) && abs((float)$value) < $limit ? (float)$value : null;
        };
        $lat = $decimal($exif['GPS']['lat'] ?? null, 90.000001);
        $lng = $decimal($exif['GPS']['lng'] ?? null, 180.000001);

        return [
            ':iso' => $int('ISOSpeedRatings'),
            ':ap' => $decimal($exif['FNumber'] ?? null, 99.995),
            ':exif_make' => self::exifText($exif['Make'] ?? null, 255),
            ':exif_model' => self::exifText($exif['Model'] ?? null, 255),
            ':exif_lens_maker' => self::exifText($exif['LensMake'] ?? null, 255),
            ':exif_lens_model' => self::exifText($exif['LensModel'] ?? null, 255),
            ':software' => self::exifText($exif['Software'] ?? null, 255),
            ':focal_length' => $decimal($exif['FocalLength'] ?? null, 99999999.0),
            ':exposure_bias' => $decimal($exif['ExposureBiasValue'] ?? null, 999.995),
            ':flash' => $int('Flash'),
            ':white_balance' => $int('WhiteBalance'),
            ':exposure_program' => $int('ExposureProgram'),
            ':metering_mode' => $int('MeteringMode'),
            ':exposure_mode' => $int('ExposureMode'),
            ':date_original' => $exif['DateTimeOriginal'] ?? null,
            ':color_space' => $int('ColorSpace'),
            ':contrast' => $int('Contrast'),
            ':saturation' => $int('Saturation'),
            ':sharpness' => $int('Sharpness'),
            ':scene_capture_type' => $int('SceneCaptureType'),
            ':light_source' => $int('LightSource'),
            ':gps_lat' => $lng === null ? null : $lat,
            ':gps_lng' => $lat === null ? null : $lng,
            ':artist' => self::exifText($exif['Artist'] ?? null, 255),
            ':copyright' => self::exifText($exif['Copyright'] ?? null, 500),
        ];
    }

    private static function exifText(mixed $value, int $length): ?string
    {
        return is_scalar($value) && (string)$value !== '' ? mb_substr((string)$value, 0, $length) : null;
    }

    private function resizeWithImagick(string $src, string $dest, int $targetW, string $format, int $quality): bool
    {
        // Fast path (#109): libvips when available; on failure delegates to
        // resizeWithImagickOnly() (the Imagick body) — vips is tried once here,
        // never twice.
        if (\App\Services\Imaging\ImageEngine::encode($src, $dest, $targetW, $format, $quality, $this->envFlag('STRIP_EXIF', true))) {
            return true;
        }
        return $this->resizeWithImagickOnly($src, $dest, $targetW, $format, $quality);
    }

    /**
     * Imagick-only resize (no libvips fast-path prefix). Extracted from
     * resizeWithImagick() so resizeWithImagickOrGd()'s fallback can reach the
     * Imagick body without re-running ImageEngine::encode() a second time
     * (which already failed once at the top of resizeWithImagickOrGd).
     */
    private function resizeWithImagickOnly(string $src, string $dest, int $targetW, string $format, int $quality): bool
    {
        try {
            self::applyImagickLimits();
            $im = new \Imagick($src);
            $profile = \App\Services\Imaging\ColorProfile::convertToSrgb($im);
            $im->setInterlaceScheme(\Imagick::INTERLACE_JPEG);
            $im->thumbnailImage($targetW, 0);
            $im->setImageFormat($format);
            if ($format === 'webp' || $format === 'jpeg') {
                $im->setImageCompressionQuality($quality);
            } elseif ($format === 'avif') {
                $im->setOption('heic:quality', (string)$quality);
            }
            // Strip EXIF/metadata for privacy protection on generated variants
            // Original file keeps EXIF for archival purposes
            if ($this->envFlag('STRIP_EXIF', true)) {
                $im->stripImage();
            }
            if ($profile !== null) {
                $im->setImageProfile('icc', $profile);
            }
            @mkdir(dirname($dest), 0775, true);
            $ok = $im->writeImage($dest);
            $im->clear();
            return (bool)$ok;
        } catch (\Throwable $e) {
            Logger::warning('UploadService: Imagick resize failed', [
                'src' => $src,
                'format' => $format,
                'error' => $e->getMessage()
            ], 'upload');
            return false;
        }
    }

    private function resizeWithImagickOrGd(string $src, string $dest, int $targetW, string $format, int $quality): bool
    {
        // Fast path (#109): libvips when available (low-memory, reads HEIC).
        // Returns false when vips is absent/unable → fall through to Imagick/GD.
        if (\App\Services\Imaging\ImageEngine::encode($src, $dest, $targetW, $format, $quality, $this->envFlag('STRIP_EXIF', true))) {
            return true;
        }
        if (class_exists(\Imagick::class) && !$this->imagickDisabled()) {
            // encode() already attempted+failed above; call the Imagick-only
            // body directly to avoid a redundant second encode() pass.
            return $this->resizeWithImagickOnly($src, $dest, $targetW, $format, $quality);
        }
        // GD fallback JPEG only
        $info = @getimagesize($src);
        if (!$info) {
            return false;
        }
        [$w, $h] = $info;
        $ratio = $h > 0 ? $w / $h : 1;
        $newW = $targetW;
        $newH = (int)round($targetW / $ratio);
        $srcImg = match ($info['mime']) {
            'image/jpeg' => @imagecreatefromjpeg($src),
            'image/png' => @imagecreatefrompng($src),
            'image/gif' => @imagecreatefromgif($src),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : null,
            default => null,
        };
        if (!$srcImg) {
            return false;
        }
        $dst = imagecreatetruecolor($newW, $newH);
        imagecopyresampled($dst, $srcImg, 0, 0, 0, 0, $newW, $newH, $w, $h);
        @mkdir(dirname($dest), 0775, true);
        $ok = imagejpeg($dst, $dest, $quality);
        if ($ok) {
            \App\Services\Imaging\ColorProfile::copyJpegProfile($src, $dest);
        }
        imagedestroy($srcImg);
        imagedestroy($dst);
        return $ok;
    }

    /**
     * GD fallback encoder for webp/avif variants (hosts without Imagick and
     * libvips). One shared body for both formats so they can never drift.
     */
    private function resizeWithGd(string $src, string $dest, int $targetW, int $quality, string $format): bool
    {
        $info = @getimagesize($src);
        if (!$info) {
            return false;
        }
        [$w, $h] = $info;
        $ratio = $h > 0 ? $w / $h : 1;
        $newW = $targetW;
        $newH = (int)round($targetW / $ratio);
        $srcImg = match ($info['mime']) {
            'image/jpeg' => @imagecreatefromjpeg($src),
            'image/png' => @imagecreatefrompng($src),
            'image/gif' => @imagecreatefromgif($src),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : null,
            default => null,
        };
        if (!$srcImg) {
            return false;
        }
        $dst = imagecreatetruecolor($newW, $newH);

        // Preserve transparency for PNG sources
        if ($info['mime'] === 'image/png') {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
        }

        imagecopyresampled($dst, $srcImg, 0, 0, 0, 0, $newW, $newH, $w, $h);
        @mkdir(dirname($dest), 0775, true);
        // AVIF speed 7: libaom's default (6) is drastically slower for a few
        // percent of size — on GD-only hosts the avif encode dominates the
        // whole upload/cron pass.
        $ok = $format === 'avif'
            ? imageavif($dst, $dest, $quality, 7)
            : imagewebp($dst, $dest, $quality);
        imagedestroy($srcImg);
        imagedestroy($dst);
        return $ok;
    }

    /**
     * The worker and admin UI use the same enabled size/format matrix.
     * @return array{breakpoints: array<string, mixed>, formats: list<string>}
     */
    public static function variantConfiguration(SettingsService $settings): array
    {
        $defaults = $settings->defaults();
        $formats = $settings->get('image.formats', $defaults['image.formats']);
        $breakpoints = $settings->get('image.breakpoints', $defaults['image.breakpoints']);
        $formats = is_array($formats) && $formats ? $formats : $defaults['image.formats'];
        $breakpoints = is_array($breakpoints) && $breakpoints ? $breakpoints : $defaults['image.breakpoints'];
        $formats = array_map(static fn ($enabled) => filter_var($enabled, FILTER_VALIDATE_BOOLEAN), $formats);
        if (!array_filter($formats)) { $formats['jpg'] = true; }
        $enabled = array_values(array_filter(['avif', 'webp', 'jpg', 'jxl'], static fn ($fmt) => ($formats[$fmt] ?? false)
            && ($fmt !== 'jxl' || \App\Services\Imaging\ImageEngine::jxlWritable())));
        return ['breakpoints' => $breakpoints, 'formats' => $enabled];
    }

    /**
     * Generate configured variants, optionally restricted for on-demand media requests.
     * @return array{generated: int, failed: int, skipped: int}
     * @param callable(int, int, string): void|null $progress Completed steps, total, current variant.
     */
    public function generateVariantsForImage(int $imageId, bool $force = false, ?string $onlyVariant = null, ?string $onlyFormat = null, ?callable $progress = null): array
    {
        return \App\Support\ImageProcessingLock::run($imageId,
            fn () => $this->generateVariantsUnlocked($imageId, $force, $onlyVariant, $onlyFormat, $progress));
    }

    /** @return array{generated: int, failed: int, skipped: int} */
    private function generateVariantsUnlocked(int $imageId, bool $force, ?string $onlyVariant, ?string $onlyFormat, ?callable $progress): array
    {
        clearstatcache();
        $pdo = $this->db->pdo();

        // Get image details
        $stmt = $pdo->prepare(
            'SELECT i.*, a.is_nsfw AS album_is_nsfw, a.password_hash AS album_password_hash
             FROM images i
             JOIN albums a ON a.id = i.album_id
             WHERE i.id = ?'
        );
        $stmt->execute([$imageId]);
        $image = $stmt->fetch();
        $stmt->closeCursor();

        if (!$image) {
            throw new RuntimeException("Image {$imageId} not found");
        }

        // Try multiple possible locations for the source file
        $dbPath = $image['original_path'];
        $possiblePaths = [
            dirname(__DIR__, 2) . $dbPath,           // /media/originals/...
            dirname(__DIR__, 2) . '/public' . $dbPath, // /public/media/originals/...
            dirname(__DIR__, 2) . '/storage/originals/' . basename((string) $dbPath), // /storage/originals/...
        ];

        $originalPath = null;
        foreach ($possiblePaths as $path) {
            if (is_file($path)) {
                $originalPath = $path;
                break;
            }
        }

        if (!$originalPath) {
            throw new RuntimeException("Original file not found. Tried: " . implode(', ', $possiblePaths));
        }

        $existingStmt = $pdo->prepare('SELECT variant, format, path FROM image_variants WHERE image_id = ?');
        $existingStmt->execute([$imageId]);
        $existingVariants = [];
        foreach ($existingStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $key = $row['variant'] . '|' . $row['format'];
            $existingVariants[$key] = (string)($row['path'] ?? '');
        }

        // Get settings
        $settings = new \App\Services\SettingsService($this->db);
        $defaults = $settings->defaults();

        $configuration = self::variantConfiguration($settings);
        $quality = $settings->get('image.quality', $defaults['image.quality']);
        if (!is_array($quality) || !$quality) {
            $quality = $defaults['image.quality'];
        }
        $breakpoints = $configuration['breakpoints'];

        $isProtectedAlbum = (int)($image['album_is_nsfw'] ?? 0) === 1 || !empty($image['album_password_hash']);
        $protectedStorage = new ProtectedMediaStorage($this->db);
        $mediaDir = $protectedStorage->directoryForProtection($isProtectedAlbum);
        ImagesService::ensureDir($mediaDir);

        // A terminated encoder may leave temporary output, never a published file.
        foreach (glob($mediaDir . "/{$imageId}_*.tmp-*") ?: [] as $temporary) {
            self::safeUnlink($temporary);
        }

        $haveImagick = class_exists(\Imagick::class) && !$this->imagickDisabled();
        $stats = ['generated' => 0, 'failed' => 0, 'skipped' => 0];
        $enabledFormats = array_values(array_filter($configuration['formats'], static fn ($fmt) => $onlyFormat === null || $fmt === $onlyFormat));
        $total = count($enabledFormats) * count(array_filter(array_keys($breakpoints), static fn ($variant) => $onlyVariant === null || (string)$variant === $onlyVariant));

        foreach ($breakpoints as $variant => $targetW) {
            if ($onlyVariant !== null && (string)$variant !== $onlyVariant) {
                continue;
            }
            $targetW = max(1, (int)$targetW);
            foreach ($enabledFormats as $fmt) {
                $destRelUrl = "/media/{$imageId}_{$variant}.{$fmt}";
                $destPath = $mediaDir . "/{$imageId}_{$variant}.{$fmt}";
                $key = $variant . '|' . $fmt;
                if ($progress !== null) {
                    $progress($stats['generated'] + $stats['skipped'], $total, (string)$variant . '.' . $fmt);
                }

                // Check if variant already exists in DB
                $existsInDb = isset($existingVariants[$key]);

                // Skip regeneration only if:
                // 1. force is false AND
                // 2. DB record exists AND
                // 3. file exists on disk
                if (!$force && $existsInDb && is_file($destPath) && filesize($destPath) > 0) {
                    $stats['skipped']++;
                    continue;
                }

                // If file exists but NOT in DB (orphan file), delete it first
                if (is_file($destPath) && !$existsInDb) {
                    self::safeUnlink($destPath);
                }

                @mkdir(dirname($destPath), 0775, true);
                $finalPath = $destPath;
                $destPath = $mediaDir . '/' . $imageId . '_' . $variant . '.tmp-' . bin2hex(random_bytes(6)) . '.' . $fmt;
                $ok = false;

                // Generate based on format
                if ($fmt === 'jxl') {
                    $ok = \App\Services\Imaging\ImageEngine::encode($originalPath, $destPath, $targetW, $fmt, (int)($quality['jxl'] ?? 80), $this->envFlag('STRIP_EXIF', true));
                } elseif ($fmt === 'jpg') {
                    $ok = $this->resizeWithImagickOrGd($originalPath, $destPath, $targetW, 'jpeg', (int)($quality['jpg'] ?? 85));
                } else {
                    // 'webp' or 'avif' (narrowed by the if/elseif chain above).
                    // Same 3-tier chain for both: Imagick (which internally
                    // tries libvips first) → libvips alone → GD (PHP >= 8.1
                    // ships imageavif; imagewebp is much older). The GD tier
                    // matters on hosts whose web SAPI has neither extension —
                    // without it AVIF silently never generates and every
                    // request 404s and retries the encode.
                    $q = (int)($quality[$fmt] ?? ($fmt === 'webp' ? 75 : 50));
                    $gdFn = $fmt === 'webp' ? 'imagewebp' : 'imageavif';
                    if ($haveImagick) {
                        $ok = $this->resizeWithImagick($originalPath, $destPath, $targetW, $fmt, $q);
                    } elseif (\App\Services\Imaging\ImageEngine::encode($originalPath, $destPath, $targetW, $fmt, $q, $this->envFlag('STRIP_EXIF', true))) {
                        $ok = true; // libvips available without Imagick
                    } elseif (function_exists($gdFn)) {
                        $ok = $this->resizeWithGd($originalPath, $destPath, $targetW, $q, $fmt);
                    }
                }

                if ($ok && is_file($destPath) && filesize($destPath) > 0 && rename($destPath, $finalPath)) {
                    $destPath = $finalPath;
                    $oppositeDir = $protectedStorage->directoryForProtection(!$isProtectedAlbum);
                    // Route through safeUnlink so the deletion is confined to the
                    // allowed storage roots (path-traversal guard) instead of a
                    // raw unlink on a composed path.
                    self::safeUnlink($oppositeDir . "/{$imageId}_{$variant}.{$fmt}");
                    $size = (int)filesize($destPath);
                    // getimagesize() cannot read JPEG-XL: derive the dimensions
                    // from the source, never upscaled past its own width.
                    $fallbackW = (int)$image['width'] > 0 ? min($targetW, (int)$image['width']) : $targetW;
                    [$vw, $vh] = ($fmt === 'jxl' ? false : getimagesize($destPath)) ?: [$fallbackW, (int)round($fallbackW * (int)$image['height'] / max(1, (int)$image['width']))];
                    $replaceKeyword = $this->db->replaceKeyword();
                    $this->db->execute(sprintf('%s INTO image_variants(image_id, variant, format, path, width, height, size_bytes) VALUES(?,?,?,?,?,?,?)', $replaceKeyword), [$imageId, (string)$variant, (string)$fmt, $destRelUrl, (int)$vw, $vh, $size]);
                    $stats['generated']++;
                } else {
                    self::safeUnlink($destPath);
                    $stats['failed']++;
                    Logger::warning("UploadService: Failed to generate variant", [
                        'format' => $fmt,
                        'variant' => $variant,
                        'image_id' => $imageId
                    ], 'upload');
                }
            }
        }

        if ($progress !== null) {
            $progress($stats['generated'] + $stats['skipped'], $total, 'placeholder');
        }
        return $stats;
    }

    /**
     * Get human-readable upload error message
     */
    private function getUploadErrorMessage(int $errorCode): string
    {
        return match($errorCode) {
            UPLOAD_ERR_OK => 'No error',
            UPLOAD_ERR_INI_SIZE => 'File too large (exceeds upload_max_filesize)',
            UPLOAD_ERR_FORM_SIZE => 'File too large (exceeds MAX_FILE_SIZE)',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
            UPLOAD_ERR_EXTENSION => 'File upload stopped by extension',
            default => 'Unknown upload error (' . $errorCode . ')'
        };
    }

    /**
     * Imagick is opt-out via CIMAISE_DISABLE_IMAGICK=1 — set this when running
     * under a php-fpm whose Imagick build segfaults on real upload payloads
     * (macOS / Apple Silicon + ImageMagick 7.1.x is the known offender). GD is
     * always used as the fallback.
     */
    private function imagickDisabled(): bool
    {
        return $this->envFlag('CIMAISE_DISABLE_IMAGICK', false);
    }

    /**
     * Helper to parse boolean flags from environment with sane defaults.
     */
    private function envFlag(string $key, bool $default = false): bool
    {
        $fallback = $default ? 'true' : 'false';
        $raw = function_exists('envv') ? envv($key, $fallback) : ($_ENV[$key] ?? $fallback);
        if (is_bool($raw)) {
            return $raw;
        }
        return filter_var((string)$raw, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Generate a heavily blurred variant of an image for NSFW protection
     * This creates a server-side blur that cannot be bypassed with CSS tricks
     */
    public function generateBlurredVariant(int $imageId, bool $force = false): ?string
    {
        return \App\Support\ImageProcessingLock::run($imageId, fn () => $this->generateBlurredVariantUnlocked($imageId, $force));
    }

    private function generateBlurredVariantUnlocked(int $imageId, bool $force): ?string
    {
        $pdo = $this->db->pdo();

        $stmt = $pdo->prepare('SELECT * FROM images WHERE id = ?');
        $stmt->execute([$imageId]);
        $image = $stmt->fetch();
        $stmt->closeCursor();

        if (!$image) {
            return null;
        }

        // Find source file - prefer sm variant, fallback to original
        $mediaDir = dirname(__DIR__, 2) . '/public/media';
        $protectedStorage = new ProtectedMediaStorage($this->db);
        $smPath = $mediaDir . "/{$imageId}_sm.jpg";
        $privateSmPath = $protectedStorage->directoryForProtection(true) . "/{$imageId}_sm.jpg";

        $sourcePath = null;
        $triedPaths = [$smPath, $privateSmPath];
        if (is_file($smPath)) {
            $sourcePath = $smPath;
        } elseif (is_file($privateSmPath)) {
            $sourcePath = $privateSmPath;
        } else {
            // Try to find original
            $dbPath = $image['original_path'];
            $possiblePaths = [
                dirname(__DIR__, 2) . $dbPath,
                dirname(__DIR__, 2) . '/public' . $dbPath,
                dirname(__DIR__, 2) . '/storage/originals/' . basename((string) $dbPath),
            ];
            $triedPaths = array_merge($triedPaths, $possiblePaths);
            foreach ($possiblePaths as $path) {
                if (is_file($path)) {
                    $sourcePath = $path;
                    break;
                }
            }
        }

        if (!$sourcePath) {
            Logger::warning('UploadService: Source file not found for blur generation', [
                'image_id' => $imageId,
                'tried_paths' => $triedPaths
            ], 'upload');
            return null;
        }

        $destPath = $mediaDir . "/{$imageId}_blur.jpg";
        $destRelUrl = "/media/{$imageId}_blur.jpg";

        // Skip if exists and not forcing
        if (is_file($destPath) && !$force) {
            return $destRelUrl;
        }

        ImagesService::ensureDir($mediaDir);

        // Generate blurred image
        $ok = false;
        if (class_exists(\Imagick::class) && !$this->imagickDisabled()) {
            $ok = $this->generateBlurWithImagick($sourcePath, $destPath);
        } else {
            $ok = $this->generateBlurWithGd($sourcePath, $destPath);
        }

        if ($ok && is_file($destPath)) {
            [$w, $h] = getimagesize($destPath) ?: [0, 0];
            $size = (int)filesize($destPath);

            // Store as blur variant
            $replaceKeyword = $this->db->replaceKeyword();
            $this->db->execute(sprintf('%s INTO image_variants(image_id, variant, format, path, width, height, size_bytes) VALUES(?,?,?,?,?,?,?)', $replaceKeyword), [$imageId, 'blur', 'jpg', $destRelUrl, $w, $h, $size]);

            return $destRelUrl;
        }

        return null;
    }

    /**
     * Ensure a generic blur placeholder exists for protected media fallbacks.
     *
     * Returns the public URL path on success, or null if GD is unavailable
     * or the placeholder could not be allocated/written. The installer requires
     * ext-gd as a core extension, but this runtime guard prevents fatal errors
     * in misconfigured environments (e.g. Imagick-only PHP builds).
     */
    public function ensureBlurPlaceholder(): ?string
    {
        $mediaDir = dirname(__DIR__, 2) . '/public/media';
        ImagesService::ensureDir($mediaDir);

        $placeholderPath = $mediaDir . '/blur-placeholder.jpg';
        if (!is_file($placeholderPath)) {
            // Runtime GD guard: ensure the extension and required functions are loaded.
            // If GD is missing, gracefully return null so callers can degrade (CR-12).
            if (!extension_loaded('gd')
                || !function_exists('imagecreatetruecolor')
                || !function_exists('imagecolorallocate')
                || !function_exists('imagefilledrectangle')
                || !function_exists('imagejpeg')
                || !function_exists('imagedestroy')
            ) {
                Logger::warning('UploadService: GD extension unavailable, cannot create blur placeholder', [
                    'path' => $placeholderPath,
                ], 'upload');
                return null;
            }

            $image = imagecreatetruecolor(8, 8);
            if ($image === false) {
                Logger::warning('UploadService: Failed to allocate blur placeholder image', [], 'upload');
                return null;
            }

            $color = imagecolorallocate($image, 120, 120, 120);
            if ($color !== false) {
                imagefilledrectangle($image, 0, 0, 7, 7, $color);
            }

            $saved = imagejpeg($image, $placeholderPath, 60);
            imagedestroy($image);

            if (!$saved) {
                Logger::warning('UploadService: Failed to write blur placeholder image', [
                    'path' => $placeholderPath,
                ], 'upload');
                return null;
            }
        }

        return '/media/blur-placeholder.jpg';
    }

    /**
     * Generate blur using ImageMagick (high quality)
     */
    private function generateBlurWithImagick(string $src, string $dest): bool
    {
        try {
            self::applyImagickLimits();
            $im = new \Imagick($src);

            // Resize to small size first for performance
            $im->thumbnailImage(400, 0);

            // Apply heavy Gaussian blur (radius=0 means auto, sigma=30 is very blurry)
            $im->gaussianBlurImage(0, 30);

            // Reduce quality and colors to make it harder to reverse
            $im->setImageCompressionQuality(60);
            // Disable dithering (posterizeImage expects bool, not DitherMethod constant)
            $im->posterizeImage(64, false);

            // Apply slight pixelation for extra obscuring
            $origW = $im->getImageWidth();
            $origH = $im->getImageHeight();
            $im->scaleImage(40, 0);
            $im->scaleImage($origW, $origH);

            // Final blur pass
            $im->gaussianBlurImage(0, 15);

            // Strip EXIF/metadata for privacy protection
            if ($this->envFlag('STRIP_EXIF', true)) {
                $im->stripImage();
            }

            $im->setImageFormat('jpeg');
            $ok = $im->writeImage($dest);
            $im->clear();

            return (bool)$ok;
        } catch (\Throwable $e) {
            Logger::warning('UploadService: Imagick blur failed', ['error' => $e->getMessage()], 'upload');
            return false;
        }
    }

    /**
     * Generate blur using GD (fallback)
     */
    private function generateBlurWithGd(string $src, string $dest): bool
    {
        $info = @getimagesize($src);
        if (!$info) {
            return false;
        }

        [$w, $h] = $info;
        $srcImg = match ($info['mime']) {
            'image/jpeg' => @imagecreatefromjpeg($src),
            'image/png' => @imagecreatefrompng($src),
            'image/webp' => @imagecreatefromwebp($src),
            default => null,
        };

        if (!$srcImg) {
            return false;
        }

        // Resize to small for processing
        $smallW = min(400, $w);
        $smallH = (int)round($smallW * ($h / $w));
        $small = imagecreatetruecolor($smallW, $smallH);
        imagecopyresampled($small, $srcImg, 0, 0, 0, 0, $smallW, $smallH, $w, $h);
        imagedestroy($srcImg);

        // Apply pixelation by scaling down and up
        $pixelSize = 8;
        $pixelW = (int)ceil($smallW / $pixelSize);
        $pixelH = (int)ceil($smallH / $pixelSize);

        $pixelated = imagecreatetruecolor($pixelW, $pixelH);
        imagecopyresampled($pixelated, $small, 0, 0, 0, 0, $pixelW, $pixelH, $smallW, $smallH);

        $blurred = imagecreatetruecolor($smallW, $smallH);
        imagecopyresampled($blurred, $pixelated, 0, 0, 0, 0, $smallW, $smallH, $pixelW, $pixelH);

        imagedestroy($small);
        imagedestroy($pixelated);

        // Apply multiple Gaussian blur passes
        for ($i = 0; $i < 20; $i++) {
            imagefilter($blurred, IMG_FILTER_GAUSSIAN_BLUR);
        }

        // Reduce colors
        imagefilter($blurred, IMG_FILTER_SMOOTH, 10);

        $ok = imagejpeg($blurred, $dest, 60);
        imagedestroy($blurred);

        return $ok;
    }

    /**
     * Generate blurred variants for all images in an album
     */
    public function generateBlurredVariantsForAlbum(int $albumId, bool $force = false): array
    {
        $pdo = $this->db->pdo();

        $stmt = $pdo->prepare('SELECT id FROM images WHERE album_id = ?');
        $stmt->execute([$albumId]);
        $images = $stmt->fetchAll();

        $stats = ['generated' => 0, 'failed' => 0, 'skipped' => 0];

        $mediaDir = dirname(__DIR__, 2) . '/public/media';

        foreach ($images as $image) {
            // Check if blur file existed BEFORE generation to track stats correctly
            $existedBefore = is_file($mediaDir . "/{$image['id']}_blur.jpg");

            try {
                $blurPath = $this->generateBlurredVariant((int)$image['id'], $force);
            } catch (\Throwable $e) {
                // One image held by the worker (or failing) must not stop the
                // rest of the album; the worker's own job generates its blur.
                Logger::warning('Blurred variant skipped', ['image_id' => (int)$image['id'], 'error' => $e->getMessage()], 'upload');
                $blurPath = null;
            }
            if ($blurPath !== null) {
                if (!$force && $existedBefore) {
                    $stats['skipped']++;
                } else {
                    $stats['generated']++;
                }
            } else {
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * Backfill blur variants for all password-protected and NSFW albums that lack them.
     *
     * Walks every image belonging to a password-protected or NSFW (published) album and,
     * if no `blur` variant row exists in image_variants, dispatches generateBlurredVariant
     * to create one. Idempotent: existing blur variants are skipped (unless $force=true).
     *
     * Intended to be wired to a CLI command (e.g. `bin/console images:backfill-blur`) or
     * an admin-only maintenance route. Not exposed via routing here — see TODO below.
     *
     * @param bool $force Regenerate blur variants even if they already exist
     * @return int Number of blur variants actually generated by this call
     */
    public function backfillBlurForProtectedAlbums(bool $force = false): int
    {
        // TODO: wire this method to a CLI command (e.g. bin/console images:backfill-blur)
        // and/or an admin maintenance route so operators can run it on demand after upgrade.
        $pdo = $this->db->pdo();

        // When $force is true, process every image in protected/NSFW albums so that
        // existing blur variants can be rebuilt. The non-force path keeps the original
        // `iv.id IS NULL` filter for an idempotent backfill (CR-11).
        $sql = $force
            ? "
                SELECT i.id AS image_id
                FROM images i
                JOIN albums a ON a.id = i.album_id
                WHERE a.is_published = 1
                  AND ((a.password_hash IS NOT NULL AND a.password_hash <> '') OR a.is_nsfw = 1)
            "
            : "
                SELECT i.id AS image_id
                FROM images i
                JOIN albums a ON a.id = i.album_id
                LEFT JOIN image_variants iv
                  ON iv.image_id = i.id AND iv.variant = 'blur'
                WHERE a.is_published = 1
                  AND ((a.password_hash IS NOT NULL AND a.password_hash <> '') OR a.is_nsfw = 1)
                  AND iv.id IS NULL
            ";
        $stmt = $pdo->query($sql);

        if ($stmt === false) {
            Logger::warning('UploadService: backfillBlurForProtectedAlbums query failed', [], 'upload');
            return 0;
        }

        $generated = 0;
        foreach ($stmt as $row) {
            $imageId = (int)($row['image_id'] ?? 0);
            if ($imageId <= 0) {
                continue;
            }

            try {
                $result = $this->generateBlurredVariant($imageId, $force);
                if ($result !== null) {
                    $generated++;
                }
            } catch (\Throwable $e) {
                Logger::warning('UploadService: backfill blur generation failed', [
                    'image_id' => $imageId,
                    'error' => $e->getMessage(),
                ], 'upload');
            }
        }

        return $generated;
    }

    /**
     * Delete blurred variants for all images in an album (when removing NSFW flag)
     */
    public function deleteBlurredVariantsForAlbum(int $albumId): int
    {
        $pdo = $this->db->pdo();
        $mediaDir = dirname(__DIR__, 2) . '/public/media';

        $stmt = $pdo->prepare('SELECT id FROM images WHERE album_id = ?');
        $stmt->execute([$albumId]);
        $images = $stmt->fetchAll();

        $deleted = 0;
        foreach ($images as $image) {
            $blurPath = $mediaDir . "/{$image['id']}_blur.jpg";
            $fileExisted = is_file($blurPath);

            if ($fileExisted) {
                // Photos attached by older versions may point at this same file
                $shared = $pdo->prepare('SELECT 1 FROM image_variants WHERE path = ? AND image_id <> ? LIMIT 1');
                $shared->execute(["/media/{$image['id']}_blur.jpg", $image['id']]);
                if ($shared->fetchColumn() === false) {
                    self::safeUnlink($blurPath);
                }
                $shared->closeCursor();

                // Remove from DB only if blur variant existed
                $pdo->prepare('DELETE FROM image_variants WHERE image_id = ? AND variant = ?')
                    ->execute([$image['id'], 'blur']);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Generate LQIP (Low Quality Image Placeholder) for instant perceived loading
     * SECURITY: Only for public albums (no password, no NSFW)
     * PERFORMANCE: Tiny 40x30px with light blur (1-2KB for inline base64)
     *
     * @param int $imageId Image ID
     * @param bool $force Force regeneration even if exists
     * @return string|null Relative URL to LQIP or null on failure
     */
    public function generateLQIP(int $imageId, bool $force = false): ?string
    {
        return \App\Support\ImageProcessingLock::run($imageId, fn () => $this->generateLQIPUnlocked($imageId, $force));
    }

    private function generateLQIPUnlocked(int $imageId, bool $force): ?string
    {
        $pdo = $this->db->pdo();

        // SECURITY: Check if image belongs to protected album
        $stmt = $pdo->prepare('
            SELECT a.password_hash, a.is_nsfw
            FROM images i
            JOIN albums a ON i.album_id = a.id
            WHERE i.id = ?
        ');
        $stmt->execute([$imageId]);
        $album = $stmt->fetch();
        $stmt->closeCursor();

        if (!$album) {
            Logger::warning('UploadService: Image not found for LQIP generation', [
                'image_id' => $imageId
            ], 'upload');
            return null;
        }

        // SECURITY: Skip LQIP for protected albums (password or NSFW)
        // Protected albums use blur variant for privacy, not LQIP for performance
        if (!empty($album['password_hash']) || !empty($album['is_nsfw'])) {
            Logger::debug('UploadService: Skipping LQIP for protected album', [
                'image_id' => $imageId,
                'has_password' => !empty($album['password_hash']),
                'is_nsfw' => !empty($album['is_nsfw'])
            ], 'upload');
            return null;
        }

        // Find source file (prefer md variant for speed, fallback to original)
        $variantStmt = $pdo->prepare('SELECT path FROM image_variants WHERE image_id = ? AND variant = ? ORDER BY CASE format WHEN \'jpg\' THEN 0 WHEN \'webp\' THEN 1 ELSE 2 END LIMIT 1');
        $variantStmt->execute([$imageId, 'md']);
        $mdPath = $variantStmt->fetchColumn();
        $variantStmt->closeCursor();

        $sourcePath = null;
        $triedPaths = [];
        $root = dirname(__DIR__, 2);

        if ($mdPath) {
            $tryPath = $root . '/public/' . ltrim((string) $mdPath, '/');
            $triedPaths[] = $tryPath;
            if (is_file($tryPath)) {
                $sourcePath = $tryPath;
            }
        }

        if (!$sourcePath) {
            $imgStmt = $pdo->prepare('SELECT original_path FROM images WHERE id = ?');
            $imgStmt->execute([$imageId]);
            $origPath = $imgStmt->fetchColumn();
            $imgStmt->closeCursor();

            if ($origPath && str_starts_with((string) $origPath, '/storage/originals/')) {
                $tryPath = $root . $origPath;
                $triedPaths[] = $tryPath;
                if (is_file($tryPath)) {
                    $sourcePath = $tryPath;
                }
            }
        }

        if (!$sourcePath) {
            Logger::warning('UploadService: Source file not found for LQIP generation', [
                'image_id' => $imageId,
                'tried_paths' => $triedPaths
            ], 'upload');
            return null;
        }

        $mediaDir = $root . '/public/media';
        $destPath = $mediaDir . "/{$imageId}_lqip.jpg";
        $destRelUrl = "/media/{$imageId}_lqip.jpg";

        // Ensure media directory exists before creating lock file
        try {
            ImagesService::ensureDir($mediaDir);
        } catch (\Throwable $e) {
            Logger::error('UploadService: Failed to create media directory for LQIP', [
                'image_id' => $imageId,
                'media_dir' => $mediaDir,
                'error' => $e->getMessage()
            ], 'upload');
            return null;
        }

        // PERFORMANCE: Use file locking to prevent race condition when multiple processes
        // try to generate LQIP for the same image simultaneously
        $lockFile = $destPath . '.lock';
        $lockHandle = fopen($lockFile, 'c+');

        if (!$lockHandle) {
            Logger::warning('UploadService: Failed to create lock file for LQIP', [
                'image_id' => $imageId,
                'lock_file' => $lockFile
            ], 'upload');
            return null;
        }

        // Try to acquire exclusive lock (non-blocking)
        if (flock($lockHandle, LOCK_EX | LOCK_NB)) {
            try {
                // Check again after acquiring lock (another process may have generated it)
                if (is_file($destPath) && !$force) {
                    return $destRelUrl;
                }

                // Generate LQIP (tiny with light blur)
                $ok = false;
                if (class_exists(\Imagick::class) && !$this->imagickDisabled()) {
                    $ok = $this->generateLQIPWithImagick($sourcePath, $destPath);
                } else {
                    $ok = $this->generateLQIPWithGd($sourcePath, $destPath);
                }

                if ($ok && is_file($destPath)) {
                    [$w, $h] = getimagesize($destPath) ?: [0, 0];
                    $size = (int)filesize($destPath);

                    // Store as lqip variant
                    $replaceKeyword = $this->db->replaceKeyword();
                    $this->db->execute(sprintf('%s INTO image_variants(image_id, variant, format, path, width, height, size_bytes) VALUES(?,?,?,?,?,?,?)', $replaceKeyword), [$imageId, 'lqip', 'jpg', $destRelUrl, $w, $h, $size]);

                    Logger::debug('UploadService: LQIP generated successfully', [
                        'image_id' => $imageId,
                        'size_bytes' => $size,
                        'dimensions' => "{$w}x{$h}"
                    ], 'upload');

                    return $destRelUrl;
                }

                Logger::warning('UploadService: LQIP generation failed', [
                    'image_id' => $imageId
                ], 'upload');

                return null;
            } finally {
                // Always release lock and cleanup
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
                self::safeUnlink($lockFile);
            }
        } else {
            // Another process is generating LQIP, wait briefly and return existing file
            fclose($lockHandle);
            usleep(100000); // Wait 100ms for other process to complete

            if (is_file($destPath)) {
                Logger::debug('UploadService: LQIP already being generated by another process', [
                    'image_id' => $imageId
                ], 'upload');
                return $destRelUrl;
            }

            Logger::warning('UploadService: LQIP generation locked by another process', [
                'image_id' => $imageId
            ], 'upload');
            return null;
        }
    }

    /**
     * Generate LQIP using ImageMagick (high quality)
     * Creates tiny 40x30px with light artistic blur
     */
    private function generateLQIPWithImagick(string $src, string $dest): bool
    {
        try {
            self::applyImagickLimits();
            $im = new \Imagick($src);

            // Resize to tiny dimensions (40x30px target)
            $im->thumbnailImage(40, 30, true);

            // Apply light Gaussian blur for artistic effect (sigma=3)
            $im->gaussianBlurImage(0, 3);

            // High compression for minimum file size (target: 1-2KB)
            $im->setImageCompressionQuality(75);

            // Strip EXIF/metadata to reduce size
            if ($this->envFlag('STRIP_EXIF', true)) {
                $im->stripImage();
            }

            $im->setImageFormat('jpeg');
            $ok = $im->writeImage($dest);
            $im->clear();

            return (bool)$ok;
        } catch (\Throwable $e) {
            Logger::warning('UploadService: Imagick LQIP failed', ['error' => $e->getMessage()], 'upload');
            return false;
        }
    }

    /**
     * Generate LQIP using GD (fallback)
     * Creates tiny 40x30px with light blur
     */
    private function generateLQIPWithGd(string $src, string $dest): bool
    {
        $info = @getimagesize($src);
        if (!$info) {
            return false;
        }

        [$w, $h] = $info;
        $srcImg = match ($info['mime']) {
            'image/jpeg' => @imagecreatefromjpeg($src),
            'image/png' => @imagecreatefrompng($src),
            'image/webp' => @imagecreatefromwebp($src),
            'image/avif' => function_exists('imagecreatefromavif') ? @imagecreatefromavif($src) : null,
            default => null,
        };

        if (!$srcImg) {
            return false;
        }

        // Validate dimensions (prevent division by zero)
        if ($w <= 0 || $h <= 0) {
            imagedestroy($srcImg);
            return false;
        }

        // Calculate dimensions maintaining aspect ratio (max 40x30)
        $maxW = 40;
        $maxH = 30;
        $ratio = $w / $h;

        if ($ratio > $maxW / $maxH) {
            // Width is limiting factor
            $targetW = $maxW;
            $targetH = (int)round($maxW / $ratio);
        } else {
            // Height is limiting factor
            $targetH = $maxH;
            $targetW = (int)round($maxH * $ratio);
        }

        // Create tiny image
        $tiny = imagecreatetruecolor($targetW, $targetH);
        imagecopyresampled($tiny, $srcImg, 0, 0, 0, 0, $targetW, $targetH, $w, $h);
        imagedestroy($srcImg);

        // Apply light Gaussian blur (3 passes for aesthetic effect)
        for ($i = 0; $i < 3; $i++) {
            imagefilter($tiny, IMG_FILTER_GAUSSIAN_BLUR);
        }

        // Light smoothing
        imagefilter($tiny, IMG_FILTER_SMOOTH, 5);

        // Save with high compression (quality 75 = ~1-2KB)
        $ok = imagejpeg($tiny, $dest, 75);
        imagedestroy($tiny);

        return $ok;
    }
}
