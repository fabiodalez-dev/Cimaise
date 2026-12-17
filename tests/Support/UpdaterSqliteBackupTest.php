<?php
declare(strict_types=1);

use App\Support\Database;
use App\Support\Updater;
use PHPUnit\Framework\TestCase;

final class UpdaterSqliteBackupTest extends TestCase
{
    public function testBackupPreservesBinaryTextAndStorageTypes(): void
    {
        $db = new Database(database: ':memory:', isSqlite: true);
        $db->pdo()->exec("CREATE TABLE backup_probe (binary BLOB, text TEXT, number INTEGER, empty TEXT, missing TEXT)");
        $db->pdo()->exec("INSERT INTO backup_probe VALUES (X'00FF27', CAST(X'61006227' AS TEXT), 42, '', NULL)");
        $db->pdo()->exec("CREATE TABLE backup_text (plain TEXT)");
        $db->pdo()->exec("INSERT INTO backup_text VALUES ('plain caffè ''quoted''')");
        $path = tempnam(sys_get_temp_dir(), 'cimaise_backup_');
        try {
            $method = new ReflectionMethod(Updater::class, 'backupSqliteDatabase');
            $result = $method->invoke(new Updater($db), $path);
            self::assertTrue($result['success']);
            $restored = new PDO('sqlite::memory:');
            $restored->exec(file_get_contents($path));
            $query = "SELECT hex(binary), typeof(binary), hex(text), typeof(text), number, typeof(number), empty, missing FROM backup_probe";
            self::assertSame($db->pdo()->query($query)->fetch(PDO::FETCH_NUM), $restored->query($query)->fetch(PDO::FETCH_NUM));
            // Ordinary text stays human-readable in the dump.
            self::assertStringContainsString("'plain caffè ''quoted'''", (string) file_get_contents($path));
            $query = "SELECT plain, typeof(plain) FROM backup_text";
            self::assertSame($db->pdo()->query($query)->fetch(PDO::FETCH_NUM), $restored->query($query)->fetch(PDO::FETCH_NUM));
        } finally {
            unlink($path);
        }
    }

    public function testRestoredDatabaseKeepsIndexesTriggersSearchAndCounters(): void
    {
        $db = new Database(database: ':memory:', isSqlite: true);
        $pdo = $db->pdo();
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        $pdo->exec('CREATE VIEW backup_view AS SELECT id, title FROM albums');
        $pdo->exec('CREATE TABLE "odd name" (v TEXT)');
        $pdo->exec("INSERT INTO \"odd name\" VALUES ('kept')");
        (new \App\Services\SearchIndexer($db))->ensureReady();
        $pdo->exec("INSERT INTO categories (id, name, slug) VALUES (9001, 'Cat', 'cat')");
        $pdo->exec("INSERT INTO albums (id, title, slug, category_id) VALUES (9001, 'Lighthouse', 'lighthouse', 9001), (9002, 'Gone', 'gone', 9001)");
        $pdo->exec('DELETE FROM albums WHERE id = 9002');

        $path = (string) tempnam(sys_get_temp_dir(), 'cimaise_backup_');
        try {
            (new ReflectionMethod(Updater::class, 'backupSqliteDatabase'))->invoke(new Updater($db), $path);
            $restored = new PDO('sqlite::memory:');
            $restored->exec((string) file_get_contents($path));
            $restored->exec((string) file_get_contents($path)); // over an existing database too
        } finally {
            unlink($path);
        }

        $objects = "SELECT type, name, sql FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name";
        $expected = $pdo->query($objects)->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame($expected, $restored->query($objects)->fetchAll(PDO::FETCH_ASSOC));
        $types = array_count_values(array_column($expected, 'type'));
        self::assertGreaterThan(50, $types['index']);
        self::assertGreaterThanOrEqual(2, $types['trigger']);

        foreach (array_column(array_filter($expected, static fn ($o) => $o['type'] === 'table' && !str_contains($o['name'], '_fts')), 'name') as $table) {
            $count = 'SELECT COUNT(*) FROM "' . $table . '"';
            self::assertSame($pdo->query($count)->fetchColumn(), $restored->query($count)->fetchColumn(), $table);
        }
        self::assertSame(9002, (int) $restored->query("SELECT seq FROM sqlite_sequence WHERE name = 'albums'")->fetchColumn(), 'ids are not reused');
        self::assertSame([], $restored->query('PRAGMA foreign_key_check')->fetchAll());
        self::assertSame('ok', $restored->query('PRAGMA integrity_check')->fetchColumn());
        if ($pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'albums_fts'")->fetchColumn() !== false) {
            self::assertSame(9001, (int) $restored->query("SELECT rowid FROM albums_fts WHERE albums_fts MATCH 'lighthouse'")->fetchColumn());
        }
        $restored->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->expectException(PDOException::class);
        $restored->exec("INSERT INTO albums (title, slug, category_id) VALUES ('Copy', 'lighthouse', 9001)");
    }
}
