<?php

declare(strict_types=1);

namespace App\Services\Imaging;

/** Reads the layout of a JPEG without decoding its pixels. */
final class JpegStructure
{
    /**
     * Metadata segments, up to the start of the image data.
     *
     * @return array{segments: list<array{marker: int, offset: int, length: int}>, scan: int|null}
     *         Offset and length of each payload; scan is the position of the first
     *         SOS marker, null when the headers end before it.
     */
    public static function headers(string $bytes): array
    {
        $segments = [];
        $at = str_starts_with($bytes, "\xFF\xD8") ? 2 : strlen($bytes);
        while (($marker = self::segmentAt($bytes, $at)) !== null) {
            if ($marker['marker'] === 0xDA) {
                return ['segments' => $segments, 'scan' => $at];
            }
            $segments[] = $marker;
            $at = $marker['offset'] + $marker['length'];
        }
        return ['segments' => $segments, 'scan' => null];
    }

    /**
     * Whether the image data goes on to its end marker. Decoders only warn about
     * a truncated photo and fill the rest with grey, so decoding proves nothing.
     */
    public static function isComplete(string $path): bool
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false || ($at = self::headers($bytes)['scan']) === null) {
            return false;
        }
        // Scans, with tables in between for progressive files. Inside a scan 0xFF
        // is followed by 0x00 or by a restart marker: anything else ends it.
        while (($segment = self::segmentAt($bytes, $at)) !== null) {
            $at = $segment['offset'] + $segment['length'];
            if ($segment['marker'] === 0xDA) {
                if (preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $match, PREG_OFFSET_CAPTURE, $at) !== 1) {
                    return false;
                }
                $at = $match[0][1];
            }
            if (substr($bytes, $at, 2) === "\xFF\xD9") {
                return true;
            }
        }
        return false;
    }

    /** @return array{marker: int, offset: int, length: int}|null Null when no whole segment starts there. */
    private static function segmentAt(string $bytes, int &$at): ?array
    {
        // Any number of 0xFF may fill the space before a marker
        while (substr($bytes, $at, 2) === "\xFF\xFF") {
            $at++;
        }
        $head = substr($bytes, $at, 4);
        if (strlen($head) < 4 || $head[0] !== "\xFF") {
            return null;
        }
        $length = (ord($head[2]) << 8) + ord($head[3]);
        if ($length < 2 || $at + 2 + $length > strlen($bytes)) {
            return null;
        }
        return ['marker' => ord($head[1]), 'offset' => $at + 4, 'length' => $length - 2];
    }
}
