<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\Logger;
use lsolesen\pel\PelJpeg;
use lsolesen\pel\PelTiff;
use lsolesen\pel\PelExif;
use lsolesen\pel\PelIfd;
use lsolesen\pel\PelTag;
use lsolesen\pel\PelEntryAscii;
use lsolesen\pel\PelEntryShort;
use lsolesen\pel\PelEntryRational;
use lsolesen\pel\PelEntrySRational;
use lsolesen\pel\PelEntryByte;
use lsolesen\pel\PelEntryCopyright;
use lsolesen\pel\PelEntryTime;

class ExifService
{
    /** @var array Warnings from the last EXIF write operation */
    private array $lastWriteWarnings = [];

    /** Editor field => key in the raw EXIF JSON */
    private const RAW_KEYS = [
        'exif_make' => 'Make',
        'exif_model' => 'Model',
        'exif_lens_model' => 'LensModel',
        'software' => 'Software',
        'focal_length' => 'FocalLength',
        'exposure_bias' => 'ExposureBiasValue',
        'flash' => 'Flash',
        'white_balance' => 'WhiteBalance',
        'exposure_program' => 'ExposureProgram',
        'metering_mode' => 'MeteringMode',
        'exposure_mode' => 'ExposureMode',
        'date_original' => 'DateTimeOriginal',
        'color_space' => 'ColorSpace',
        'contrast' => 'Contrast',
        'saturation' => 'Saturation',
        'sharpness' => 'Sharpness',
        'scene_capture_type' => 'SceneCaptureType',
        'light_source' => 'LightSource',
        'artist' => 'Artist',
        'copyright' => 'Copyright',
    ];

    private const IFD0_TAGS = [
        'exif_make' => PelTag::MAKE,
        'exif_model' => PelTag::MODEL,
        'software' => PelTag::SOFTWARE,
        'artist' => PelTag::ARTIST,
        'copyright' => PelTag::COPYRIGHT,
    ];

