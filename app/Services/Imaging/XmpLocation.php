<?php

declare(strict_types=1);

namespace App\Services\Imaging;

/**
 * Removes the position from the XMP packets of a JPEG. Properties are found by
 * their GPS* name under any prefix: the prefix is free in XML, and cameras also
 * repeat the position in namespaces of their own. Everything is blanked in
 * place, so no segment length or offset changes.
 */
final class XmpLocation
{
    private const PACKET = "http://ns.adobe.com/xap/1.0/\0";
    private const EXTENSION = "http://ns.adobe.com/xmp/extension/\0";
    /** Extension header after the signature: GUID, full length, offset. */
    private const GUID = 32;
    private const EXTENSION_HEADER = 40;

    private const NAME = '(?:[^\s=<>"\'/:]+:)?gps[^\s=<>"\'/:]*';
    private const ATTRIBUTES = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*+';

    /** @throws \RuntimeException when a packet may still hold a position. */
    public static function remove(string $bytes): string
    {
        $headers = JpegStructure::headers($bytes);
        $extensions = [];
        $packets = [];
        foreach ($headers['segments'] as ['marker' => $marker, 'offset' => $offset, 'length' => $length]) {
            if ($marker !== 0xE1) {
                continue;
            }
            $data = substr($bytes, $offset, $length);
            if (str_starts_with($data, self::PACKET)) {
                $start = strlen(self::PACKET);
                $packets[] = [$offset + $start, $length - $start];
            } elseif (str_starts_with($data, self::EXTENSION)) {
                $start = strlen(self::EXTENSION);
                $position = unpack('N', substr($data, $start + self::GUID + 4, 4));
                $extensions[substr($data, $start, self::GUID)][] = [
                    (int) ($position[1] ?? 0),
                    $offset + $start + self::EXTENSION_HEADER,
                    max(0, $length - $start - self::EXTENSION_HEADER),
                ];
            }
        }
        foreach ($packets as [$offset, $length]) {
            $bytes = substr_replace($bytes, self::clean(substr($bytes, $offset, $length)), $offset, $length);
        }
        foreach ($extensions as $guid => $chunks) {
            $bytes = self::cleanExtension($bytes, (string) $guid, $chunks, $packets);
        }

        // Previews stored after the image data have packets of their own.
        $at = $headers['scan'] ?? 0;
        while (($start = strpos($bytes, '<x:xmpmeta', $at)) !== false) {
            $end = strpos($bytes, '</x:xmpmeta>', $start);
            $length = ($end === false ? strlen($bytes) : $end + strlen('</x:xmpmeta>')) - $start;
            $bytes = substr_replace($bytes, self::clean(substr($bytes, $start, $length)), $start, $length);
            $at = $start + $length;
        }
        return $bytes;
    }

    /**
     * A packet too long for one segment is split over several, at any byte.
     *
     * @param list<array{0: int, 1: int, 2: int}> $chunks Position in the packet, offset and length in the file
     * @param list<array{0: int, 1: int}> $packets Main packets, which name the extension by its GUID
     */
    private static function cleanExtension(string $bytes, string $guid, array $chunks, array $packets): string
    {
        sort($chunks);
        $packet = '';
        foreach ($chunks as [$position, $offset, $length]) {
            // With repeated, overlapping or missing parts, each reader may put
            // together a different packet: none can be declared clean.
            if ($position !== strlen($packet)) {
                throw new \RuntimeException('The extended XMP metadata is damaged');
            }
            $packet .= substr($bytes, $offset, $length);
        }
        $clean = self::clean($packet);
        if ($clean === $packet) {
            return $bytes;
        }
        // The GUID is the MD5 of the content
        $newGuid = strtoupper(md5($clean));
        $at = 0;
        foreach ($chunks as [, $offset, $length]) {
            $bytes = substr_replace($bytes, substr($clean, $at, $length), $offset, $length);
            $bytes = substr_replace($bytes, $newGuid, $offset - self::EXTENSION_HEADER, self::GUID);
            $at += $length;
        }
        foreach ($packets as [$offset, $length]) {
            $bytes = substr_replace($bytes, str_ireplace($guid, $newGuid, substr($bytes, $offset, $length)), $offset, $length);
        }
        return $bytes;
    }

    private static function clean(string $packet): string
    {
        if (!self::mentionsGps($packet)) {
            return $packet;
        }
        $blank = static fn (array $match): string => str_repeat(' ', strlen($match[0]));
        $name = self::NAME;
        $attributes = self::ATTRIBUTES;
        $clean = preg_replace_callback("~<({$name})(?=[\\s/>]){$attributes}(?:(?<=/)>|>.*?</\\1\\s*>)~is", $blank, $packet);
        if ($clean !== null) {
            $clean = preg_replace_callback(
                "~<[^!?/\\s]{$attributes}>~s",
                static fn (array $tag): string => (string) preg_replace_callback("~\\s(?!xmlns)({$name})\\s*=\\s*(?:\"[^\"]*\"|'[^']*')~i", $blank, $tag[0]),
                $clean
            );
        }
        if ($clean === null || strlen($clean) !== strlen($packet) || !self::isClean($clean)) {
            throw new \RuntimeException('The position could not be removed from the XMP metadata');
        }
        return $clean;
    }

    /** XML names cannot be escaped, so a property is always spelled out; NULs are UTF-16. */
    private static function mentionsGps(string $packet): bool
    {
        return stripos(str_replace("\0", '', $packet), 'gps') !== false;
    }

    private static function isClean(string $packet): bool
    {
        if (!self::mentionsGps($packet)) {
            return true;
        }
        // Something still says GPS, perhaps only a caption: let a parser decide.
        // Entities are never expanded, and a packet that declares any is refused.
        $document = new \DOMDocument();
        if (stripos($packet, '<!DOCTYPE') !== false
            || !@$document->loadXML(trim($packet, " \t\r\n\0"), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return false;
        }
        foreach ((new \DOMXPath($document))->query('//* | //@*') ?: [] as $node) {
            if (stripos((string) $node->localName, 'gps') === 0) {
                return false;
            }
        }
        return true;
    }
}
