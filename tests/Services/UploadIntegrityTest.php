<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/**
 * What an upload stores and what the EXIF editor may change afterwards. Runs
 * in a sandbox because originals are shared files under storage/.
 */
final class UploadIntegrityTest extends TestCase
{
    private AppSandbox $site;

    protected function setUp(): void
    {
        $this->site = AppSandbox::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    /** @return array<string, mixed> */
    private function inSandbox(string $code): array
    {
        $prelude = <<<'PHP'
        use App\Services\ExifService; use App\Services\UploadService; use App\Support\Database;
        use lsolesen\pel\{PelJpeg,PelExif,PelTiff,PelIfd,PelTag,PelEntryAscii,PelEntryShort,PelEntryTime};
        copy('database/template.sqlite', 'storage/test.sqlite');
        $db = new Database(database: __DIR__ . '/storage/test.sqlite', isSqlite: true);
        $db->pdo()->exec("INSERT INTO categories(id,name,slug) VALUES (900,'c','c-900')");
        $db->pdo()->exec("INSERT INTO albums(id,title,slug,category_id) VALUES (1,'a','a',900),(2,'b','b',900)");
        $svc = new UploadService($db); $exif = new ExifService($db);
        function photo(string $name, array $o = []): string {
            $im = imagecreatetruecolor(64, 48); imagefill($im, 0, 0, imagecolorallocate($im, $o['r'] ?? 90, 40, 40));
            $path = __DIR__ . '/storage/tmp/' . $name; imagejpeg($im, $path, 90);
            $j = new PelJpeg($path); $e = new PelExif(); $t = new PelTiff(); $i = new PelIfd(PelIfd::IFD0); $x = new PelIfd(PelIfd::EXIF);
            $j->setExif($e); $e->setTiff($t); $t->setIfd($i); $i->addSubIfd($x);
            $i->addEntry(new PelEntryAscii(PelTag::MAKE, 'Acme')); $i->addEntry(new PelEntryAscii(PelTag::MODEL, 'One'));
            $i->addEntry(new PelEntryAscii(PelTag::ARTIST, $o['artist'] ?? 'Jane'));
            $x->addEntry(new PelEntryTime(PelTag::DATE_TIME_ORIGINAL, '2020:06:01 10:20:30', PelEntryTime::EXIF_STRING));
            $x->addEntry(new PelEntryShort(PelTag::COLOR_SPACE, 65535));
            $j->saveFile($path); return $path;
        }
        $up = fn (string $p, int $album = 1) => $svc->ingestAlbumUpload($album, ['error' => 0, 'tmp_name' => $p]);
        $row = fn (int $id) => $db->pdo()->query("SELECT * FROM images WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        $out = [];
        PHP;
        [$exit, $output] = $this->site->php($prelude . "\n" . $code . "\necho '@@' . json_encode(\$out);", ['CIMAISE_DISABLE_IMAGICK' => '1']);
        self::assertSame(0, $exit, $output);
        $result = json_decode(substr($output, (int) strrpos($output, "@@") + 2), true);
        self::assertIsArray($result, $output);
        return $result;
    }

    public function testCaptureDateSurvivesUploadAndEditor(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $a = $up(photo('a.jpg'));
        $out['db'] = $row($a['id'])['date_original'];
        $fields = $exif->getExifForEditor($a['id']);
        $out['write'] = $exif->propagateExifToVariants($a['id'], $fields, 'storage/originals', 'public/media')['success'];
        $out['file'] = exif_read_data($a['path'])['DateTimeOriginal'];
        $exif->propagateExifToVariants($a['id'], ['date_original' => 'yesterday'], 'storage/originals', 'public/media');
        $out['warnings'] = $exif->getLastWriteWarnings();
        $out['after_invalid'] = exif_read_data($a['path'])['DateTimeOriginal'];
        $out['leftovers'] = glob('storage/originals/*.tmp-*');
        PHP);
        self::assertSame('2020:06:01 10:20:30', $r['db']);
        self::assertTrue($r['write']);
        self::assertSame('2020:06:01 10:20:30', $r['file']);
        self::assertSame(['DateTimeOriginal'], $r['warnings']);
        self::assertSame('2020:06:01 10:20:30', $r['after_invalid']);
        self::assertSame([], $r['leftovers']);
    }

    public function testClearedFieldsLeaveTheFileAndDoNotComeBack(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $a = $up(photo('a.jpg')); $id = $a['id'];
        $exif->propagateExifToVariants($id, ['gps_lat' => 45.5, 'gps_lng' => 9.2], 'storage/originals', 'public/media');
        $exif->syncRawExif($id, ['gps_lat' => 45.5, 'gps_lng' => 9.2]);
        $out['before'] = isset(exif_read_data($a['path'])['GPSLatitude']);
        // an XMP packet with its own copy of the position
        $xmp = "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta xmlns:x='adobe:ns:meta/'><rdf:Description exif:GPSLatitude=\"45,30N\" dc:title=\"keep\"><exif:GPSLongitude>9,12E</exif:GPSLongitude></rdf:Description></x:xmpmeta>";
        $b = file_get_contents($a['path']);
        file_put_contents($a['path'], substr($b, 0, 2) . "\xFF\xE1" . pack('n', strlen($xmp) + 2) . $xmp . substr($b, 2));
        $cleared = ['gps_lat' => null, 'gps_lng' => null, 'artist' => ''];
        $out['ok'] = $exif->propagateExifToVariants($id, $cleared, 'storage/originals', 'public/media')['success'];
        $db->execute('UPDATE images SET gps_lat = NULL, gps_lng = NULL, artist = NULL WHERE id = ?', [$id]);
        $exif->syncRawExif($id, $cleared);
        $bytes = file_get_contents($a['path']); $read = exif_read_data($a['path']);
        $out['gps'] = isset($read['GPSLatitude']) || isset($read['GPSLatitudeRef']);
        $out['xmp'] = str_contains($bytes, '45,30N') || str_contains($bytes, '9,12E');
        $out['xmp_rest'] = str_contains($bytes, 'dc:title="keep"');
        $out['artist'] = $read['Artist'] ?? null; $out['make'] = $read['Make'] ?? null;
        $out['decodes'] = imagecreatefromjpeg($a['path']) !== false;
        $e = $exif->getExifForEditor($id);
        $out['editor'] = [$e['gps_lat'], $e['artist'], $e['exif_make']];
        PHP);
        self::assertTrue($r['before']);
        self::assertTrue($r['ok']);
        self::assertFalse($r['gps']);
        self::assertFalse($r['xmp']);
        self::assertTrue($r['xmp_rest']);
        self::assertNull($r['artist']);
        self::assertSame('Acme', $r['make']);
        self::assertTrue($r['decodes']);
        self::assertSame([null, null, 'Acme'], $r['editor']);
    }