    private const EXIF_TAGS = [
        'exif_lens_maker' => 0xA433,
        'exif_lens_model' => 0xA434,
        'focal_length' => PelTag::FOCAL_LENGTH,
        'exposure_bias' => PelTag::EXPOSURE_BIAS_VALUE,
        'flash' => PelTag::FLASH,
        'white_balance' => PelTag::WHITE_BALANCE,
        'exposure_program' => PelTag::EXPOSURE_PROGRAM,
        'metering_mode' => PelTag::METERING_MODE,
        'exposure_mode' => PelTag::EXPOSURE_MODE,
        'color_space' => PelTag::COLOR_SPACE,
        'contrast' => PelTag::CONTRAST,
        'saturation' => PelTag::SATURATION,
        'sharpness' => PelTag::SHARPNESS,
        'scene_capture_type' => PelTag::SCENE_CAPTURE_TYPE,
        'light_source' => PelTag::LIGHT_SOURCE,
        'date_original' => PelTag::DATE_TIME_ORIGINAL,
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Extract EXIF metadata from an image file.
     * Uses PEL library (pure PHP) as primary method, supplements with native exif_read_data.
     */
    public function extract(string $path): array
    {
        if (!@is_file($path)) {
            return [];
        }

        // Try PEL library first (pure PHP, more complete EXIF extraction)
        $meta = $this->extractWithPel($path);

        // Supplement with native PHP for any missing fields (PEL sometimes misses EXIF sub-IFD entries)
        if (function_exists('exif_read_data')) {
            $native = $this->extractWithNative($path);
            foreach ($native as $key => $value) {
                if ($value !== null && empty($meta[$key])) {
                    $meta[$key] = $value;
                }
            }
        }

        return $meta;
    }

    /**
     * Whether a JPEG has an EXIF block, even one without any value left in it.
     * Assumed when the file cannot be parsed.
     */
    public function hasExifBlock(string $path): bool
    {
        try {
            return (new PelJpeg($path))->getExif() !== null;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Extract EXIF using PEL library (pure PHP, no external dependencies).
     */
    private function extractWithPel(string $path): array
    {
        $meta = [];

        try {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if (in_array($ext, ['jpg', 'jpeg'])) {
                $jpeg = new PelJpeg($path);
                $exif = $jpeg->getExif();
                if (!$exif) {
                    return $meta;
                }
                $tiff = $exif->getTiff();
            } elseif (in_array($ext, ['tiff', 'tif'])) {
                $tiff = new PelTiff($path);
            } else {
                // PEL only supports JPEG and TIFF
                return $meta;
            }

            if (!$tiff) {
                return $meta;
            }

            $ifd0 = $tiff->getIfd();
            if (!$ifd0) {
                return $meta;
            }

            // Get IFD0 entries (Make, Model, Orientation)
            $meta['Make'] = $this->getPelEntryValue($ifd0, PelTag::MAKE);
            $meta['Model'] = $this->getPelEntryValue($ifd0, PelTag::MODEL);
            $meta['Orientation'] = $this->getPelEntryValue($ifd0, PelTag::ORIENTATION) ?? 1;

            // Get IFD0 metadata (Software, Artist, Copyright)
            $meta['Software'] = $this->getPelEntryValue($ifd0, PelTag::SOFTWARE);
            $meta['Artist'] = $this->getPelEntryValue($ifd0, PelTag::ARTIST);
            $meta['Copyright'] = $this->getPelEntryValue($ifd0, PelTag::COPYRIGHT);

            // Get EXIF sub-IFD entries
            $exifIfd = $ifd0->getSubIfd(PelIfd::EXIF);
            if ($exifIfd) {
                // Basic exposure settings
                $meta['ExposureTime'] = $this->getPelRationalString($exifIfd, PelTag::EXPOSURE_TIME);
                $meta['FNumber'] = $this->getPelRationalFloat($exifIfd, PelTag::FNUMBER);
                $meta['ISOSpeedRatings'] = $this->getPelEntryValue($exifIfd, PelTag::ISO_SPEED_RATINGS);
                $dateEntry = $exifIfd->getEntry(PelTag::DATE_TIME_ORIGINAL);
                // PelEntryTime::getValue() defaults to a Unix timestamp
                $meta['DateTimeOriginal'] = self::normalizeDate(
                    $dateEntry instanceof PelEntryTime ? $dateEntry->getValue(PelEntryTime::EXIF_STRING) : $dateEntry?->getValue()
                );
                $meta['FocalLength'] = $this->getPelRationalFloat($exifIfd, PelTag::FOCAL_LENGTH);
                $meta['Flash'] = $this->getPelEntryValue($exifIfd, PelTag::FLASH);
                $meta['WhiteBalance'] = $this->getPelEntryValue($exifIfd, PelTag::WHITE_BALANCE);
                $meta['ColorSpace'] = $this->getPelEntryValue($exifIfd, 0xA001); // ColorSpace tag

                // LensModel tag (0xA434) - not defined as constant in PelTag
                $meta['LensModel'] = $this->getPelEntryValue($exifIfd, 0xA434);

                // Extended exposure info
                $meta['ExposureBiasValue'] = $this->getPelRationalFloat($exifIfd, PelTag::EXPOSURE_BIAS_VALUE);
                $meta['MeteringMode'] = $this->getPelEntryValue($exifIfd, PelTag::METERING_MODE);
                $meta['ExposureMode'] = $this->getPelEntryValue($exifIfd, PelTag::EXPOSURE_MODE);
                $meta['ExposureProgram'] = $this->getPelEntryValue($exifIfd, PelTag::EXPOSURE_PROGRAM);
                $meta['FocalLengthIn35mmFilm'] = $this->getPelEntryValue($exifIfd, 0xA405);

                // Image processing settings
                $meta['Contrast'] = $this->getPelEntryValue($exifIfd, PelTag::CONTRAST);
                $meta['Saturation'] = $this->getPelEntryValue($exifIfd, PelTag::SATURATION);
                $meta['Sharpness'] = $this->getPelEntryValue($exifIfd, PelTag::SHARPNESS);
                $meta['SceneCaptureType'] = $this->getPelEntryValue($exifIfd, PelTag::SCENE_CAPTURE_TYPE);

                // Additional useful fields
                $meta['SubjectDistance'] = $this->getPelRationalFloat($exifIfd, PelTag::SUBJECT_DISTANCE);
                $meta['LightSource'] = $this->getPelEntryValue($exifIfd, PelTag::LIGHT_SOURCE);
                $meta['DigitalZoomRatio'] = $this->getPelRationalFloat($exifIfd, 0xA404);
            }

            // Get GPS sub-IFD entries
            $gpsIfd = $ifd0->getSubIfd(PelIfd::GPS);
            if ($gpsIfd) {
                $meta['GPS'] = $this->extractGpsFromPel($gpsIfd);
            }

        } catch (\Throwable $e) {
            Logger::warning('ExifService: PEL extraction failed', [
                'error' => $e->getMessage(),
                'path' => $path
            ], 'upload');
        }

        return $meta;
    }

    /**
     * Get a simple value from a PEL IFD entry.
     */
    private function getPelEntryValue(PelIfd $ifd, int $tag): mixed
    {
        $entry = $ifd->getEntry($tag);
        if (!$entry) {
            return null;
        }

        $value = $entry->getValue();

        // Handle arrays (return first element for simple values)
        if (is_array($value)) {
            return $value[0] ?? null;
        }

        // Clean strings
        if (is_string($value)) {
            return $this->cleanString($value);
        }

        return $value;
    }

    /**
     * Get a rational value as float from a PEL IFD entry.
     */
    private function getPelRationalFloat(PelIfd $ifd, int $tag): ?float
    {
        $entry = $ifd->getEntry($tag);
        if (!$entry) {
            return null;
        }

        $value = $entry->getValue();
        if (is_array($value) && count($value) >= 2) {
            // Rational format: [numerator, denominator]
            $num = (float)$value[0];
            $den = (float)$value[1];
            return $den != 0 ? $num / $den : null;
        }

        return is_numeric($value) ? (float)$value : null;
    }

    /**
     * Get a rational value as original fraction string from a PEL IFD entry.
     */
    private function getPelRationalString(PelIfd $ifd, int $tag): ?string
    {
        $entry = $ifd->getEntry($tag);
        if (!$entry) {
            return null;
        }

        $value = $entry->getValue();
        if (is_array($value) && count($value) >= 2) {
            return $value[0] . '/' . $value[1];
        }

        return is_string($value) ? $value : (string)$value;
    }

    /**
     * Extract GPS coordinates from a PEL GPS IFD.
     */
    private function extractGpsFromPel(PelIfd $gpsIfd): ?array
    {
        $latEntry = $gpsIfd->getEntry(PelTag::GPS_LATITUDE);
        $lonEntry = $gpsIfd->getEntry(PelTag::GPS_LONGITUDE);

        if (!$latEntry || !$lonEntry) {
            return null;
        }

        $latRef = $this->getPelEntryValue($gpsIfd, PelTag::GPS_LATITUDE_REF) ?? 'N';
        $lonRef = $this->getPelEntryValue($gpsIfd, PelTag::GPS_LONGITUDE_REF) ?? 'E';

        $lat = $this->convertPelGpsToDd($latEntry->getValue(), $latRef);
        $lng = $this->convertPelGpsToDd($lonEntry->getValue(), $lonRef);

        return ($lat !== null && $lng !== null) ? ['lat' => $lat, 'lng' => $lng] : null;
    }

    /**
     * Convert PEL GPS format (array of rationals) to decimal degrees.
     */
    private function convertPelGpsToDd(array $dms, string $ref): ?float
    {
        if (count($dms) < 3) {
            return null;
        }

        // Each DMS component is [numerator, denominator]. A crafted JPEG can carry a
        // [n, 0] rational; guard the denominator to avoid a fatal DivisionByZeroError.
        $toFloat = static function ($c): ?float {
            if (is_array($c)) {
                $den = (float) ($c[1] ?? 0);
                return $den !== 0.0 ? (float) ($c[0] ?? 0) / $den : null;
            }
            return (float) $c;
        };
        $degrees = $toFloat($dms[0]);
        $minutes = $toFloat($dms[1]);
        $seconds = $toFloat($dms[2]);
        if ($degrees === null || $minutes === null || $seconds === null) {
            return null;
        }

        $dd = $degrees + ($minutes / 60) + ($seconds / 3600);

        if (in_array(strtoupper($ref), ['S', 'W'])) {
            $dd *= -1;
        }

        return $dd;
    }

    /**
     * Fallback: Extract EXIF using native PHP exif_read_data function.
     */
    private function extractWithNative(string $path): array
    {
        $meta = [];

        try {
            $ex = @exif_read_data($path, null, true) ?: [];

            // Basic camera info
            $meta['Make'] = $this->cleanString($ex['IFD0']['Make'] ?? $ex['EXIF']['Make'] ?? null);
            $meta['Model'] = $this->cleanString($ex['IFD0']['Model'] ?? $ex['EXIF']['Model'] ?? null);

            // IFD0 metadata
            $meta['Software'] = $this->cleanString($ex['IFD0']['Software'] ?? null);
            $meta['Artist'] = $this->cleanString($ex['IFD0']['Artist'] ?? null);
            $meta['Copyright'] = $this->cleanString($ex['IFD0']['Copyright'] ?? null);

            // Lens info (multiple possible tags)
            $meta['LensModel'] = $this->cleanString($ex['EXIF']['UndefinedTag:0xA434'] ??
                                                  $ex['EXIF']['LensModel'] ??
                                                  $ex['EXIF']['LensMake'] ??
                                                  $ex['EXIF']['LensSpecification'] ?? null);

            // Basic exposure settings
            $meta['ISOSpeedRatings'] = $ex['EXIF']['ISOSpeedRatings'] ?? $ex['EXIF']['ISO'] ?? null;
            $meta['ExposureTime'] = $ex['EXIF']['ExposureTime'] ?? null;
            $meta['ShutterSpeedValue'] = $ex['EXIF']['ShutterSpeedValue'] ?? null;
            $meta['FNumber'] = isset($ex['EXIF']['FNumber']) ? $this->rationalToFloat($ex['EXIF']['FNumber']) : null;
            $meta['ApertureValue'] = isset($ex['EXIF']['ApertureValue']) ? $this->rationalToFloat($ex['EXIF']['ApertureValue']) : null;
            $meta['FocalLength'] = isset($ex['EXIF']['FocalLength']) ? $this->rationalToFloat($ex['EXIF']['FocalLength']) : null;

            // Extended exposure info
            $meta['ExposureBiasValue'] = isset($ex['EXIF']['ExposureBiasValue']) ? $this->rationalToFloat($ex['EXIF']['ExposureBiasValue']) : null;
            $meta['MeteringMode'] = $ex['EXIF']['MeteringMode'] ?? null;
            $meta['ExposureMode'] = $ex['EXIF']['ExposureMode'] ?? null;
            $meta['ExposureProgram'] = $ex['EXIF']['ExposureProgram'] ?? null;
            $meta['FocalLengthIn35mmFilm'] = $ex['EXIF']['FocalLengthIn35mmFilm'] ?? $ex['EXIF']['FocalLengthIn35mmFormat'] ?? null;

            // Image processing settings
            $meta['Contrast'] = $ex['EXIF']['Contrast'] ?? null;
            $meta['Saturation'] = $ex['EXIF']['Saturation'] ?? null;
            $meta['Sharpness'] = $ex['EXIF']['Sharpness'] ?? null;
            $meta['SceneCaptureType'] = $ex['EXIF']['SceneCaptureType'] ?? null;

            // Additional useful fields
            $meta['SubjectDistance'] = isset($ex['EXIF']['SubjectDistance']) ? $this->rationalToFloat($ex['EXIF']['SubjectDistance']) : null;
            $meta['LightSource'] = $ex['EXIF']['LightSource'] ?? null;
            $meta['DigitalZoomRatio'] = isset($ex['EXIF']['DigitalZoomRatio']) ? $this->rationalToFloat($ex['EXIF']['DigitalZoomRatio']) : null;

            // Date/time
            $meta['DateTimeOriginal'] = self::normalizeDate($ex['EXIF']['DateTimeOriginal'] ?? $ex['EXIF']['DateTime'] ?? null);

            // Image properties
            $meta['Orientation'] = $ex['IFD0']['Orientation'] ?? 1;
            $meta['ColorSpace'] = $ex['EXIF']['ColorSpace'] ?? null;
            $meta['WhiteBalance'] = $ex['EXIF']['WhiteBalance'] ?? null;
            $meta['Flash'] = $ex['EXIF']['Flash'] ?? null;

            // GPS data (if available)
            if (isset($ex['GPS'])) {
                $meta['GPS'] = $this->extractGPS($ex['GPS']);
            }
        } catch (\Throwable $e) {
            Logger::warning('ExifService: Native extraction failed', [
                'error' => $e->getMessage(),
                'path' => $path
            ], 'upload');
        }

        return $meta;
    }

    /**
     * Normalize an EXIF value to a safe, single-line string: flatten arrays,
     * strip control characters and HTML tags, collapse whitespace, and cap the
     * length. Returns null when the result is empty.
     *
     * @param mixed $value
     */
    private function cleanString($value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if ($item === null) {
                    continue;
                }
                if ($item === '') {
                    continue;
                }
                if (is_array($item)) {
                    continue;
                }
                $parts[] = (string)$item;
            }
            $value = implode(' ', $parts);
        }

        $str = (string)$value;

        // Cameras and older editors write Latin-1/Windows-1252; MySQL and
        // json_encode() both reject it.
        if (!mb_check_encoding($str, 'UTF-8')) {
            $str = (string)mb_convert_encoding($str, 'UTF-8', 'Windows-1252');
        }

        // SECURITY: EXIF strings are fully attacker-controlled (e.g. Artist,
        // Copyright, Software) and are later surfaced in the UI / JSON API.
        // Strip control characters and any HTML tags at the source so a crafted
        // tag like "<img onerror=...>" can never reach a render sink. Twig still
        // escapes on output; this is defense-in-depth, not the only barrier.
        // No /u flag: the class only matches ASCII control bytes, and on non-UTF-8
        // EXIF data preg_replace with /u returns null (which would wipe the field).
        $str = preg_replace('/[\x00-\x1F\x7F]/', '', $str) ?? '';
        $str = strip_tags($str);
        $str = trim(preg_replace('/\s+/', ' ', $str) ?? '');

        // Cap length to avoid storing absurdly large EXIF blobs.
        if (mb_strlen($str) > 1000) {
            $str = mb_substr($str, 0, 1000);
        }

        return $str === '' ? null : $str;
    }

    /**
     * Return a capture date in the EXIF form "YYYY:MM:DD HH:MM:SS", or null when
     * it is missing or not a real date. Digits only are read as a Unix timestamp:
     * older versions stored the date that way.
     */
    public static function normalizeDate(mixed $value): ?string
    {
        if (!is_scalar($value) || is_bool($value)) {
            return null;
        }
        $value = trim((string)$value, " \t\r\n\0");
        if (preg_match('/^-?\d{5,11}$/D', $value)) {
            // Checked below like any other date: years outside 1-9999 are refused
            $value = gmdate('Y:m:d H:i:s', (int)$value);
        }
        if (!preg_match('/^(\d{4})[:\/.-](\d{1,2})[:\/.-](\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $value, $m)) {
            return null;
        }
        [$year, $month, $day] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        [$hour, $minute, $second] = [(int)($m[4] ?? 0), (int)($m[5] ?? 0), (int)($m[6] ?? 0)];
        if ($year < 1 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        return sprintf('%04d:%02d:%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }

    private function rationalToFloat($val): ?float
    {
        if (is_string($val) && str_contains($val, '/')) {
            [$n, $d] = array_pad(array_map(floatval(...), explode('/', $val, 2)), 2, 1.0);
            return $d != 0.0 ? $n / $d : null;
        }
        return is_numeric($val) ? (float)$val : null;
    }

    private function extractGPS(array $gps): ?array
    {
        if (empty($gps['GPSLatitude']) || empty($gps['GPSLongitude'])) {
            return null;
        }

        $lat = $this->convertDMSToDD($gps['GPSLatitude'], $gps['GPSLatitudeRef'] ?? 'N');
        $lng = $this->convertDMSToDD($gps['GPSLongitude'], $gps['GPSLongitudeRef'] ?? 'E');

        return $lat && $lng ? ['lat' => $lat, 'lng' => $lng] : null;
    }

    private function convertDMSToDD(array $dms, string $ref): ?float
    {
        if (count($dms) < 3) {
            return null;
        }

        // Any unparseable component must abort, not coerce null->0 (which would store a
        // bogus but valid-looking 0,0 coordinate in the Gulf of Guinea).
        $deg = $this->rationalToFloat($dms[0]);
        $min = $this->rationalToFloat($dms[1]);
        $sec = $this->rationalToFloat($dms[2]);
        if ($deg === null || $min === null || $sec === null) {
            return null;
        }

        $dd = $deg + ($min / 60) + ($sec / 3600);

        if (in_array($ref, ['S', 'W'])) {
            $dd *= -1;
        }

        return $dd;
    }

    public function normalizeOrientation(string $imagePath, int $orientation): bool
    {
        if ($orientation <= 1) {
            return true;
        }

        if (!extension_loaded('gd') && !extension_loaded('imagick')) {
            return false;
        }

        try {
            // Imagick is opt-out via CIMAISE_DISABLE_IMAGICK=1 (see UploadService).
            // GD is the safer fallback when ImageMagick segfaults under the
            // current php-fpm build (macOS Apple Silicon + ImageMagick 7.1.x).
            $imagickDisabled = filter_var((string)(function_exists('envv') ? envv('CIMAISE_DISABLE_IMAGICK', 'false') : ($_ENV['CIMAISE_DISABLE_IMAGICK'] ?? 'false')), FILTER_VALIDATE_BOOLEAN);
            if (extension_loaded('imagick') && !$imagickDisabled) {
                return $this->normalizeWithImagick($imagePath, $orientation);
            }
            if (extension_loaded('gd')) {
                return $this->normalizeWithGD($imagePath, $orientation);
            }
            return false;
        } catch (\Throwable $e) {
            Logger::warning('ExifService: EXIF orientation fix failed', ['error' => $e->getMessage(), 'path' => $imagePath], 'upload');
            return false;
        }
    }

    private function normalizeWithImagick(string $path, int $orientation): bool
    {
        // Apply the same decompression-bomb resource caps the upload path uses before
        // decoding here (this method also runs pre-variant-generation on upload).
        \App\Services\UploadService::applyImagickLimits();
        $imagick = new \Imagick($path);

        switch ($orientation) {
            case 2: // flip horizontal
                $imagick->flopImage();
                break;
            case 3: // rotate 180
                $imagick->rotateImage('transparent', 180);
                break;
            case 4: // flip vertical
                $imagick->flipImage();
                break;
            case 5: // rotate 90 CW + flip horizontal
                $imagick->rotateImage('transparent', 90);
                $imagick->flopImage();
                break;
            case 6: // rotate 90 CW
                $imagick->rotateImage('transparent', 90);
                break;
            case 7: // rotate 90 CCW + flip horizontal
                $imagick->rotateImage('transparent', -90);
                $imagick->flopImage();
                break;
            case 8: // rotate 90 CCW
                $imagick->rotateImage('transparent', -90);
                break;
        }

        $imagick->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
        $this->replaceFile($path, $imagick->getImageBlob());
        return true;
    }

    private function normalizeWithGD(string $path, int $orientation): bool
    {
        $info = getimagesize($path);
        if (!$info) {
            return false;
        }

        $image = match ($info['mime']) {
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/png' => imagecreatefrompng($path),
            default => null
        };

        if (!$image) {
            return false;
        }

        $rotated = match ($orientation) {
            2 => imageflip($image, IMG_FLIP_HORIZONTAL) ? $image : null,
            3 => imagerotate($image, 180, 0),
            4 => imageflip($image, IMG_FLIP_VERTICAL) ? $image : null,
            // 5 (transpose) and 7 (transverse) are rotate + horizontal flip combos that
            // were previously dropped to `default`, leaving the image stored un-rotated.
            5 => $this->gdRotateThenFlipH($image, -90),
            6 => imagerotate($image, -90, 0),
            7 => $this->gdRotateThenFlipH($image, 90),
            8 => imagerotate($image, 90, 0),
            default => $image
        };

        if (!$rotated) {
            imagedestroy($image);
            return false;
        }

        $success = match ($info['mime']) {
            'image/jpeg' => $this->saveRotatedJpeg($rotated, $path),
            'image/png' => imagepng($rotated, $path, 6),
            default => false
        };

        imagedestroy($rotated);
        if ($rotated !== $image) {
            imagedestroy($image);
        }

        return $success;
    }

    private function saveRotatedJpeg(\GdImage $image, string $path): bool
    {
        // Through memory: GD does not report a write cut short by a full disk
        ob_start();
        try {
            $encoded = imagejpeg($image, null, 92);
        } finally {
            $jpeg = (string)ob_get_clean();
        }
        if (!$encoded || $jpeg === '') {
            return false;
        }
        $this->replaceFile($path, Imaging\ColorProfile::withJpegProfile($path, $jpeg));
        return true;
    }

    /**
     * EXIF orientations 5 (transpose) and 7 (transverse) are rotate + horizontal-flip
     * combinations with no single GD primitive: rotate, then mirror horizontally.
     * Returns the new resource (flip is in place) or null on failure.
     */
    private function gdRotateThenFlipH(\GdImage $image, int $angle): ?\GdImage
    {
        $rotated = imagerotate($image, $angle, 0);
        if (!$rotated) {
            return null;
        }
        if (imageflip($rotated, IMG_FLIP_HORIZONTAL)) {
            return $rotated;
        }
        imagedestroy($rotated);
        return null;
    }

    public function mapToLookups(array $meta): array
    {
        $pdo = $this->db->pdo();
        $mapped = ['camera_id' => null, 'lens_id' => null];

        // Camera mapping with fuzzy matching
        $make = $meta['Make'] ?? null;
        $model = $meta['Model'] ?? null;
        if ($make && $model) {
            $mapped['camera_id'] = $this->findOrCreateCamera($pdo, $make, $model);
        }

        // Lens mapping
        $lens = $meta['LensModel'] ?? null;
        if ($lens) {
            $mapped['lens_id'] = $this->findOrCreateLens($pdo, $lens);
        }

        return $mapped;
    }

    private function findOrCreateCamera(\PDO $pdo, string $make, string $model): ?int
    {
        $cleanMake = $this->normalizeBrand($make);
        $cleanModel = $this->normalizeModel($model);

        // Exact match first
        $stmt = $pdo->prepare('SELECT id FROM cameras WHERE make = :make AND model = :model LIMIT 1');
        $stmt->execute([':make' => $cleanMake, ':model' => $cleanModel]);
        $id = $stmt->fetchColumn();
        if ($id) {
            return (int)$id;
        }

        // Fuzzy match on model (same make) - use LIKE for SQLite compatibility
        $stmt = $pdo->prepare('SELECT id FROM cameras WHERE make = :make AND LOWER(model) LIKE LOWER(:model) ESCAPE \'\\\' LIMIT 1');
        $escapedModel = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanModel);
        $stmt->execute([':make' => $cleanMake, ':model' => '%' . $escapedModel . '%']);
        $id = $stmt->fetchColumn();
        if ($id) {
            return (int)$id;
        }

        // Create new camera
        try {
            $stmt = $pdo->prepare('INSERT INTO cameras (make, model) VALUES (:make, :model)');
            $stmt->execute([':make' => $cleanMake, ':model' => $cleanModel]);
            return (int)$pdo->lastInsertId();
        } catch (\Throwable) {
            return null;
        }
    }

    private function findOrCreateLens(\PDO $pdo, string $lensModel): ?int
    {
        $parts = $this->parseLensModel($lensModel);
        if (!$parts) {
            return null;
        }

        ['brand' => $brand, 'model' => $model] = $parts;

        // Exact match
        $stmt = $pdo->prepare('SELECT id FROM lenses WHERE brand = :brand AND model = :model LIMIT 1');
        $stmt->execute([':brand' => $brand, ':model' => $model]);
        $id = $stmt->fetchColumn();
        if ($id) {
            return (int)$id;
        }

        // Create new lens
        try {
            $stmt = $pdo->prepare('INSERT INTO lenses (brand, model) VALUES (:brand, :model)');
            $stmt->execute([':brand' => $brand, ':model' => $model]);
            return (int)$pdo->lastInsertId();
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeBrand(string $brand): string
    {
        $normalized = ucwords(strtolower(trim($brand)));

        // Common brand normalizations
        $brandMap = [
            'Nikon Corporation' => 'Nikon',
            'Canon Inc.' => 'Canon',
            'Sony Corporation' => 'Sony',
            'Fujifilm' => 'Fuji',
            'Olympus Corporation' => 'Olympus',
            'Panasonic Corporation' => 'Panasonic',
        ];

        return $brandMap[$normalized] ?? $normalized;
    }

    private function normalizeModel(string $model): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $model));
    }

    private function parseLensModel(string $lensModel): ?array
    {
        $clean = trim($lensModel);
        if (!$clean) {
            return null;
        }

        // Try to extract brand from common patterns
        $patterns = [
            '/^(Canon|Nikon|Sony|Sigma|Tamron|Tokina|Zeiss|Leica|Fuji|Olympus)\s+(.+)$/i',
            '/^(\w+)\s+(.+)$/i' // Fallback: first word as brand
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $clean, $matches)) {
                return [
                    'brand' => ucwords(strtolower($matches[1])),
                    'model' => trim($matches[2])
                ];
            }
        }

        // If no brand detected, use full string as model with "Unknown" brand
        return [
            'brand' => 'Unknown',
            'model' => $clean
        ];
    }

    public function formatShutterSpeed(?string $exposureTime): ?string
    {
        if (!$exposureTime) {
            return null;
        }

        // Already formatted (e.g., "1/100" or "1/100s" with small denominator)
        if (preg_match('/^1\/\d{1,4}s?$/', $exposureTime) || preg_match('/^\d+s$/', $exposureTime)) {
            // Add 's' suffix if missing for consistency
            return str_ends_with($exposureTime, 's') ? $exposureTime : $exposureTime . 's';
        }

        // Try to convert raw fraction (e.g., "300000/10000000")
        $speed = $this->rationalToFloat($exposureTime);
        if ($speed === null || $speed <= 0) {
            // Cannot parse - return null to avoid storing garbage
            return null;
        }

        if ($speed >= 1) {
            return (int)round($speed) . 's';
        }
        return '1/' . (int)round(1 / $speed) . 's';
    }

    public function formatAperture(?float $fnumber): ?string
    {
        return $fnumber ? 'f/' . number_format($fnumber, 1) : null;
    }

    /**
     * Format exposure bias value with +/- prefix.
     */
    public function formatExposureBias(?float $bias): ?string
    {
        if ($bias === null) {
            return null;
        }
        if ($bias == 0) {
            return '±0 EV';
        }
        $sign = $bias > 0 ? '+' : '';
        return $sign . number_format($bias, 1) . ' EV';
    }

    /**
     * Get human-readable metering mode name.
     */
    private function getMeteringModeName(?int $mode): ?string
    {
        if ($mode === null) {
            return null;
        }
        return match ($mode) {
            0 => 'Unknown',
            1 => 'Average',
            2 => 'Center-weighted',
            3 => 'Spot',
            4 => 'Multi-spot',
            5 => 'Multi-segment',
            6 => 'Partial',
            255 => 'Other',
            default => null
        };
    }

    /**
     * Get human-readable exposure program name.
     */
    private function getExposureProgramName(?int $program): ?string
    {
        if ($program === null) {
            return null;
        }
        return match ($program) {
            0 => 'Unknown',
            1 => 'Manual',
            2 => 'Program (Auto)',
            3 => 'Aperture Priority',
            4 => 'Shutter Priority',
            5 => 'Creative',
            6 => 'Action',
            7 => 'Portrait',
            8 => 'Landscape',
            default => null
        };
    }

    /**
     * Get human-readable exposure mode name.
     */
    private function getExposureModeName(?int $mode): ?string
    {
        if ($mode === null) {
            return null;
        }
        return match ($mode) {
            0 => 'Auto',
            1 => 'Manual',
            2 => 'Auto Bracket',
            default => null
        };
    }

    /**
     * Get human-readable scene capture type.
     */
    private function getSceneCaptureTypeName(?int $type): ?string
    {
        if ($type === null) {
            return null;
        }
        return match ($type) {
            0 => 'Standard',
            1 => 'Landscape',
            2 => 'Portrait',
            3 => 'Night Scene',
            default => null
        };
    }

    /**
     * Get human-readable light source name.
     */
    private function getLightSourceName(?int $source): ?string
    {
        if ($source === null) {
            return null;
        }
        return match ($source) {
            0 => 'Unknown',
            1 => 'Daylight',
            2 => 'Fluorescent',
            3 => 'Tungsten',
            4 => 'Flash',
            9 => 'Fine Weather',
            10 => 'Cloudy',
            11 => 'Shade',
            12 => 'Daylight Fluorescent',
            13 => 'Day White Fluorescent',
            14 => 'Cool White Fluorescent',
            15 => 'White Fluorescent',
            17 => 'Standard Light A',
            18 => 'Standard Light B',
            19 => 'Standard Light C',
            20 => 'D55',
            21 => 'D65',
            22 => 'D75',
            23 => 'D50',
            24 => 'ISO Studio Tungsten',
            default => null
        };
    }

    /**
     * Extract and format EXIF data for lightbox display.
     * Returns a structured array ready for JSON output.
     *
     * @param string $path Absolute path to the image file
     * @return array Formatted EXIF data with categories
     */
    public function extractForLightbox(string $path): array
    {
        $meta = $this->extract($path);
        $result = [
            'success' => true,
            'sections' => []
        ];

        // Equipment section (Camera, Lens)
        $equipment = [];
        if (!empty($meta['Make']) || !empty($meta['Model'])) {
            $make = $meta['Make'] ?? '';
            $model = $meta['Model'] ?? '';
            // Avoid duplication if Model already contains Make
            $cameraName = $make && $model && stripos((string) $model, (string) $make) === 0 ? $model : trim($make . ' ' . $model);
            if ($cameraName) {
                $equipment[] = ['label' => 'Camera', 'value' => $cameraName, 'icon' => 'fa-camera'];
            }
        }
        if (!empty($meta['LensModel'])) {
            $equipment[] = ['label' => 'Lens', 'value' => $meta['LensModel'], 'icon' => 'fa-circle-dot'];
        }
        if ($equipment !== []) {
            $result['sections'][] = ['title' => 'Equipment', 'items' => $equipment];
        }

        // Exposure section (basic shooting parameters)
        $exposure = [];
        if (!empty($meta['ExposureTime'])) {
            $shutter = $this->formatShutterSpeed($meta['ExposureTime']);
            if ($shutter) {
                $exposure[] = ['label' => 'Shutter', 'value' => $shutter, 'icon' => 'fa-clock'];
            }
        }
        if (!empty($meta['FNumber'])) {
            $aperture = $this->formatAperture($meta['FNumber']);
            if ($aperture) {
                $exposure[] = ['label' => 'Aperture', 'value' => $aperture, 'icon' => 'fa-aperture'];
            }
        }
        if (!empty($meta['ISOSpeedRatings'])) {
            $iso = \is_array($meta['ISOSpeedRatings']) ? $meta['ISOSpeedRatings'][0] : $meta['ISOSpeedRatings'];
            $exposure[] = ['label' => 'ISO', 'value' => (string)$iso, 'icon' => 'fa-gauge-high'];
        }
        if (!empty($meta['FocalLength'])) {
            $focalValue = round($meta['FocalLength']) . 'mm';
            // Add 35mm equivalent if available and different
            if (!empty($meta['FocalLengthIn35mmFilm'])) {
                $equiv = (int)$meta['FocalLengthIn35mmFilm'];
                if ($equiv !== (int)round($meta['FocalLength'])) {
                    $focalValue .= ' (' . $equiv . 'mm eq.)';
                }
            }
            $exposure[] = ['label' => 'Focal Length', 'value' => $focalValue, 'icon' => 'fa-ruler-horizontal'];
        }
        if (isset($meta['ExposureBiasValue'])) {
            $bias = $this->formatExposureBias($meta['ExposureBiasValue']);
            if ($bias) {
                $exposure[] = ['label' => 'Exp. Comp.', 'value' => $bias, 'icon' => 'fa-sliders'];
            }
        }
        if ($exposure !== []) {
            $result['sections'][] = ['title' => 'Exposure', 'items' => $exposure];
        }

        // Camera Mode section (program, metering, exposure mode)
        $mode = [];
        if (isset($meta['ExposureProgram'])) {
            $programName = $this->getExposureProgramName($meta['ExposureProgram']);
            if ($programName) {
                $mode[] = ['label' => 'Program', 'value' => $programName, 'icon' => 'fa-dial'];
            }
        }
        if (isset($meta['MeteringMode'])) {
            $meteringName = $this->getMeteringModeName($meta['MeteringMode']);
            if ($meteringName) {
                $mode[] = ['label' => 'Metering', 'value' => $meteringName, 'icon' => 'fa-bullseye'];
            }
        }
        if (isset($meta['ExposureMode'])) {
            $modeName = $this->getExposureModeName($meta['ExposureMode']);
            if ($modeName) {
                $mode[] = ['label' => 'Exp. Mode', 'value' => $modeName, 'icon' => 'fa-gear'];
            }
        }
        if ($mode !== []) {
            $result['sections'][] = ['title' => 'Mode', 'items' => $mode];
        }

        // Date & Settings section
        $settings = [];
        if (!empty($meta['DateTimeOriginal'])) {
            $dateValue = $meta['DateTimeOriginal'];
            $date = null;

            // Handle Unix timestamp (from PEL library)
            if (is_numeric($dateValue)) {
                $date = new \DateTime();
                $date->setTimestamp((int)$dateValue);
            } else {
                // Handle EXIF string format "Y:m:d H:i:s" (from native PHP)
                $date = \DateTime::createFromFormat('Y:m:d H:i:s', $dateValue);
            }

            if ($date) {
                $settings[] = ['label' => 'Date', 'value' => $date->format('d M Y, H:i'), 'icon' => 'fa-calendar'];
            }
        }
        if (isset($meta['Flash'])) {
            $flashFired = ($meta['Flash'] & 1) ? 'Yes' : 'No';
            $settings[] = ['label' => 'Flash', 'value' => $flashFired, 'icon' => 'fa-bolt'];
        }
        if (isset($meta['WhiteBalance'])) {
            $wb = $meta['WhiteBalance'] == 0 ? 'Auto' : 'Manual';
            $settings[] = ['label' => 'White Balance', 'value' => $wb, 'icon' => 'fa-temperature-half'];
        }
        if (isset($meta['LightSource']) && $meta['LightSource'] != 0) {
            $lightName = $this->getLightSourceName($meta['LightSource']);
            if ($lightName) {
                $settings[] = ['label' => 'Light Source', 'value' => $lightName, 'icon' => 'fa-sun'];
            }
        }
        if (isset($meta['SceneCaptureType'])) {
            $sceneName = $this->getSceneCaptureTypeName($meta['SceneCaptureType']);
            if ($sceneName) {
                $settings[] = ['label' => 'Scene', 'value' => $sceneName, 'icon' => 'fa-image'];
            }
        }
        if (!empty($settings)) {
            $result['sections'][] = ['title' => 'Details', 'items' => $settings];
        }

        // GPS section
        if (!empty($meta['GPS']) && isset($meta['GPS']['lat']) && isset($meta['GPS']['lng'])) {
            $gps = [];
            $lat = round($meta['GPS']['lat'], 6);
            $lng = round($meta['GPS']['lng'], 6);
            $gps[] = ['label' => 'Coordinates', 'value' => "{$lat}, {$lng}", 'icon' => 'fa-location-dot'];
            // Add Google Maps link
            $gps[] = ['label' => 'Map', 'value' => "https://www.google.com/maps?q={$lat},{$lng}", 'icon' => 'fa-map', 'isLink' => true];
            $result['sections'][] = ['title' => 'Location', 'items' => $gps];
        }

        // Metadata section (software, artist, copyright)
        $metadata = [];
        if (!empty($meta['Software'])) {
            $metadata[] = ['label' => 'Software', 'value' => $meta['Software'], 'icon' => 'fa-wand-magic-sparkles'];
        }
        if (!empty($meta['Artist'])) {
            $metadata[] = ['label' => 'Artist', 'value' => $meta['Artist'], 'icon' => 'fa-user'];
        }
        if (!empty($meta['Copyright'])) {
            $metadata[] = ['label' => 'Copyright', 'value' => $meta['Copyright'], 'icon' => 'fa-copyright'];
        }
        if ($metadata !== []) {
            $result['sections'][] = ['title' => 'Info', 'items' => $metadata];
        }

        // If no EXIF data found
        if (empty($result['sections'])) {
            $result['success'] = false;
            $result['message'] = 'No EXIF data available';
        }

        return $result;
    }

    // =========================================================================
    // EXIF WRITING METHODS
    // =========================================================================

    /**
     * Write EXIF data to a JPEG file.
     *
     * @param string $path Absolute path to the JPEG file
     * @param array $exifData Array of EXIF data to write
     * @return bool True on success, false on failure
     */
    public function writeToJpeg(string $path, array $exifData): bool
    {
        if (!@is_file($path)) {
            Logger::warning('ExifService: File not found for EXIF writing', ['path' => $path], 'upload');
            return false;
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg'])) {
            Logger::warning('ExifService: Can only write EXIF to JPEG files', ['path' => $path], 'upload');
            return false;
        }

        try {
            $jpeg = new PelJpeg($path);

            // Get or create EXIF structure
            $exif = $jpeg->getExif();
            if (!$exif) {
                $exif = new PelExif();
                $jpeg->setExif($exif);
            }

            // Get or create TIFF structure
            $tiff = $exif->getTiff();
            if (!$tiff) {
                $tiff = new PelTiff();
                $exif->setTiff($tiff);
            }

            // Get or create IFD0
            $ifd0 = $tiff->getIfd();
            if (!$ifd0) {
                $ifd0 = new PelIfd(PelIfd::IFD0);
                $tiff->setIfd($ifd0);
            }

            $this->removeClearedEntries($ifd0, self::IFD0_TAGS, $exifData);

            // Write IFD0 entries (Make, Model, Software, Artist, Copyright)
            $this->writeIfd0Entries($ifd0, $exifData);

            // Get or create EXIF sub-IFD
            $exifIfd = $ifd0->getSubIfd(PelIfd::EXIF);
            if (!$exifIfd) {
                $exifIfd = new PelIfd(PelIfd::EXIF);
                $ifd0->addSubIfd($exifIfd);
            }

            $this->removeClearedEntries($exifIfd, self::EXIF_TAGS, $exifData);

            // Write EXIF sub-IFD entries
            $this->writeExifSubIfdEntries($exifIfd, $exifData);

            $hasGpsFields = array_key_exists('gps_lat', $exifData) && array_key_exists('gps_lng', $exifData);
            if (isset($exifData['gps_lat'], $exifData['gps_lng'])) {
                $this->writeGpsData($ifd0, (float)$exifData['gps_lat'], (float)$exifData['gps_lng']);
            } elseif ($hasGpsFields && ($gpsIfd = $ifd0->getSubIfd(PelIfd::GPS)) instanceof PelIfd) {
                // Coordinates cleared in the editor: drop the whole block (altitude
                // and place names included), not just the two coordinates.
                foreach (array_keys($gpsIfd->getEntries()) as $tag) {
                    unset($gpsIfd[$tag]);
                }
            }

            $bytes = $jpeg->getBytes();
            if ($hasGpsFields) {
                // XMP keeps its own copy, stale after any change of position
                $bytes = Imaging\XmpLocation::remove($bytes);
            }
            $this->replaceFile($path, $bytes);

            Logger::info('ExifService: EXIF data written successfully', ['path' => $path], 'upload');
            return true;

        } catch (\Throwable $e) {
            Logger::error('ExifService: Failed to write EXIF', [
                'error' => $e->getMessage(),
                'path' => $path
            ], 'upload');
            return false;
        }
    }

    /**
     * Remove the tags whose field was submitted empty. Fields missing from
     * $data are left alone.
     *
     * @param array<string, int> $tags Field name => EXIF tag
     * @param array<string, mixed> $data
     */
    private function removeClearedEntries(PelIfd $ifd, array $tags, array &$data): void
    {
        foreach ($tags as $field => $tag) {
            if (array_key_exists($field, $data) && ($data[$field] === null || $data[$field] === '')) {
                unset($ifd[$tag], $data[$field]);
            }
        }
    }

    /**
     * Originals exist once: write beside the file and rename, so a full disk or
     * a crash cannot leave a truncated photo.
     */
    private function replaceFile(string $path, string $bytes): void
    {
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(6));
        try {
            if ($bytes === '' || @file_put_contents($temporary, $bytes) !== strlen($bytes)
                // PHP cannot read HEIC: expect only what it could read before
                || (@getimagesize($temporary) === false && @getimagesize($path) !== false)) {
                throw new \RuntimeException('Could not write the updated image');
            }
            $mode = @fileperms($path);
            if ($mode !== false) {
                @chmod($temporary, $mode & 0777);
            }
            if (!@rename($temporary, $path)) {
                throw new \RuntimeException('Could not replace the image');
            }
        } finally {
            if (is_file($temporary)) {
                UploadService::safeUnlink($temporary);
            }
        }
    }

