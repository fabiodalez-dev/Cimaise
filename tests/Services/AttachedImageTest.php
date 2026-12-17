<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/AppSandbox.php';

use PHPUnit\Framework\TestCase;

/**
 * A photo added to a second album owns its variants. Runs in a copy of the
 * application because it creates, moves and deletes real media files.
 */
final class AttachedImageTest extends TestCase
{
    private const SETUP = <<<'PHP'
        use App\Services\{ImageAttachmentService, ProtectedMediaStorage, SettingsService, UploadService, VariantMaintenanceService};
        $db = new App\Support\Database(database: __DIR__ . '/database/test.sqlite', isSqlite: true);
        $pdo = $db->pdo();
        $pdo->exec(file_get_contents(__DIR__ . '/database/schema.sqlite.sql'));
        $settings = new SettingsService($db);
        $settings->setMany(['image.formats' => ['avif' => false, 'webp' => false, 'jpg' => true, 'jxl' => false], 'image.breakpoints' => ['sm' => 40, 'md' => 80]]);
        $pdo->exec("INSERT INTO categories(id, name, slug) VALUES(50, 'C', 'c50');
            INSERT INTO locations(id, name, slug) VALUES(5, 'Rome', 'rome');
            INSERT INTO albums(id, title, slug, category_id, is_published, is_nsfw) VALUES
                (1, 'Open', 'open', 50, 1, 0), (2, 'Other', 'other', 50, 1, 0), (3, 'Nsfw', 'nsfw', 50, 1, 1), (4, 'Nsfw 2', 'nsfw2', 50, 1, 1)");
        function photo(App\Support\Database $db, int $id, int $album): array {
            $file = __DIR__ . "/storage/originals/{$id}.jpg";
            $image = imagecreatetruecolor(120, 90);
            imagefilledrectangle($image, 0, 0, 119, 89, imagecolorallocate($image, $id % 255, 90, 120));
            imagejpeg($image, $file);
            $db->pdo()->exec("INSERT INTO images(id, album_id, original_path, file_hash, width, height, mime, caption, location_id, gps_lat, focal_length, copyright, sort_order)
                VALUES({$id}, {$album}, '/storage/originals/{$id}.jpg', 'hash{$id}', 120, 90, 'image/jpeg', 'Caption', 5, 41.9, 50, 'Me', 7)");
            (new UploadService($db))->generateVariantsForImage($id);
            return $db->pdo()->query("SELECT * FROM images WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        }
        function paths(App\Support\Database $db, int $id): array {
            return $db->pdo()->query("SELECT path FROM image_variants WHERE image_id = {$id} ORDER BY path")->fetchAll(PDO::FETCH_COLUMN);
        }
        function check(bool $ok, string $what): void { if (!$ok) { echo "FAILED: {$what}\n"; } }
        $public = __DIR__ . '/public/media/'; $private = __DIR__ . '/storage/protected-media/';

        PHP;

    private AppSandbox $sandbox;

    protected function setUp(): void
    {
        if (!function_exists('imagejpeg')) {
            self::markTestSkipped('GD is needed to make the fixture photos');
        }
        $this->sandbox = AppSandbox::create();
    }

    protected function tearDown(): void
    {
        if (isset($this->sandbox)) {
            $this->sandbox->destroy();
        }
    }

    private function runInSandbox(string $code): void
    {
        [$exit, $output] = $this->sandbox->php(self::SETUP . $code . "\necho 'finished';");
        self::assertSame([0, 'finished'], [$exit, trim($output)]);
    }

    public function testTheCopyOwnsItsVariantsAndKeepsTheMetadata(): void
    {
        $this->runInSandbox(<<<'PHP'
            $source = photo($db, 900, 1);
            $pdo->exec("INSERT INTO image_location(image_id, location_id) VALUES(900, 5)");
            photo($db, 901, 2);
            $new = (new ImageAttachmentService($db))->attach($source, 2)['id'];
            $row = $pdo->query("SELECT * FROM images WHERE id = {$new}")->fetch(PDO::FETCH_ASSOC);
            foreach (['caption', 'location_id', 'gps_lat', 'focal_length', 'copyright', 'original_path', 'file_hash'] as $column) {
                check($row[$column] == $source[$column], $column);
            }
            check((int) $row['sort_order'] === 8, 'goes last');
            check((int) $pdo->query("SELECT COUNT(*) FROM image_location WHERE image_id = {$new}")->fetchColumn() === 1, 'locations');
            check(paths($db, $new) === ["/media/{$new}_md.jpg", "/media/{$new}_sm.jpg"], 'own paths');
            check(is_file(__DIR__ . "/storage/image-jobs/{$new}.job") || glob(__DIR__ . "/storage/image-jobs/{$new}*") !== [], 'missing sizes are queued');

            // Deleting the source leaves the copy whole.
            $old = paths($db, 900);
            $pdo->exec('DELETE FROM images WHERE id = 900');
            foreach ($old as $path) { (new ProtectedMediaStorage($db))->deleteVariantCopies($path); }
            UploadService::deleteOriginalIfUnreferenced($db, $source['original_path']);
            check(!is_file($public . '900_sm.jpg') && is_file($public . $new . '_sm.jpg') && is_file($public . $new . '_md.jpg'), 'copy files');
            check(is_file(__DIR__ . '/storage/originals/900.jpg'), 'shared original');
            PHP);
    }

    public function testACopyFollowsTheProtectionOfItsOwnAlbum(): void
    {
        $this->runInSandbox(<<<'PHP'
            $new = (new ImageAttachmentService($db))->attach(photo($db, 910, 1), 3)['id'];
            check(is_file($private . $new . '_md.jpg') && !is_file($public . $new . '_md.jpg'), 'private copy');
            check(is_file($public . $new . '_blur.jpg'), 'blurred preview');
            check(is_file($public . '910_md.jpg'), 'source stays public');
            check((new ProtectedMediaStorage($db))->resolveVariantPath("/media/{$new}_md.jpg", true) === realpath($private . $new . '_md.jpg'), 'served from private');
            $again = (new ImageAttachmentService($db))->attach(photo($db, 915, 3), 4)['id'];
            check(is_file($private . $again . '_md.jpg') && glob($public . $again . '_[sm]*') === [], 'protected to protected');
            PHP);
    }

    public function testRowsSharedByOlderVersionsAreRepairedOnce(): void
    {
        $this->runInSandbox(<<<'PHP'
            // Source in an NSFW album, copy in an open one, as older versions could leave them.
            photo($db, 920, 1);
            $pdo->exec("UPDATE images SET album_id = 3 WHERE id = 920");
            photo($db, 921, 1); photo($db, 922, 1);
            foreach ([[923, 920], [924, 921], [925, 922]] as [$copy, $from]) {
                $pdo->exec("INSERT INTO images(id, album_id, original_path, file_hash, width, height, mime) VALUES({$copy}, 2, '/storage/originals/{$from}.jpg', 'h{$copy}', 120, 90, 'image/jpeg')");
                $pdo->exec("INSERT INTO image_variants(image_id, variant, format, path, width, height, size_bytes) SELECT {$copy}, variant, format, path, width, height, size_bytes FROM image_variants WHERE image_id = {$from}");
            }
            $pdo->exec('DELETE FROM images WHERE id = 921');       // source photo gone, its files kept alive by the copy
            unlink($public . '922_md.jpg');                         // file lost
            $service = new VariantMaintenanceService($db);
            $service->repairAttachedVariantsOnce(0);
            check(paths($db, 923) === ['/media/923_md.jpg', '/media/923_sm.jpg'], 'own rows');
            check(is_file($public . '923_md.jpg'), 'own files');
            check(!is_file($public . '920_md.jpg') && is_file($private . '920_md.jpg'), 'protected source leaves public/');
            check(is_file($public . '924_md.jpg') && !is_file($public . '921_md.jpg'), 'orphan files removed');
            check(paths($db, 925) === ['/media/925_sm.jpg'] && glob(__DIR__ . '/storage/image-jobs/925*') !== [], 'lost file queued');
            check($service->repairAttachedVariants() === ['repaired' => 0, 'queued' => 0, 'failed' => 0, 'remaining' => 0], 'nothing left');
            check($settings->get('repair.attached_variants') === 'done', 'marked done');
            PHP);
    }

    public function testCompleteImagesAreNotReportedAsMissing(): void
    {
        $this->runInSandbox(<<<'PHP'
            photo($db, 930, 1);
            $missing = new ReflectionMethod(VariantMaintenanceService::class, 'hasMissingVariants');
            $service = new VariantMaintenanceService($db);
            check($missing->invoke($service, $settings) === false, 'complete');
            $generate = new ReflectionMethod(VariantMaintenanceService::class, 'generateMissingVariants');
            check($generate->invoke($service, $settings)['images_checked'] === 0, 'nothing to check');
            $pdo->exec("DELETE FROM image_variants WHERE image_id = 930 AND variant = 'md'");
            check($missing->invoke($service, $settings) === true, 'incomplete');
            check($generate->invoke($service, $settings)['variants_generated'] === 1, 'generated');
            PHP);
    }

    public function testAnUnwritableQueueDoesNotStopThePreviews(): void
    {
        $this->runInSandbox(<<<'PHP'
            $source = photo($db, 940, 1);
            $lost = static function (string $variant) use ($pdo, $public): void {
                $pdo->exec("DELETE FROM image_variants WHERE image_id = 940 AND variant = '{$variant}'");
                unlink($public . "940_{$variant}.jpg");
            };
            $lost('sm');
            // Directories in place of the next job files: root ignores permissions.
            $blocked = array_map(static fn (int $id): string => __DIR__ . "/storage/image-jobs/{$id}.job", range(941, 945));
            array_map(static fn (string $path): bool => mkdir($path, 0775, true), $blocked);
            $service = new ImageAttachmentService($db);

            $first = $service->attach($source, 3);
            check($first['complete'] === true, 'everything was generated');
            check(is_file($private . $first['id'] . '_sm.jpg'), 'preview');
            check(is_file($public . $first['id'] . '_blur.jpg'), 'blur');

            $lost('md');
            $second = $service->attach($source, 2);
            check($second['complete'] === false, 'a missing size is reported');
            check(paths($db, $second['id']) === ["/media/{$second['id']}_sm.jpg"], 'preview only');

            array_map('rmdir', $blocked);
            check($service->attach($source, 4)['complete'] === true, 'queued');
            PHP);
    }

    public function testARepairKeepsANewerFileAndARowItCannotQueue(): void
    {
        $this->runInSandbox(<<<'PHP'
            photo($db, 950, 1);
            $pdo->exec("INSERT INTO images(id, album_id, original_path, file_hash, width, height, mime) VALUES(951, 2, '/storage/originals/950.jpg', 'h951', 120, 90, 'image/jpeg')");
            $pdo->exec("INSERT INTO image_variants(image_id, variant, format, path, width, height, size_bytes) SELECT 951, variant, format, path, width, height, size_bytes FROM image_variants WHERE image_id = 950");
            $service = new VariantMaintenanceService($db);

            // While the first row is repaired, another process regenerates the second.
            file_put_contents($public . '951_sm.jpg', 'newer');
            $pdo->exec("CREATE TRIGGER regenerated AFTER UPDATE ON image_variants WHEN NEW.path = '/media/951_md.jpg' BEGIN
                UPDATE image_variants SET path = '/media/951_sm.jpg' WHERE image_id = 951 AND variant = 'sm'; END");
            $pdo->exec("UPDATE image_variants SET id = id + 1000 WHERE image_id = 951 AND variant = 'sm'");
            $stats = $service->repairAttachedVariants();
            check($stats['repaired'] === 1 && $stats['failed'] === 0, 'one row left to repair');
            check(file_get_contents($public . '951_sm.jpg') === 'newer', 'newer file kept');

            // The file is lost and the queue refuses the job: the row stays for the next run.
            $pdo->exec("DROP TRIGGER regenerated; UPDATE image_variants SET path = '/media/952_md.jpg' WHERE image_id = 951 AND variant = 'md'");
            mkdir(__DIR__ . '/storage/image-jobs/951.job', 0775, true); // root ignores permissions
            check($service->repairAttachedVariants()['failed'] === 1, 'failure reported');
            check(in_array('/media/952_md.jpg', paths($db, 951), true), 'row kept');
            rmdir(__DIR__ . '/storage/image-jobs/951.job');
            check($service->repairAttachedVariants()['queued'] === 1, 'queued by the retry');
            check(is_file(__DIR__ . '/storage/image-jobs/951.job'), 'job');
            PHP);
    }
}
