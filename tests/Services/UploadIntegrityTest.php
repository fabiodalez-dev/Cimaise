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
        $db->execute('UPDATE albums SET body = ? WHERE id = 2', ["<p>caf\u{E9}\u{A0}\u{BB} dit</p>"]);
        $db->pdo()->exec("INSERT INTO custom_field_types(id,name,label) VALUES (901,'x','X'),(902,'y','Y')");
        $db->pdo()->exec("INSERT INTO custom_field_values(id,field_type_id,value) VALUES (950,901,'opt')");
        $db->pdo()->exec("INSERT INTO album_custom_fields(album_id,field_type_id,field_value_id) VALUES (1,901,950),(1,902,950)");
        $db->pdo()->exec("INSERT INTO tags(id,name,slug) VALUES (977,'日本',''),(978,'x','tag-977')");
        $db->pdo()->exec("INSERT INTO page_cache(cache_key,cache_type,data,data_hash,size_bytes,created_at,expires_at) VALUES ('home','home','{}','x',2,'2020-01-01 00:00:00','2999-01-01 00:00:00')");
        $db->pdo()->exec("CREATE TRIGGER no_clear BEFORE DELETE ON page_cache BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $s = new App\Services\SettingsService($db); $s->set('about.text', $bad);
        $repair = new App\Services\DataRepairService($db); $repair->runPending();
        $out['pending'] = (new App\Services\SettingsService($db))->get('repair.data_1_5_2');
        $db->pdo()->exec('DROP TRIGGER no_clear'); $repair->runPending();
        $out['done'] = (new App\Services\SettingsService($db))->get('repair.data_1_5_2');
        $out['cached'] = (int) $db->pdo()->query('SELECT COUNT(*) FROM page_cache')->fetchColumn();
        $out['body'] = $db->pdo()->query('SELECT body FROM albums WHERE id = 1')->fetchColumn();
        $out['fields'] = $db->pdo()->query('SELECT field_value_id, custom_value FROM album_custom_fields ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $out['slug'] = $db->pdo()->query('SELECT slug FROM tags WHERE id = 977')->fetchColumn();
        $out['about'] = (new App\Services\SettingsService($db))->get('about.text');
        $out['kept'] = array_column(json_decode((string) file_get_contents(__DIR__ . '/storage/backups/rich-text-before-1.5.2.json'), true), 'before');
        $db->execute('UPDATE albums SET body = ? WHERE id = 1', ['Ã©']); $repair->runPending();
        $out['second'] = $db->pdo()->query('SELECT body FROM albums WHERE id = 1')->fetchColumn();
        $out['correct'] = $db->pdo()->query('SELECT body FROM albums WHERE id = 2')->fetchColumn();
        PHP);
        self::assertSame(['<p>perché</p>', '<p>perché</p>', 'Ã©'], [$r['body'], $r['about'], $r['second']]);
        $bad = mb_convert_encoding('<p>perché</p>', 'UTF-8', 'ISO-8859-1');
        self::assertSame([$bad, $bad], $r['kept'], 'the texts as they were are kept before the repair');
        self::assertSame("<p>café\u{A0}» dit</p>", $r['correct']);
        self::assertEquals([[950, null], [null, '950']], $r['fields']);
        self::assertSame('tag-977-2', $r['slug']);
        self::assertSame([null, 'done', 0], [$r['pending'], $r['done'], $r['cached']], 'done only after the caches are cleared');
    }

    public function testRemovedValuesDoNotReturnFromASecondUpload(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $p = photo('a.jpg'); copy($p, 'storage/tmp/b.jpg');
        $a = $up($p);
        $exif->propagateExifToVariants($a['id'], ['exif_make' => null, 'exif_model' => null, 'date_original' => null, 'artist' => 'Edited'], 'storage/originals', 'public/media');
        $b = $up(__DIR__ . '/storage/tmp/b.jpg', 2);
        $out['edited'] = [$row($b['id'])['artist'], $row($b['id'])['exif_make']];

        $_ENV['CIMAISE_DISABLE_IMAGICK'] = '1';
        // GD drops the whole block when it turns a photo upright.
        $p = photo('c.jpg', ['r' => 10]);
        $j = new PelJpeg($p); $j->getExif()->getTiff()->getIfd()->addEntry(new PelEntryShort(PelTag::ORIENTATION, 6)); $j->saveFile($p);
        copy($p, 'storage/tmp/d.jpg');
        $c = $up($p); $d = $up(__DIR__ . '/storage/tmp/d.jpg', 2);
        $out['has_block'] = $exif->hasExifBlock($c['path']);
        $out['rotated'] = [$row($d['id'])['artist'], $row($d['id'])['exif_make'], (int) $row($d['id'])['width'], getimagesize($c['path'])[0]];
        PHP);
        self::assertSame(['Edited', null], $r['edited']);
        self::assertFalse($r['has_block']);
        self::assertSame(['Jane', 'Acme', 48, 48], $r['rotated']);
    }

    public function testAnOriginalInUseIsDeletedLater(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $gone = $up(photo('a.jpg')); $again = $up(photo('b.jpg', ['r' => 200]));
        foreach (glob('storage/image-jobs/*.job') as $job) { unlink($job); }
        $path = fn (array $u) => '/storage/originals/' . basename($u['path']);
        $lock = new ReflectionMethod(UploadService::class, 'lockOriginal');
        $row2 = $row($again['id']);
        $db->pdo()->exec('DELETE FROM images');
        foreach ([$gone, $again] as $u) {
            $held = $lock->invoke(null, basename($u['path']), 0.0);
            $out['returned'][] = UploadService::deleteOriginalIfUnreferenced($db, $path($u), 0.0);
            fclose($held);
        }
        $out['kept'] = is_file($gone['path']);
        $queue = new App\Services\ImageJobQueue($db);
        $out['too_soon'] = $queue->hasDueJobs();
        foreach (glob('storage/image-jobs/*.original') as $marker) { touch($marker, time() - 60); }
        // The second photo is uploaded again in the meantime.
        $db->execute('INSERT INTO images(album_id, original_path, file_hash, width, height, mime) VALUES(1, ?, ?, 64, 48, ?)', [$path($again), $row2['file_hash'], 'image/jpeg']);
        $out['due'] = $queue->hasDueJobs();
        // Still busy: the marker is renewed, not lost.
        $held = $lock->invoke(null, basename($gone['path']), 0.0);
        $queue->drain();
        fclose($held);
        $out['busy'] = [is_file($gone['path']), count(glob('storage/image-jobs/*.original')), $queue->hasDueJobs()];
        foreach (glob('storage/image-jobs/*.original') as $marker) { touch($marker, time() - 60); }
        $queue->drain();
        $out['after'] = [is_file($gone['path']), is_file($again['path']), glob('storage/image-jobs/*.original')];
        PHP);
        self::assertSame([false, false], $r['returned']);
        self::assertTrue($r['kept']);
        self::assertSame([false, true], [$r['too_soon'], $r['due']]);
        self::assertSame([true, 1, false], $r['busy']);
        self::assertSame([false, true, []], $r['after']);
    }

    public function testEditsAreSavedTogetherOrNotAtAll(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $a = $up(photo('a.jpg')); $id = $a['id'];
        $state = fn () => [$row($id)['artist'], json_decode($row($id)['exif'], true)['Artist'] ?? null];
        $exif->saveEditedExif($id, ['artist' => 'New']);
        $out['saved'] = $state();
        $db->pdo()->exec("CREATE TRIGGER refuse BEFORE UPDATE OF exif ON images BEGIN SELECT RAISE(ABORT, 'no'); END");
        try { $exif->saveEditedExif($id, ['artist' => null]); $out['thrown'] = false; } catch (Throwable) { $out['thrown'] = true; }
        $out['refused'] = $state();
        $db->pdo()->exec('DROP TRIGGER refuse');
        // Inside the caller's transaction, which stays the caller's.
        $db->pdo()->beginTransaction();
        $exif->saveEditedExif($id, ['artist' => 'Other']);
        $out['open'] = $db->pdo()->inTransaction();
        $db->pdo()->rollBack();
        $out['rolled_back'] = $state();
        PHP);
        self::assertSame(['New', 'New'], $r['saved']);
        self::assertTrue($r['thrown']);
        self::assertSame(['New', 'New'], $r['refused']);
        self::assertTrue($r['open']);
        self::assertSame(['New', 'New'], $r['rolled_back']);
    }

    public function testTimestampsOutsideTheExifYearsAreNotDates(): void
    {
        self::assertNull(\App\Services\ExifService::normalizeDate('-99999999999'));
        self::assertSame('1960:01:01 00:00:00', \App\Services\ExifService::normalizeDate('-315619200'));
        self::assertSame('2020:06:01 10:20:30', \App\Services\ExifService::normalizeDate(1591006830));
    }

    public function testATruncatedOriginalIsReplacedByTheUpload(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        foreach ([false, true] as $progressive) {
            // Noise, so that most of the file is image data
            $im = imagecreatetruecolor(200, 200);
            for ($i = 0; $i < 40000; $i++) { imagesetpixel($im, $i % 200, intdiv($i, 200), ($i * 2654435761) & 0xFFFFFF); }
            imageinterlace($im, $progressive);
            $p = __DIR__ . '/storage/tmp/noise.jpg'; imagejpeg($im, $p, 90);
            $whole = file_get_contents($p);
            copy($p, 'storage/tmp/again.jpg'); copy($p, 'storage/tmp/edited.jpg');
            $a = $up($p);
            // Headers stay valid, and GD still returns an image.
            file_put_contents($a['path'], substr($whole, 0, intdiv(strlen($whole), 2)));
            $state = [getimagesize($a['path'])[0] === 200, @imagecreatefromjpeg($a['path']) !== false];
            $up(__DIR__ . '/storage/tmp/again.jpg', 2);
            $state[] = file_get_contents($a['path']) === $whole;
            $exif->writeToJpeg($a['path'], ['artist' => 'Edited']);
            $edited = sha1_file($a['path']);
            $up(__DIR__ . '/storage/tmp/edited.jpg', 2);
            $state[] = sha1_file($a['path']) === $edited && $edited !== sha1($whole);
            $out['states'][] = $state;
        }
        $out['leftovers'] = glob('storage/originals/*.tmp-*');
        PHP);
        self::assertSame([[true, true, true, true], [true, true, true, true]], $r['states']);
        self::assertSame([], $r['leftovers']);
    }

    public function testAFailedRotationKeepsTheOriginal(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $_ENV['CIMAISE_DISABLE_IMAGICK'] = '1';
        // No room in the name for the suffix of the temporary file: fails for root too.
        $long = photo(str_repeat('a', 245) . '.jpg'); $before = sha1_file($long); $level = ob_get_level();
        $out['refused'] = $exif->normalizeOrientation($long, 6);
        $out['same'] = sha1_file($long) === $before;
        $p = photo('a.jpg');
        $out['rotated'] = $exif->normalizeOrientation($p, 6);
        $out['size'] = array_slice(getimagesize($p), 0, 2);
        $out['buffers'] = ob_get_level() - $level;
        PHP);
        self::assertSame(['refused' => false, 'same' => true, 'rotated' => true, 'size' => [48, 64], 'buffers' => 0], $r);
    }

    public function testAFileWhoseXmpPositionCannotBeRemovedIsReported(): void
    {
        $r = $this->inSandbox(<<<'PHP'
        $a = $up(photo('a.jpg')); $whole = file_get_contents($a['path']);
        $write = function (string $xmp) use ($a, $whole, $exif): array {
            $data = "http://ns.adobe.com/xap/1.0/\0" . $xmp;
            file_put_contents($a['path'], substr($whole, 0, 2) . "\xFF\xE1" . pack('n', strlen($data) + 2) . $data . substr($whole, 2));
            $before = sha1_file($a['path']);
            return [$exif->writeToJpeg($a['path'], ['gps_lat' => null, 'gps_lng' => null]), sha1_file($a['path']) === $before];
        };
        $out['broken'] = $write('<x:xmpmeta xmlns:x="adobe:ns:meta/"><a:GPSLatitude>45</x:xmpmeta>');
        $out['harmless'] = $write('<x:xmpmeta xmlns:x="adobe:ns:meta/"><broken></x:xmpmeta>')[0];
        PHP);
        self::assertSame([false, true], $r['broken']);
        self::assertTrue($r['harmless']);
    }
}