    /**
     * Write IFD0 entries (camera info, artist, copyright).
     */
    private function writeIfd0Entries(PelIfd $ifd0, array $data): void
    {
        // Camera Make
        if (isset($data['exif_make'])) {
            $this->trySetEntry(
                $ifd0,
                PelTag::MAKE,
                new PelEntryAscii(PelTag::MAKE, (string)$data['exif_make']),
                'Make'
            );
        }

        // Camera Model
        if (isset($data['exif_model'])) {
            $this->trySetEntry(
                $ifd0,
                PelTag::MODEL,
                new PelEntryAscii(PelTag::MODEL, (string)$data['exif_model']),
                'Model'
            );
        }

        // Software
        if (isset($data['software'])) {
            $this->trySetEntry(
                $ifd0,
                PelTag::SOFTWARE,
                new PelEntryAscii(PelTag::SOFTWARE, (string)$data['software']),
                'Software'
            );
        }

        // Artist
        if (isset($data['artist'])) {
            $this->trySetEntry(
                $ifd0,
                PelTag::ARTIST,
                new PelEntryAscii(PelTag::ARTIST, (string)$data['artist']),
                'Artist'
            );
        }

        // Copyright (uses special PelEntryCopyright class)
        if (isset($data['copyright'])) {
            $this->trySetEntry(
                $ifd0,
                PelTag::COPYRIGHT,
                new PelEntryCopyright((string)$data['copyright']),
                'Copyright'
            );
        }
    }

