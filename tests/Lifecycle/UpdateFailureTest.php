<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/**
 * What an update leaves behind when it cannot finish, and how the next attempt
 * recovers. The package is a small hand-made tree passed to installUpdate().
 */
final class UpdateFailureTest extends TestCase
{
    private const STATIC_FILES = ['assets/js/upload.js', 'uploads/galleries/mine/photo.jpg', 'uploads/galleries/mine/styles.css'];

    private AppSandbox $site;
    private string $package;

    protected function setUp(): void
    {
        $this->site = AppSandbox::create();
        $database = $this->site->database();
        $database->exec((string) file_get_contents($this->site->root . '/database/schema.sqlite.sql'));
        $database = null;
        $this->setVersion('1.5.0');
        TestFilesystem::remove($this->site->root . '/database/migrations');
        mkdir($this->site->root . '/database/migrations');

        $this->package = $this->site->root . '/storage/tmp/package';
        $this->put('version.json', '{"version": "1.6.0"}');
        $this->put('app/Support/Str.php', '<?php // replaced');
        $this->put('app/New/Added.php', '<?php // added');
        $this->put('plugins/demo-mode/plugin.php', '<?php // replaced plugin');
        $this->put('public/sw.js', '// replaced worker');
        $this->put('public/installer.php', '<?php // replaced installer');
        $this->put('public/index.php', '<?php // replaced index');
        $this->put('resources/new/file.txt', 'new');
        $this->put('database/migrations/migrate_1.6.0_sqlite.sql', "CREATE TABLE probe_160 (id INTEGER PRIMARY KEY, v TEXT);\nINSERT INTO probe_160 VALUES (1, 'x');\n");
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->site->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
            if ($item->isDir() && !$item->isLink()) {
                chmod($item->getPathname(), 0755);
            }
        }
        $this->site->destroy();
    }

    private function put(string $path, string $content): void
    {
        $file = $this->package . '/' . $path;
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, $content);
    }

    private function setVersion(string $version): void
    {
        file_put_contents($this->site->root . '/version.json', json_encode(['version' => $version]));
    }

    private function version(): string
    {
        return json_decode((string) file_get_contents($this->site->root . '/version.json'), true)['version'];
    }

    /** @return array{success: bool, error: string|null} */
    private function update(string $before = ''): array
    {
        [$exit, $output] = $this->site->php(<<<PHP
\$db = new App\Support\Database(database: __DIR__ . '/database/database.sqlite', isSqlite: true);
\$updater = new App\Support\Updater(\$db, dockerDeployment: false);
{$before}
echo "\\nRESULT:" . json_encode(\$updater->installUpdate(__DIR__ . '/storage/tmp/package', '1.6.0'));
PHP);
        self::assertSame(0, $exit, $output);
        self::assertSame(1, preg_match('/RESULT:(\{.*\})\s*$/', $output, $match), $output);
        return json_decode($match[1], true);
    }

    /** @return array<string, string> Every file an update could touch. */
    private function snapshot(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->site->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
            $path = substr($item->getPathname(), strlen($this->site->root) + 1);
            if (preg_match('#^(storage/(?!translations)|database/database\.sqlite|vendor|\.sandbox)#', $path)) {
                continue;
            }
            $files[$path] = $item->isLink() ? 'link:' . readlink($item->getPathname()) : ($item->isDir() ? 'dir' : (string) @md5_file($item->getPathname()));
        }
        ksort($files);
        return $files;
    }

    /** @return list<string> */
    private function migrations(): array
    {
        return $this->site->database()->query('SELECT version FROM migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testASuccessfulUpdateInstallsEverything(): void
    {
        $result = $this->update();
        self::assertTrue($result['success'], (string) $result['error']);
        self::assertSame('1.6.0', $this->version());
        self::assertSame(['1.6.0'], $this->migrations());
        self::assertStringEqualsFile($this->site->root . '/plugins/demo-mode/plugin.php', '<?php // replaced plugin');
        self::assertFileExists($this->site->root . '/resources/new/file.txt');
        self::assertSame([], glob($this->site->root . '/storage/tmp/cimaise_app_backup_*'));
        self::assertFileDoesNotExist($this->site->root . '/version.json.new');
    }

    public function testAMissingMigrationCannotBeMaskedByAnOldLocalCopy(): void
    {
        $this->site->database()->exec('ALTER TABLE analytics_pageviews DROP COLUMN view_id');
        $this->copyAnalyticsMigration();
        $result = $this->update();
        self::assertFalse($result['success']);
        self::assertStringContainsString('migrate_1.5.2_sqlite.sql', $result['error']);
        self::assertFalse($this->hasTable('probe_160'));
        self::assertSame([], $this->migrations());
        self::assertSame('1.5.0', $this->version());
    }

    public function testAnEmptyMigrationDoesNotAdvanceTheVersion(): void
    {
        $this->put('database/migrations/migrate_1.6.0_sqlite.sql', '');
        self::assertFalse($this->update()['success']);
        self::assertSame('1.5.0', $this->version());
        self::assertSame([], $this->migrations());
    }

    public function testAFailedMigrationPutsEveryFileBack(): void
    {
        $this->put('database/migrations/migrate_1.6.0_sqlite.sql', "CREATE TABLE probe_160 (id INTEGER PRIMARY KEY);\nINSERT INTO nowhere VALUES (1);\n");
        $outside = $this->site->root . '/storage/tmp/outside';
        mkdir($outside);
        file_put_contents($outside . '/keep.txt', 'keep');
        symlink($outside, $this->site->root . '/app/linked');
        $before = $this->snapshot();

        $result = $this->update();
        self::assertFalse($result['success']);
        self::assertSame($before, $this->snapshot());
        self::assertStringEqualsFile($outside . '/keep.txt', 'keep');
        self::assertSame('1.5.0', $this->version());
        // The migration is atomic on SQLite: nothing of it stays.
        self::assertSame([], $this->migrations());
        self::assertFalse($this->site->database()->query("SELECT 1 FROM sqlite_master WHERE name = 'probe_160'")->fetchColumn());

        $this->put('database/migrations/migrate_1.6.0_sqlite.sql', 'CREATE TABLE probe_160 (id INTEGER PRIMARY KEY);');
        self::assertTrue($this->update()['success']);
        self::assertSame(['1.6.0'], $this->migrations());
    }

    public function testAnErrorThatIsNotAnExceptionAlsoRollsBack(): void
    {
        $before = $this->snapshot();
        // A TypeError out of the database layer, in the middle of the migration.
        $result = $this->update('$db->pdo()->sqliteCreateFunction("explode_now", function () { throw new TypeError("not an Exception"); });'
            . 'file_put_contents(__DIR__ . "/storage/tmp/package/database/migrations/migrate_1.6.0_sqlite.sql", "UPDATE settings SET value = explode_now();");'
            . '$db->pdo()->exec("INSERT INTO settings (key, value) VALUES (\'probe\', \'1\')");');
        self::assertFalse($result['success']);
        self::assertStringContainsString('not an Exception', (string) $result['error']);
        self::assertSame($before, $this->snapshot());
    }

    public function testAnUnreadableFileStopsTheUpdateBeforeItStarts(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads everything');
        }
        $file = $this->site->root . '/app/Support/Hooks.php';
        $content = file_get_contents($file);
        chmod($file, 0000);
        $before = $this->snapshot();
        $result = $this->update();
        self::assertFalse($result['success']);
        self::assertStringContainsString('Hooks.php', (string) $result['error']);
        self::assertSame($before, $this->snapshot());
        chmod($file, 0644);
        self::assertSame($content, file_get_contents($file));
        self::assertSame([], glob($this->site->root . '/storage/tmp/cimaise_app_backup_*'));
    }

    public function testWhenARollbackCannotFinishTheSavedFilesAreKept(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes everywhere');
        }
        $plugin = (string) file_get_contents($this->site->root . '/plugins/demo-mode/plugin.php');
        // The migration step fails after making a replaced file read-only.
        $result = $this->update('$db->pdo()->sqliteCreateFunction("lock_plugin", function () { chmod(__DIR__ . "/plugins/demo-mode/plugin.php", 0444); throw new RuntimeException("stop"); });'
            . 'file_put_contents(__DIR__ . "/storage/tmp/package/database/migrations/migrate_1.6.0_sqlite.sql", "UPDATE settings SET value = lock_plugin();");'
            . '$db->pdo()->exec("INSERT INTO settings (key, value) VALUES (\'probe\', \'1\')");');
        self::assertFalse($result['success']);
        $kept = glob($this->site->root . '/storage/backups/app_files_*');
        self::assertCount(1, $kept);
        self::assertStringContainsString($kept[0], (string) $result['error']);
        self::assertSame($plugin, file_get_contents($kept[0] . '/plugins/demo-mode/plugin.php'));
        // One failure does not stop the rest.
        self::assertStringNotContainsString('replaced', (string) file_get_contents($this->site->root . '/public/sw.js'));
        self::assertSame('1.5.0', $this->version());
    }

    public function testTheSavedFilesSurviveTheCleanupEvenWhereTheyWereMade(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes everywhere');
        }
        $backups = $this->site->root . '/storage/backups';
        @mkdir($backups);
        chmod($backups, 0555);
        $result = $this->update('$db->pdo()->sqliteCreateFunction("lock_plugin", function () { chmod(__DIR__ . "/plugins/demo-mode/plugin.php", 0444); throw new RuntimeException("stop"); });'
            . 'file_put_contents(__DIR__ . "/storage/tmp/package/database/migrations/migrate_1.6.0_sqlite.sql", "UPDATE settings SET value = lock_plugin();");'
            . '$db->pdo()->exec("INSERT INTO settings (key, value) VALUES (\'probe\', \'1\')");');
        self::assertFalse($result['success']);
        $kept = glob($this->site->root . '/storage/tmp/app_files_*');
        self::assertCount(1, $kept);
        self::assertStringContainsString($kept[0], (string) $result['error']);

        touch($kept[0], time() - 7200);
        $this->repair(); // creates another Updater, which empties storage/tmp
        self::assertFileExists($kept[0] . '/plugins/demo-mode/plugin.php');
    }

    /** What releases up to 1.5.1 left under the web root, plus a published upload. */
    private function leaveLegacyPluginCopy(): string
    {
        $public = $this->site->root . '/public/plugins';
        TestFilesystem::remove($public);
        foreach (['plugin.php', 'Services/Old.php', 'uploads/galleries/mine/template.twig', 'uploads/galleries/mine/metadata.json',
            'uploads/galleries/mine/styles.css', 'uploads/galleries/mine/photo.jpg', 'assets/js/upload.js'] as $file) {
            @mkdir(dirname($public . '/custom-templates-pro/' . $file), 0755, true);
            file_put_contents($public . '/custom-templates-pro/' . $file, 'legacy');
        }
        symlink('../../plugins/demo-mode', $public . '/demo-mode');
        return $public;
    }

    /** @return list<string> */
    private function publicPluginFiles(): array
    {
        $copy = $this->site->root . '/public/plugins/custom-templates-pro';
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($copy, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = substr($file->getPathname(), strlen($copy) + 1);
        }
        sort($files);
        return $files;
    }

    public function testOldPluginCodeLeavesTheWebRoot(): void
    {
        $public = $this->leaveLegacyPluginCopy();
        $result = $this->update();
        self::assertTrue($result['success'], (string) $result['error']);
        self::assertSame(self::STATIC_FILES, $this->publicPluginFiles());
        self::assertTrue(is_link($public . '/demo-mode'));
        self::assertFileExists($this->site->root . '/plugins/demo-mode/plugin.php');
    }

    /**
     * The release that brings the cleanup is installed by the code of the
     * previous one, so the first request afterwards has to do it.
     */
    public function testOldPluginCodeIsAlsoRemovedAfterAnUpdateByAnEarlierRelease(): void
    {
        if (\App\Support\DockerEnvironment::detected()) {
            self::markTestSkipped('containers migrate at start');
        }
        $public = $this->leaveLegacyPluginCopy();
        self::assertSame('fingerprint', $this->repair());
        self::assertSame(self::STATIC_FILES, $this->publicPluginFiles());
        self::assertTrue(is_link($public . '/demo-mode'));
        self::assertFileExists($this->site->root . '/plugins/demo-mode/plugin.php');
    }

    public function testAnUpdateThatCannotRemoveOldPluginCodeIsNotDeclaredComplete(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes everywhere');
        }
        $public = $this->leaveLegacyPluginCopy();
        $before = $this->snapshot();
        chmod($public . '/custom-templates-pro/Services', 0555);
        $result = $this->update();
        self::assertFalse($result['success']);
        self::assertStringContainsString('public/plugins/custom-templates-pro/Services/Old.php', (string) $result['error']);
        self::assertSame($before, $this->snapshot());
        if (!\App\Support\DockerEnvironment::detected()) {
            self::assertSame('', $this->repair());
        }
    }

    /** An interrupted update left the new version.json without its migrations. */
    private function simulateInterruptedUpdate(): void
    {
        $this->setVersion('1.6.0');
        copy($this->package . '/database/migrations/migrate_1.6.0_sqlite.sql', $this->site->root . '/database/migrations/migrate_1.6.0_sqlite.sql');
        file_put_contents($this->site->root . '/database/migrations/migrate_1.4.0_sqlite.sql', 'CREATE TABLE probe_140 (id INTEGER);');
        $db = $this->site->database();
        $db->exec("INSERT INTO update_logs (from_version, to_version, status) VALUES ('1.5.0', '1.6.0', 'started')");
        $db->exec("INSERT INTO update_logs (from_version, to_version, status) VALUES ('1.0.0', 'backup', 'failed')");
        $db->exec("INSERT INTO update_logs (from_version, to_version, status) VALUES ('1.2.0', '1.3.0', 'completed')");
    }

    private function hasTable(string $name): bool
    {
        return $this->site->database()->query("SELECT 1 FROM sqlite_master WHERE name = '{$name}'")->fetchColumn() !== false;
    }

    public function testTheNextUpdateRunsASkippedMigrationOnly(): void
    {
        $this->simulateInterruptedUpdate();
        self::assertTrue($this->update()['success']);
        self::assertTrue($this->hasTable('probe_160'));
        self::assertFalse($this->hasTable('probe_140'), 'older migrations are not replayed');
        self::assertSame(['1.6.0'], $this->migrations());
    }

    public function testABusyDatabaseLeavesForeignKeysOn(): void
    {
        $this->put('database/migrations/migrate_1.6.0_sqlite.sql', "PRAGMA foreign_keys=OFF;\nCREATE TABLE probe_160 (id INTEGER);\nPRAGMA foreign_keys=ON;\n");
        copy($this->package . '/database/migrations/migrate_1.6.0_sqlite.sql', $this->site->root . '/database/migrations/migrate_1.6.0_sqlite.sql');
        [$exit, $output] = $this->site->php(<<<'PHP'
$db = new App\Support\Database(database: __DIR__ . '/database/database.sqlite', isSqlite: true);
$db->pdo()->exec('PRAGMA busy_timeout = 50');
$other = new PDO('sqlite:' . __DIR__ . '/database/database.sqlite');
$other->exec('BEGIN IMMEDIATE');
$result = (new App\Support\Updater($db, dockerDeployment: false))->runMigrations('1.5.0', '1.6.0');
echo "\nRESULT:" . json_encode([$result['success'], (int) $db->pdo()->query('PRAGMA foreign_keys')->fetchColumn()]);
PHP);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('RESULT:[false,1]', $output);
    }

    public function testAnUnreadableUpdateLogIsNotAnEmptyOne(): void
    {
        if (\App\Support\DockerEnvironment::detected()) {
            self::markTestSkipped('containers migrate at start');
        }
        $this->simulateInterruptedUpdate();
        $db = $this->site->database();
        $db->exec('ALTER TABLE update_logs RENAME TO kept_logs');
        $db->exec('CREATE VIEW update_logs AS SELECT connection_lost() AS from_version, 1 AS to_version, 1 AS status');
        self::assertSame('', $this->repair());
        self::assertFileExists($this->site->root . '/storage/tmp/.migrations-checked.failed');

        $db->exec('DROP VIEW update_logs');
        unlink($this->site->root . '/storage/tmp/.migrations-checked.failed');
        self::assertSame('fingerprint', $this->repair(), 'without the table nothing was ever logged');
        self::assertFalse($this->hasTable('probe_160'));

        unlink($this->site->root . '/storage/tmp/.migrations-checked');
        $db->exec('ALTER TABLE kept_logs RENAME TO update_logs');
        self::assertSame('fingerprint', $this->repair());
        self::assertTrue($this->hasTable('probe_160'));
    }

    private function repair(): string
    {
        [$exit, $output] = $this->site->php(<<<'PHP'
putenv('CIMAISE_DOCKER');
$db = new App\Support\Database(database: __DIR__ . '/database/database.sqlite', isSqlite: true);
App\Support\Updater::repairMissedMigrations($db, __DIR__, __DIR__ . '/storage/tmp/.migrations-checked', 'fingerprint');
PHP);
        self::assertSame(0, $exit, $output);
        return (string) @file_get_contents($this->site->root . '/storage/tmp/.migrations-checked');
    }

    public function testAnAffectedSiteRepairsItself(): void
    {
        if (\App\Support\DockerEnvironment::detected()) {
            self::markTestSkipped('containers migrate at start');
        }
        $this->simulateInterruptedUpdate();
        self::assertSame('fingerprint', $this->repair());
        self::assertTrue($this->hasTable('probe_160'));
        self::assertFalse($this->hasTable('probe_140'));
    }

    private function copyAnalyticsMigration(): void
    {
        $path = '/database/migrations/migrate_1.5.2_sqlite.sql';
        copy(dirname(__DIR__, 2) . $path, $this->site->root . $path);
    }

    public function testMissingSchemaIsRepairedWithoutAnyUpdateLogs(): void
    {
        $this->setVersion('1.5.2');
        $db = $this->site->database();
        $db->exec('ALTER TABLE analytics_pageviews DROP COLUMN view_id');
        $this->copyAnalyticsMigration();
        self::assertSame('fingerprint', $this->repair());
        self::assertContains('view_id', array_column($db->query('PRAGMA table_info(analytics_pageviews)')->fetchAll(PDO::FETCH_ASSOC), 'name'));
        self::assertSame(['1.5.2'], $this->migrations());
        self::assertSame('fingerprint', $this->repair());
        self::assertSame(['1.5.2'], $this->migrations());
    }

    public function testARecordedMigrationCannotHideAnIncompleteSchema(): void
    {
        $this->setVersion('1.5.2');
        $this->copyAnalyticsMigration();
        $db = $this->site->database();
        $db->exec('ALTER TABLE analytics_pageviews DROP COLUMN view_id');
        $db->exec("INSERT INTO migrations (version,filename,batch) VALUES ('1.5.2','migrate_1.5.2_sqlite.sql',1)");
        self::assertSame('', $this->repair());
        self::assertFileExists($this->site->root . '/storage/tmp/.migrations-checked.failed');
    }

    public function testManualUpgradeUsesTheLastVerifiedVersionForPendingChanges(): void
    {
        $this->setVersion('1.5.2');
        [$exit, $output] = $this->site->php(<<<'PHP'
$db = new App\Support\Database(database: __DIR__ . '/database/database.sqlite', isSqlite: true);
file_put_contents(__DIR__ . '/storage/tmp/.migrations-checked', App\Support\Updater::migrationFingerprint($db, __DIR__));
PHP);
        self::assertSame(0, $exit, $output);
        $this->simulateInterruptedUpdate();
        $this->site->database()->exec('DELETE FROM update_logs');
        self::assertSame('fingerprint', $this->repair());
        self::assertTrue($this->hasTable('probe_160'));
        self::assertFalse($this->hasTable('probe_140'));
        self::assertSame(['1.6.0'], $this->migrations());
    }

    public function testAFreshSiteWithoutHistoryRunsNothing(): void
    {
        if (\App\Support\DockerEnvironment::detected()) {
            self::markTestSkipped('containers migrate at start');
        }
        $this->simulateInterruptedUpdate();
        $this->site->database()->exec('DELETE FROM update_logs');
        self::assertSame('fingerprint', $this->repair());
        self::assertFalse($this->hasTable('probe_160'));
        self::assertSame([], $this->migrations());
    }

    public function testAFailingRepairIsRetriedLaterAndARunningUpdateIsLeftAlone(): void
    {
        if (\App\Support\DockerEnvironment::detected()) {
            self::markTestSkipped('containers migrate at start');
        }
        $this->simulateInterruptedUpdate();
        $migration = $this->site->root . '/database/migrations/migrate_1.6.0_sqlite.sql';
        $good = (string) file_get_contents($migration);

        $lock = fopen($this->site->root . '/storage/cache/update.lock', 'c');
        self::assertTrue(flock($lock, LOCK_EX));
        self::assertSame('', $this->repair());
        self::assertFalse($this->hasTable('probe_160'));
        fclose($lock);

        file_put_contents($migration, $good . 'INSERT INTO nowhere VALUES (1);');
        self::assertSame('', $this->repair());
        self::assertFalse($this->hasTable('probe_160'));
        file_put_contents($migration, $good);
        self::assertSame('', $this->repair(), 'not retried at once');
        touch($this->site->root . '/storage/tmp/.migrations-checked.failed', time() - 3600);
        self::assertSame('fingerprint', $this->repair());
        self::assertTrue($this->hasTable('probe_160'));
    }
}