    public function testUploadingTheSameFileAgainKeepsTheStoredCopy(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $p = photo('a.jpg'); copy($p, 'storage/tmp/b.jpg'); copy($p, 'storage/tmp/c.jpg');
        $a = $up($p);
        $exif->propagateExifToVariants($a['id'], ['artist' => 'Edited'], 'storage/originals', 'public/media');
        $hash = sha1_file($a['path']);
        $b = $up(__DIR__ . '/storage/tmp/b.jpg', 2);
        $out['same'] = $a['path'] === $b['path'] && sha1_file($a['path']) === $hash;
        $out['artist'] = $row($b['id'])['artist'];
        file_put_contents($a['path'], 'damaged');
        $up(__DIR__ . '/storage/tmp/c.jpg', 2);
        $out['healed'] = getimagesize($a['path']) !== false;
        $out['order'] = $db->pdo()->query('SELECT sort_order FROM images WHERE album_id = 2 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        PHP);
        self::assertTrue($r['same']);
        self::assertSame('Edited', $r['artist']);
        self::assertTrue($r['healed']);
        self::assertSame([0, 1], array_map(intval(...), $r['order']));
    }

    public function testLatin1ExifIsConvertedAndRawExifIsStored(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $a = $up(photo('a.jpg', ['artist' => "Ren\xE9 " . str_repeat('x', 400)]));
        $x = $row($a['id']);
        $out['artist'] = $x['artist']; $out['raw'] = json_decode($x['exif'], true)['Make'] ?? null; $out['space'] = (int) $x['color_space'];
        PHP);
        self::assertStringStartsWith('René x', $r['artist']);
        self::assertSame(255, mb_strlen($r['artist']));
        self::assertSame('Acme', $r['raw']);
        self::assertSame(65535, $r['space']);
    }

    public function testFailedInsertRemovesOnlyAnUnreferencedOriginal(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $db->pdo()->exec("CREATE TRIGGER refuse BEFORE INSERT ON images WHEN NEW.album_id = 2 BEGIN SELECT RAISE(ABORT, 'no'); END");
        $p = photo('a.jpg'); copy($p, 'storage/tmp/b.jpg');
        $a = $up($p);
        foreach ([__DIR__ . '/storage/tmp/b.jpg', photo('c.jpg', ['r' => 200])] as $path) {
            try { $up($path, 2); $out['thrown'][] = false; } catch (Throwable $e) { $out['thrown'][] = true; }
        }
        $out['files'] = array_map(basename(...), glob('storage/originals/*.jpg'));
        $out['kept'] = basename($a['path']);
        PHP);
        self::assertSame([true, true], $r['thrown']);
        self::assertSame([$r['kept']], $r['files']);
    }

    public function testRepairsOldDataOnce(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $bad = mb_convert_encoding('<p>perché</p>', 'UTF-8', 'ISO-8859-1');
        $db->execute('UPDATE albums SET body = ? WHERE id = 1', [$bad]);
        $db->pdo()->exec("INSERT INTO custom_field_types(id,name,label) VALUES (901,'x','X'),(902,'y','Y')");
        $db->pdo()->exec("INSERT INTO custom_field_values(id,field_type_id,value) VALUES (950,901,'opt')");
        $db->pdo()->exec("INSERT INTO album_custom_fields(album_id,field_type_id,field_value_id) VALUES (1,901,950),(1,902,950)");
        $db->pdo()->exec("INSERT INTO tags(id,name,slug) VALUES (977,'日本','')");
        $s = new App\Services\SettingsService($db); $s->set('about.text', $bad);
        $repair = new App\Services\DataRepairService($db); $repair->runPending();
        $out['body'] = $db->pdo()->query('SELECT body FROM albums WHERE id = 1')->fetchColumn();
        $out['fields'] = $db->pdo()->query('SELECT field_value_id, custom_value FROM album_custom_fields ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $out['slug'] = $db->pdo()->query('SELECT slug FROM tags WHERE id = 977')->fetchColumn();
        $out['about'] = (new App\Services\SettingsService($db))->get('about.text');
        $db->execute('UPDATE albums SET body = ? WHERE id = 1', ['Ã©']); $repair->runPending();
        $out['second'] = $db->pdo()->query('SELECT body FROM albums WHERE id = 1')->fetchColumn();
        PHP);
        self::assertSame(['<p>perché</p>', '<p>perché</p>', 'Ã©'], [$r['body'], $r['about'], $r['second']]);
        self::assertEquals([[950, null], [null, '950']], $r['fields']);
        self::assertSame('tag-977', $r['slug']);
    }
}