    /**
     * Write EXIF sub-IFD entries (exposure settings, modes, details).
     */
    private function writeExifSubIfdEntries(PelIfd $exifIfd, array $data): void
    {
        // Lens Model (tag 0xA434) - use trySetEntry as PEL may not support this tag
        if (isset($data['exif_lens_model'])) {
            $this->trySetEntry(
                $exifIfd,
                0xA434,
                new PelEntryAscii(0xA434, (string)$data['exif_lens_model']),
                'LensModel'
            );
        }

        // Focal Length (rational)
        if (isset($data['focal_length'])) {
            $fl = (float)$data['focal_length'];
            // Store as rational: focal_length * 10 / 10 for one decimal precision
            $this->trySetEntry(
                $exifIfd,
                PelTag::FOCAL_LENGTH,
                new PelEntryRational(PelTag::FOCAL_LENGTH, [(int)($fl * 10), 10]),
                'FocalLength'
            );
        }

        // Exposure Bias (signed rational)
        if (isset($data['exposure_bias'])) {
            $bias = (float)$data['exposure_bias'];
            // Store as signed rational with precision of 0.1 EV
            $this->trySetEntry(
                $exifIfd,
                PelTag::EXPOSURE_BIAS_VALUE,
                new PelEntrySRational(PelTag::EXPOSURE_BIAS_VALUE, [(int)($bias * 10), 10]),
                'ExposureBias'
            );
        }

        // Flash (short)
        if (isset($data['flash'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::FLASH,
                new PelEntryShort(PelTag::FLASH, (int)$data['flash']),
                'Flash'
            );
        }

        // White Balance (short)
        if (isset($data['white_balance'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::WHITE_BALANCE,
                new PelEntryShort(PelTag::WHITE_BALANCE, (int)$data['white_balance']),
                'WhiteBalance'
            );
        }

        // Exposure Program (short)
        if (isset($data['exposure_program'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::EXPOSURE_PROGRAM,
                new PelEntryShort(PelTag::EXPOSURE_PROGRAM, (int)$data['exposure_program']),
                'ExposureProgram'
            );
        }

        // Metering Mode (short)
        if (isset($data['metering_mode'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::METERING_MODE,
                new PelEntryShort(PelTag::METERING_MODE, (int)$data['metering_mode']),
                'MeteringMode'
            );
        }

        // Exposure Mode (short)
        if (isset($data['exposure_mode'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::EXPOSURE_MODE,
                new PelEntryShort(PelTag::EXPOSURE_MODE, (int)$data['exposure_mode']),
                'ExposureMode'
            );
        }

        // Color Space (short) - use trySetEntry as we use raw hex tag
        if (isset($data['color_space'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::COLOR_SPACE,
                new PelEntryShort(PelTag::COLOR_SPACE, (int)$data['color_space']),
                'ColorSpace'
            );
        }

        // Contrast (short)
        if (isset($data['contrast'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::CONTRAST,
                new PelEntryShort(PelTag::CONTRAST, (int)$data['contrast']),
                'Contrast'
            );
        }

        // Saturation (short)
        if (isset($data['saturation'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::SATURATION,
                new PelEntryShort(PelTag::SATURATION, (int)$data['saturation']),
                'Saturation'
            );
        }

        // Sharpness (short)
        if (isset($data['sharpness'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::SHARPNESS,
                new PelEntryShort(PelTag::SHARPNESS, (int)$data['sharpness']),
                'Sharpness'
            );
        }

        // Scene Capture Type (short)
        if (isset($data['scene_capture_type'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::SCENE_CAPTURE_TYPE,
                new PelEntryShort(PelTag::SCENE_CAPTURE_TYPE, (int)$data['scene_capture_type']),
                'SceneCaptureType'
            );
        }

        // Light Source (short)
        if (isset($data['light_source'])) {
            $this->trySetEntry(
                $exifIfd,
                PelTag::LIGHT_SOURCE,
                new PelEntryShort(PelTag::LIGHT_SOURCE, (int)$data['light_source']),
                'LightSource'
            );
        }

        if (isset($data['date_original'])) {
            $date = self::normalizeDate($data['date_original']);
            if ($date === null) {
                $this->lastWriteWarnings[] = 'DateTimeOriginal';
            } else {
                $this->trySetEntry(
                    $exifIfd,
                    PelTag::DATE_TIME_ORIGINAL,
                    new PelEntryTime(PelTag::DATE_TIME_ORIGINAL, $date, PelEntryTime::EXIF_STRING),
                    'DateTimeOriginal'
                );
            }
        }
    }

    /**
     * Write GPS coordinates to EXIF.
     */
    private function writeGpsData(PelIfd $ifd0, float $lat, float $lng): void
    {
        // Get or create GPS sub-IFD
        $gpsIfd = $ifd0->getSubIfd(PelIfd::GPS);
        if (!$gpsIfd) {
            $gpsIfd = new PelIfd(PelIfd::GPS);
            $ifd0->addSubIfd($gpsIfd);
        }

        // GPS Version ID (required)
        $this->trySetEntry(
            $gpsIfd,
            PelTag::GPS_VERSION_ID,
            new PelEntryByte(PelTag::GPS_VERSION_ID, 2, 3, 0, 0),
            'GPSVersionID'
        );

        // Latitude
        $latRef = $lat >= 0 ? 'N' : 'S';
        $latDms = $this->convertDdToDms(abs($lat));
        $this->trySetEntry(
            $gpsIfd,
            PelTag::GPS_LATITUDE_REF,
            new PelEntryAscii(PelTag::GPS_LATITUDE_REF, $latRef),
            'GPSLatitudeRef'
        );
        $this->trySetEntry(
            $gpsIfd,
            PelTag::GPS_LATITUDE,
            new PelEntryRational(
                PelTag::GPS_LATITUDE,
                [$latDms['degrees'], 1],
                [$latDms['minutes'], 1],
                [(int)($latDms['seconds'] * 10000), 10000]
            ),
            'GPSLatitude'
        );

        // Longitude
        $lngRef = $lng >= 0 ? 'E' : 'W';
        $lngDms = $this->convertDdToDms(abs($lng));
        $this->trySetEntry(
            $gpsIfd,
            PelTag::GPS_LONGITUDE_REF,
            new PelEntryAscii(PelTag::GPS_LONGITUDE_REF, $lngRef),
            'GPSLongitudeRef'
        );
        $this->trySetEntry(
            $gpsIfd,
            PelTag::GPS_LONGITUDE,
            new PelEntryRational(
                PelTag::GPS_LONGITUDE,
                [$lngDms['degrees'], 1],
                [$lngDms['minutes'], 1],
                [(int)($lngDms['seconds'] * 10000), 10000]
            ),
            'GPSLongitude'
        );
    }

    /**
     * Convert decimal degrees to degrees/minutes/seconds.
     */
    private function convertDdToDms(float $dd): array
    {
        $degrees = (int)floor($dd);
        $minutesFloat = ($dd - $degrees) * 60;
        $minutes = (int)floor($minutesFloat);
        $seconds = ($minutesFloat - $minutes) * 60;

        return [
            'degrees' => $degrees,
            'minutes' => $minutes,
            'seconds' => $seconds
        ];
    }

    /**
     * Safely try to set an EXIF entry. Returns true on success, false on failure.
     * Used for tags that may not be supported by PEL library (like LensModel 0xA434).
     * Failed tags are tracked in $lastWriteWarnings for reporting to the user.
     */
    private function trySetEntry(PelIfd $ifd, int $tag, $entry, string $tagName = ''): bool
    {
        try {
            $ifd->addEntry($entry);
            return true;
        } catch (\Throwable $e) {
            $name = $tagName ?: \sprintf('0x%04X', $tag);
            $this->lastWriteWarnings[] = $name;
            Logger::warning('ExifService: Could not write EXIF tag', [
                'tag' => $name,
                'error' => $e->getMessage()
            ], 'upload');
            return false;
        }
    }

    /**
     * Get warnings from the last EXIF write operation.
     */
    public function getLastWriteWarnings(): array
    {
        return array_unique($this->lastWriteWarnings);
    }

    /**
     * Clear write warnings (called at start of new write operation).
     */
    private function clearWriteWarnings(): void
    {
        $this->lastWriteWarnings = [];
    }

    /**
     * Propagate EXIF data to original and all JPEG variants.
     *
     * @param int $imageId The image ID from database
     * @param array $exifData EXIF data to write
     * @param string $originalsDir Path to originals directory
     * @param string $mediaDir Path to public media directory
     * @return array Results with updated files and any errors
     */
    public function propagateExifToVariants(int $imageId, array $exifData, string $originalsDir, string $mediaDir): array
    {
        $results = [
            'success' => true,
            'updated' => [],
            'skipped' => [],
            'errors' => []
        ];

        $this->clearWriteWarnings();

        // Get image data from database
        $stmt = $this->db->pdo()->prepare('SELECT file_hash, original_path FROM images WHERE id = ?');
        $stmt->execute([$imageId]);
        $image = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$image) {
            $results['success'] = false;
            $results['errors'][] = 'Image not found in database';
            return $results;
        }

        $hash = $image['file_hash'];
        $ext = strtolower(pathinfo((string) $image['original_path'], PATHINFO_EXTENSION));

        // 1. Write to original (only if JPEG)
        if (in_array($ext, ['jpg', 'jpeg'])) {
            $originalPath = rtrim($originalsDir, '/') . '/' . $hash . '.' . $ext;
            if (is_file($originalPath)) {
                if ($this->writeToJpeg($originalPath, $exifData)) {
                    $results['updated'][] = 'original';
                } else {
                    $results['errors'][] = 'Failed to update original';
                }
            } else {
                $results['skipped'][] = 'original (file not found)';
            }
        } else {
            $results['skipped'][] = 'original (not JPEG)';
        }

        // 2. Write to all JPEG variants in media directory
        $sizes = ['sm', 'md', 'lg', 'xl', 'xxl'];
        // Albums with a password or marked NSFW keep their variants elsewhere
        $directories = array_unique([rtrim($mediaDir, '/'), (new ProtectedMediaStorage($this->db))->directoryForProtection(true)]);
        foreach ($sizes as $size) {
            foreach ($directories as $directory) {
                $variantPath = $directory . '/' . $imageId . '_' . $size . '.jpg';
                if (!is_file($variantPath)) {
                    continue;
                }
                if ($this->writeToJpeg($variantPath, $exifData)) {
                    $results['updated'][] = $size . '.jpg';
                } else {
                    $results['errors'][] = 'Failed to update ' . $size . '.jpg';
                }
            }
        }

        // WebP and AVIF variants are skipped (don't support EXIF)

        if (!empty($results['errors'])) {
            $results['success'] = false;
        }

        // Add warnings for unsupported tags (like LensModel)
        $warnings = $this->getLastWriteWarnings();
        if ($warnings !== []) {
            $results['warnings'] = $warnings;
        }

        return $results;
    }

    /**
     * Save edited fields in their columns and in the raw EXIF JSON. One
     * transaction: otherwise two editors saving the same photo could each
     * write back the JSON value the other has just changed.
     *
     * @param array<string, float|int|string|null> $exifData Column => value; columns come from the caller, never from the request.
     */
    public function saveEditedExif(int $imageId, array $exifData): void
    {
        if ($exifData === []) {
            return;
        }
        $pdo = $this->db->pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($exifData)));
            $pdo->prepare('UPDATE images SET ' . $set . ' WHERE id = ?')->execute([...array_values($exifData), $imageId]);
            $this->syncRawExif($imageId, $exifData);
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Keep the raw EXIF JSON in step with the edited fields, so that a value
     * removed in the editor does not come back from it.
     *
     * @param array<string, mixed> $exifData
     */
    public function syncRawExif(int $imageId, array $exifData): void
    {
        // SQLite transactions already hold the write lock
        $stmt = $this->db->pdo()->prepare('SELECT exif FROM images WHERE id = ?' . ($this->db->isMySQL() ? ' FOR UPDATE' : ''));
        $stmt->execute([$imageId]);
        $raw = json_decode((string)$stmt->fetchColumn(), true);
        $stmt->closeCursor();
        if (!is_array($raw)) {
            return;
        }

        foreach (self::RAW_KEYS as $field => $key) {
            if (!array_key_exists($field, $exifData)) {
                continue;
            }
            if ($exifData[$field] === null || $exifData[$field] === '') {
                unset($raw[$key]);
            } else {
                $raw[$key] = $exifData[$field];
            }
        }
        if (array_key_exists('gps_lat', $exifData) && array_key_exists('gps_lng', $exifData)) {
            if ($exifData['gps_lat'] === null || $exifData['gps_lng'] === null) {
                unset($raw['GPS']);
            } else {
                $raw['GPS'] = ['lat' => (float)$exifData['gps_lat'], 'lng' => (float)$exifData['gps_lng']];
            }
        }

        $this->db->execute('UPDATE images SET exif = ? WHERE id = ?', [
            json_encode($raw === [] ? new \stdClass() : $raw, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            $imageId,
        ]);
    }

    /**
     * Get all EXIF data for an image from database, merged with defaults.
     * Used by the admin EXIF editor to populate the form.
     *
     * @param int $imageId The image ID
     * @return array Complete EXIF data array
     */
    public function getExifForEditor(int $imageId): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT
                exif_make, exif_model, exif_lens_maker, exif_lens_model, software,
                focal_length, exposure_bias,
                flash, white_balance, exposure_program, metering_mode, exposure_mode,
                date_original, color_space, contrast, saturation, sharpness,
                scene_capture_type, light_source,
                gps_lat, gps_lng,
                artist, copyright,
                exif_extended, exif,
                iso, shutter_speed, aperture,
                camera_id, lens_id
            FROM images WHERE id = ?
        ');
        $stmt->execute([$imageId]);
        $data = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$data) {
            return [];
        }

        // For older images, fall back to raw exif JSON if dedicated fields are empty
        if (!empty($data['exif'])) {
            $rawExif = json_decode((string) $data['exif'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                Logger::warning('ExifService: Invalid JSON in exif field', [
                    'image_id' => $imageId,
                    'error' => json_last_error_msg()
                ], 'exif');
                $rawExif = null;
            }
            if (is_array($rawExif)) {
                // Map raw EXIF keys to editor field names (only if not already set)
                foreach (self::RAW_KEYS as $dbField => $exifKey) {
                    if (empty($data[$dbField]) && isset($rawExif[$exifKey])) {
                        $data[$dbField] = $rawExif[$exifKey];
                    }
                }
                // GPS fallback
                if (empty($data['gps_lat']) && !empty($rawExif['GPS']['lat'])) {
                    $data['gps_lat'] = $rawExif['GPS']['lat'];
                }
                if (empty($data['gps_lng']) && !empty($rawExif['GPS']['lng'])) {
                    $data['gps_lng'] = $rawExif['GPS']['lng'];
                }
            }
        }
        $data['date_original'] = self::normalizeDate($data['date_original'] ?? null);
        unset($data['exif']); // Don't expose raw JSON to editor

        // Decode extended EXIF JSON if present
        if (!empty($data['exif_extended'])) {
            $extended = json_decode((string) $data['exif_extended'], true);
            if (is_array($extended)) {
                $data = array_merge($data, $extended);
            }
        }

        // Get camera and lens names from lookup tables
        if ($data['camera_id']) {
            $stmt = $this->db->pdo()->prepare('SELECT make, model FROM cameras WHERE id = ?');
            $stmt->execute([$data['camera_id']]);
            $camera = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($camera) {
                $data['camera_make'] = $camera['make'];
                $data['camera_model'] = $camera['model'];
            }
        }

        if ($data['lens_id']) {
            $stmt = $this->db->pdo()->prepare('SELECT brand, model FROM lenses WHERE id = ?');
            $stmt->execute([$data['lens_id']]);
            $lens = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($lens) {
                $data['lens_brand'] = $lens['brand'];
                $data['lens_model'] = $lens['model'];
            }
        }

        return $data;
    }

    /**
     * Get human-readable options for EXIF select fields.
     * Returns arrays for populating dropdown menus in the editor.
     */
    public function getExifOptions(): array
    {
        return [
            'flash' => [
                0 => 'No Flash',
                1 => 'Flash Fired',
                5 => 'Flash Fired, No Strobe Return',
                7 => 'Flash Fired, Strobe Return Detected',
                8 => 'On, Did not fire',
                9 => 'Flash Fired, Compulsory',
                13 => 'Flash Fired, Compulsory, Return not detected',
                15 => 'Flash Fired, Compulsory, Return detected',
                16 => 'Off, Did not fire',
                24 => 'Auto, Did not fire',
                25 => 'Auto, Fired',
                29 => 'Auto, Fired, Return not detected',
                31 => 'Auto, Fired, Return detected',
            ],
            'white_balance' => [
                0 => 'Auto',
                1 => 'Manual',
            ],
            'exposure_program' => [
                0 => 'Not Defined',
                1 => 'Manual',
                2 => 'Program AE',
                3 => 'Aperture Priority',
                4 => 'Shutter Priority',
                5 => 'Creative (Slow)',
                6 => 'Action (Fast)',
                7 => 'Portrait',
                8 => 'Landscape',
            ],
            'metering_mode' => [
                0 => 'Unknown',
                1 => 'Average',
                2 => 'Center-weighted',
                3 => 'Spot',
                4 => 'Multi-spot',
                5 => 'Multi-segment',
                6 => 'Partial',
                255 => 'Other',
            ],
            'exposure_mode' => [
                0 => 'Auto',
                1 => 'Manual',
                2 => 'Auto Bracket',
            ],
            'color_space' => [
                1 => 'sRGB',
                2 => 'Adobe RGB',
                65535 => 'Uncalibrated',
            ],
            'contrast' => [
                0 => 'Normal',
                1 => 'Low',
                2 => 'High',
            ],
            'saturation' => [
                0 => 'Normal',
                1 => 'Low',
                2 => 'High',
            ],
            'sharpness' => [
                0 => 'Normal',
                1 => 'Soft',
                2 => 'Hard',
            ],
            'scene_capture_type' => [
                0 => 'Standard',
                1 => 'Landscape',
                2 => 'Portrait',
                3 => 'Night',
            ],
            'light_source' => [
                0 => 'Unknown',
                1 => 'Daylight',
                2 => 'Fluorescent',
                3 => 'Tungsten',
                4 => 'Flash',
                9 => 'Fine Weather',
                10 => 'Cloudy',
                11 => 'Shade',
                12 => 'Daylight Fluorescent',
                13 => 'Day White Fluorescent',
                14 => 'Cool White Fluorescent',
                15 => 'White Fluorescent',
                17 => 'Standard Light A',
                18 => 'Standard Light B',
                19 => 'Standard Light C',
                20 => 'D55',
                21 => 'D65',
                22 => 'D75',
                23 => 'D50',
                24 => 'ISO Studio Tungsten',
                255 => 'Other',
            ],
        ];
    }
}
