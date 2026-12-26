<?php

declare(strict_types=1);

use App\Support\Database;
use App\Support\Updater;
use PHPUnit\Framework\TestCase;

final class UpdaterLegacySchemaTest extends TestCase
{
    public function testLegacyTablesAreCreatedOnceAndExistingValuesAreRetained(): void
    {
        $db = new Database(database: ':memory:', isSqlite: true);
        $db->pdo()->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $updater = new Updater($db);
        $result = $updater->runMigrations('1.0.2', '1.1.0');
        self::assertTrue($result['success'], (string) $result['error']);
        self::assertSame(['migrate_1.1.0_sqlite.sql'], $result['executed']);
        $db->pdo()->exec("INSERT INTO update_logs(from_version, to_version) VALUES ('1.0.2', '1.1.0')");
        $db->pdo()->exec("UPDATE social_networks SET name = 'Custom' WHERE slug = 'youtube'");
        $again = $updater->runMigrations('1.0.2', '1.1.0');
        self::assertTrue($again['success']);
        self::assertSame([], $again['executed']);
        self::assertSame('Custom', $db->query("SELECT name FROM social_networks WHERE slug = 'youtube'")->fetchColumn());
        self::assertSame(1, (int) $db->query('SELECT COUNT(*) FROM update_logs')->fetchColumn());
    }

    public function testPhpRequirementAgreesWithComposerAndReleaseMetadata(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode(file_get_contents($root . '/composer.json'), true);
        $release = json_decode(file_get_contents($root . '/version.json'), true);
        $updater = new Updater(new Database(database: ':memory:', isSqlite: true));
        $php = array_column($updater->checkRequirements()['requirements'], null, 'name')['PHP'];
        $minimum = rtrim($php['required'], '+');
        self::assertSame('^' . $minimum, $composer['require']['php']);
        self::assertSame($minimum . '.0', $release['php_minimum']);
    }

    public function testHandCopiedOldSchemasAreNotTakenForCurrent(): void
    {
        $db = new Database(database: ':memory:', isSqlite: true);
        $db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        $schema = new App\Support\MigrationSchema($db);
        self::assertSame('1.5.4', $schema->startVersion('1.5.4'));
        foreach (['collection_images' => null, 'collections' => '1.3.0', 'social_networks' => '1.0.2'] as $table => $start) {
            $db->pdo()->exec("DROP TABLE $table");
            if ($start !== null) {
                self::assertSame($start, $schema->startVersion('1.5.4'));
            }
        }
        $result = (new Updater($db))->runMigrations('1.0.2', '1.5.4');
        self::assertTrue($result['success'], (string) $result['error']);
        $schema->assertCurrent('1.5.4');
    }
}
