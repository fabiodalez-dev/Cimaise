<?php

declare(strict_types=1);

use App\Services\Imaging\JpegStructure;
use App\Services\Imaging\XmpLocation;
use PHPUnit\Framework\TestCase;

final class XmpLocationTest extends TestCase
{
    private const PACKET = "http://ns.adobe.com/xap/1.0/\0";
    private const EXTENSION = "http://ns.adobe.com/xmp/extension/\0";

    private static function jpeg(string ...$payloads): string
    {
        $segments = '';
        foreach ($payloads as $payload) {
            $segments .= "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        }
        return "\xFF\xD8" . $segments . "\xFF\xDA\x00\x02pixels\xFF\xD9";
    }

    private static function rdf(string $attributes, string $content): string
    {
        return "<?xpacket begin='' id='W5M0MpCehiHzreSzNTczkc9d'?><x:xmpmeta xmlns:x=\"adobe:ns:meta/\">"
            . '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/"'
            . " xmlns:gps='http://ns.adobe.com/exif/1.0/' xmlns:e='http://ns.adobe.com/exif/1.0/' xmlns:dji='http://www.dji.com/drone-dji/1.0/'"
            . " {$attributes}>{$content}</rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end='w'?>";
    }

    public function testThePositionGoesUnderAnyPrefixAndInEveryForm(): void
    {
        $file = self::jpeg(self::PACKET . self::rdf(
            "e:GPSLatitude=\"11.1\" gps:GPSLongitude = '22.2' dji:GpsLatitude=\"33.3\" dc:title=\"a > gps photo\"",
            "<e:GPSAltitude>44.4</e:GPSAltitude><gps:GPSMapDatum\n/><e:GPSDest rdf:parseType='Resource'><dc:x>55.5</dc:x></e:GPSDest>"
            . '<dc:description>GPS track</dc:description><e:Flash>1</e:Flash>'
        ));
        $clean = XmpLocation::remove($file);

        self::assertSame(strlen($file), strlen($clean));
        self::assertDoesNotMatchRegularExpression('/11\.1|22\.2|33\.3|44\.4|55\.5|GPSMapDatum/', $clean);
        foreach (['dc:title="a > gps photo"', 'GPS track', '<e:Flash>1</e:Flash>'] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
        self::assertSame(JpegStructure::headers($file), JpegStructure::headers($clean));
        self::assertSame($clean, XmpLocation::remove($clean));
    }

    public function testAnExtensionSplitInsideAValueIsCleaned(): void
    {
        $packet = self::rdf('', '<dc:rights>Mine</dc:rights><e:GPSLatitude>11.1</e:GPSLatitude>');
        $guid = strtoupper(md5($packet));
        $cut = (int) strpos($packet, '11.1') + 2;
        $chunk = static fn (int $at, string $data): string => self::EXTENSION . $guid . pack('NN', strlen($packet), $at) . $data;
        $file = self::jpeg(
            self::PACKET . self::rdf("xmlns:n='http://ns.adobe.com/xmp/note/' n:HasExtendedXMP='{$guid}'", ''),
            $chunk($cut, substr($packet, $cut)),
            $chunk(0, substr($packet, 0, $cut))
        );
        $clean = XmpLocation::remove($file);

        [$main, $second, $first] = array_map(
            static fn (array $segment): string => substr($clean, $segment['offset'], $segment['length']),
            JpegStructure::headers($clean)['segments']
        );
        $joined = substr($first, strlen(self::EXTENSION) + 40) . substr($second, strlen(self::EXTENSION) + 40);
        self::assertSame(strlen($packet), strlen($joined));
        self::assertStringNotContainsString('GPSLatitude', $joined);
        self::assertStringContainsString('<dc:rights>Mine</dc:rights>', $joined);
        $newGuid = strtoupper(md5($joined));
        self::assertStringContainsString("HasExtendedXMP='{$newGuid}'", $main);
        self::assertSame([$newGuid, $newGuid], [substr($first, strlen(self::EXTENSION), 32), substr($second, strlen(self::EXTENSION), 32)]);
    }

    public function testAnExtensionThatCanBeReadInTwoWaysIsRefused(): void
    {
        $dirty = self::rdf('', '<e:GPSLatitude>11.1</e:GPSLatitude>');
        $harmless = str_pad(self::rdf('', ''), strlen($dirty));
        $chunk = static fn (int $at, string $data): string => self::EXTENSION . str_repeat('A', 32) . pack('NN', strlen($dirty), $at) . $data;
        foreach ([
            'repeated' => [$chunk(0, $dirty), $chunk(0, $harmless)],
            'overlapping' => [$chunk(0, $harmless), $chunk(10, substr($dirty, 10))],
            'missing' => [$chunk(10, substr($harmless, 10))],
        ] as $case => $chunks) {
            try {
                XmpLocation::remove(self::jpeg(self::PACKET . self::rdf('', ''), ...$chunks));
                self::fail($case);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testWhatCannotBeCheckedIsRefused(): void
    {
        $entity = '<!DOCTYPE a [<!ENTITY p "<e:GPSLatitude>11.1</e:GPSLatitude>">]><a>&p;</a>';
        $utf16 = (string) mb_convert_encoding(self::rdf('e:GPSLatitude="11.1"', ''), 'UTF-16BE', 'UTF-8');
        foreach (['entity' => $entity, 'utf-16' => $utf16, 'nested' => self::rdf('', '<e:GPSa><e:GPSa>1</e:GPSa>2</e:GPSa>')] as $case => $packet) {
            try {
                XmpLocation::remove(self::jpeg(self::PACKET . $packet));
                self::fail($case);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
