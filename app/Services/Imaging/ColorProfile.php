<?php

declare(strict_types=1);

namespace App\Services\Imaging;

/**
 * Colour management for generated images: variants lose their ICC profile with
 * the rest of the metadata, so pixels must already be sRGB by then.
 */
final class ColorProfile
{
    private static ?string $srgb = null;

    /**
     * Convert to sRGB using the embedded profile. Returns the original profile
     * when the conversion is impossible (no lcms delegate): the caller must put
     * it back after stripping metadata, or colours would shift.
     */
    public static function convertToSrgb(\Imagick $image): ?string
    {
        $profile = $image->getImageProfiles('icc', true)['icc'] ?? '';
        if ($profile !== '') {
            try {
                $image->profileImage('icc', self::srgb());
                // Q16-HDRI builds keep out-of-gamut values, even negative ones
                $image->clampImage();
                return null;
            } catch (\Throwable) {
                return $profile;
            }
        }
        if (!in_array($image->getImageColorspace(), [\Imagick::COLORSPACE_SRGB, \Imagick::COLORSPACE_GRAY], true)) {
            $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
        }
        return null;
    }

    /**
     * GD ignores profiles and drops them. Copy the one of a JPEG source into
     * the JPEG that GD wrote, so browsers read its colours correctly. GD turns
     * CMYK into RGB while decoding: a CMYK profile no longer fits the pixels.
     */
    public static function copyJpegProfile(string $source, string $destination): void
    {
        $bytes = (string) @file_get_contents($destination);
        $result = self::withJpegProfile($source, $bytes);
        if ($result === $bytes) {
            return;
        }
        $temporary = $destination . '.tmp-' . bin2hex(random_bytes(6));
        if (@file_put_contents($temporary, $result) !== strlen($result) || !@rename($temporary, $destination)) {
            \App\Services\UploadService::safeUnlink($temporary);
        }
    }

    /** $bytes, a JPEG that GD made from $source, with the profile of $source if it fits. */
    public static function withJpegProfile(string $source, string $bytes): string
    {
        $segments = self::jpegProfileSegments($source);
        if ($segments === '' || !str_starts_with($bytes, "\xFF\xD8")) {
            return $bytes;
        }
        // Keep the JFIF header first
        $at = 2;
        if (substr($bytes, 2, 2) === "\xFF\xE0") {
            $length = unpack('n', substr($bytes, 4, 2));
            $at = 4 + (int)($length[1] ?? 0);
        }
        return substr($bytes, 0, $at) . $segments . substr($bytes, $at);
    }

    /** The ICC segments of a JPEG, or '' when its profile does not describe RGB or grey pixels. */
    private static function jpegProfileSegments(string $path): string
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            return '';
        }
        $segments = '';
        $colorSpace = '';
        try {
            if (fread($file, 2) !== "\xFF\xD8") {
                return '';
            }
            while (($head = fread($file, 4)) !== false && strlen($head) === 4 && $head[0] === "\xFF" && $head[1] !== "\xDA") {
                $length = (int)(unpack('n', substr($head, 2))[1] ?? 0);
                if ($length < 2) {
                    return '';
                }
                $data = $length > 2 ? (string)fread($file, $length - 2) : '';
                if (strlen($data) !== $length - 2) {
                    return '';
                }
                if ($head[1] === "\xE2" && str_starts_with($data, "ICC_PROFILE\0")) {
                    $segments .= $head . $data;
                    // Chunk number 1 starts with the profile header
                    if (($data[12] ?? '') === "\x01") {
                        $colorSpace = substr($data, 14 + 16, 4);
                    }
                }
            }
        } finally {
            fclose($file);
        }
        return in_array($colorSpace, ['RGB ', 'GRAY'], true) ? $segments : '';
    }

    /** A minimal ICC v4 sRGB profile (D50-adapted primaries, exact sRGB curve). */
    public static function srgb(): string
    {
        if (self::$srgb !== null) {
            return self::$srgb;
        }
        $fixed = static fn (float ...$values): string => implode('', array_map(static fn (float $v): string => pack('N', (int)round($v * 65536)), $values));
        $xyz = static fn (float $x, float $y, float $z): string => "XYZ \0\0\0\0" . $fixed($x, $y, $z);
        $text = static function (string $value): string {
            $utf16 = (string)mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
            return "mluc\0\0\0\0" . pack('NN', 1, 12) . 'enUS' . pack('NN', strlen($utf16), 28) . $utf16;
        };
        $curve = "para\0\0\0\0" . pack('nn', 3, 0) . $fixed(2.4, 1 / 1.055, 0.055 / 1.055, 1 / 12.92, 0.04045);
        $tags = [
            'desc' => $text('sRGB'),
            'cprt' => $text('No copyright'),
            'wtpt' => $xyz(0.9642, 1.0, 0.8249),
            'rXYZ' => $xyz(0.4360747, 0.2225045, 0.0139322),
            'gXYZ' => $xyz(0.3850649, 0.7168786, 0.0971045),
            'bXYZ' => $xyz(0.1430804, 0.0606169, 0.7141733),
            'rTRC' => $curve, 'gTRC' => $curve, 'bTRC' => $curve,
        ];

        $offset = 128 + 4 + 12 * count($tags);
        $table = pack('N', count($tags));
        $data = '';
        $written = [];
        foreach ($tags as $name => $value) {
            if (!isset($written[$value])) {
                $written[$value] = $offset + strlen($data);
                $data .= $value . str_repeat("\0", (4 - strlen($value) % 4) % 4);
            }
            $table .= $name . pack('NN', $written[$value], strlen($value));
        }
        $size = 128 + strlen($table) + strlen($data);
        $header = pack('N', $size) . "\0\0\0\0" . "\x04\x20\0\0" . 'mntrRGB XYZ ' . pack('n6', 2026, 1, 1, 0, 0, 0) . 'acsp';
        $header = str_pad($header, 68, "\0") . $fixed(0.9642, 1.0, 0.8249);

        return self::$srgb = str_pad($header, 128, "\0") . $table . $data;
    }
}
