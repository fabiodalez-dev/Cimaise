<?php

declare(strict_types=1);

use App\Services\PageCacheService;
use App\Services\SettingsService;
use App\Support\Database;
use App\Support\PluginManager;
use App\Support\PluginPackage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/TempQueryCache.php';
require_once __DIR__ . '/../Support/TestFilesystem.php';

final class PluginManagerTest extends TestCase
{
    private string $dir;
    private Closure $restoreCache;
    private Database $db;
    private PluginManager $manager;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cimaise_plugins_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/plugins', 0777, true);
        $this->restoreCache = TempQueryCache::install();
        (new ReflectionProperty(PluginManager::class, 'instance'))->setValue(null, null);
        $this->db = new Database(database: $this->dir . '/db.sqlite', isSqlite: true);
        $this->db->pdo()->exec('CREATE TABLE settings (`key` TEXT PRIMARY KEY, value TEXT, type TEXT, updated_at TEXT)');
        $this->db->pdo()->exec('CREATE TABLE probe_data (id INTEGER)');
        $this->manager = PluginManager::getInstance();
        $this->manager->setDatabase($this->db);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(PluginManager::class, 'instance'))->setValue(null, null);
        ($this->restoreCache)();
        TestFilesystem::remove($this->dir);
    }

    private function plugin(string $dir, string $version, array $files = []): string
    {
        $path = $this->dir . '/' . $dir;
        $files['plugin.php'] ??= "<?php\n/**\n * Plugin Name: Probe\n * Version: {$version}\n */\n";
        foreach ($files as $name => $content) {
            @mkdir(dirname($path . '/' . $name), 0777, true);
            file_put_contents($path . '/' . $name, $content);
        }
        return $path;
    }

    public function testFiltersAcceptArgumentsThatCannotBeSerialized(): void
    {
        $calls = 0;
        $this->manager->addFilter('probe', static function (string $value, mixed $context) use (&$calls): string {
            $calls++;
            return $value . '!';
        });

        self::assertSame('a!', $this->manager->applyFilter('probe', 'a', static fn () => 1));
        self::assertSame('a!', $this->manager->applyFilter('probe', 'a', $this->db->pdo()));
        self::assertSame(2, $calls);
        // Plain arguments still use the cache.
        $this->manager->applyFilter('probe', 'a', 1);
        $this->manager->applyFilter('probe', 'a', 1);
        self::assertSame(3, $calls);
    }

    public function testFilterAddedLaterIsNotHiddenByTheCache(): void
    {
        $this->manager->addFilter('probe', static fn (int $n): int => $n + 1);
        self::assertSame(2, $this->manager->applyFilter('probe', 1));
        $this->manager->addFilter('probe', static fn (int $n): int => $n * 10);
        self::assertSame(20, $this->manager->applyFilter('probe', 1));
    }

    public function testUninstallRunsTheReturnedCallableAndDeactivateDoesNot(): void
    {
        $this->plugin('plugins/probe', '1.0.0', [
            'uninstall.php' => "<?php\nreturn function (\\App\\Support\\Database \$db): array {\n \$db->pdo()->exec('DELETE FROM probe_data');\n return ['success' => true];\n};\n",
        ]);
        $plugins = $this->dir . '/plugins';
        $this->db->pdo()->exec('INSERT INTO probe_data VALUES (1)');

        self::assertTrue($this->manager->installPlugin('probe', $plugins)['success']);
        self::assertTrue($this->manager->deactivatePlugin('probe', $plugins)['success']);
        self::assertSame(1, $this->rows());
        self::assertTrue($this->manager->uninstallPlugin('probe', $plugins)['success']);
        self::assertSame(0, $this->rows());

        // Again in the same process: the hook must not run only once.
        $this->db->pdo()->exec('INSERT INTO probe_data VALUES (2)');
        $this->manager->installPlugin('probe', $plugins);
        $this->manager->uninstallPlugin('probe', $plugins);
        self::assertSame(0, $this->rows());
    }

    public function testFailedUninstallKeepsThePluginInstalled(): void
    {
        $this->plugin('plugins/probe', '1.0.0', [
            'uninstall.php' => "<?php\nreturn fn (\$db) => ['success' => false, 'message' => 'locked'];\n",
        ]);
        $this->manager->installPlugin('probe', $this->dir . '/plugins');
        self::assertSame(['success' => false, 'message' => 'locked'], $this->manager->uninstallPlugin('probe', $this->dir . '/plugins'));
        self::assertTrue($this->manager->getPluginStatus('probe')['is_installed']);
    }

    public function testUpdateReplacesFilesAndKeepsUploadsAndState(): void
    {
        $plugins = $this->dir . '/plugins';
        $this->plugin('plugins/probe', '1.0.0', ['old.php' => '<?php', 'uploads/mine/a.css' => 'mine', 'uploads/bundled.css' => 'v1']);
        $this->manager->installPlugin('probe', $plugins);
        $this->manager->deactivatePlugin('probe', $plugins);

        $same = $this->plugin('package-same', '1.0.0');
        self::assertSame('not_newer', $this->manager->updatePlugin('probe', $same, $plugins)['reason']);
        self::assertFileExists($plugins . '/probe/old.php');

        $package = $this->plugin('package', '1.1.0', ['new.php' => '<?php', 'uploads/bundled.css' => 'v2', 'uploads/added.css' => 'v2', 'uploads/mine/a.css/x' => 'v2']);
        $result = $this->manager->updatePlugin('probe', $package, $plugins);
        self::assertSame([true, '1.0.0', '1.1.0'], [$result['success'], $result['from'], $result['to']]);

        self::assertFileDoesNotExist($plugins . '/probe/old.php');
        self::assertFileExists($plugins . '/probe/new.php');
        self::assertSame('mine', file_get_contents($plugins . '/probe/uploads/mine/a.css'));
        self::assertSame('v1', file_get_contents($plugins . '/probe/uploads/bundled.css'), 'the file of the site wins');
        self::assertSame('v2', file_get_contents($plugins . '/probe/uploads/added.css'));
        $status = $this->manager->getPluginStatus('probe');
        self::assertSame(['1.1.0', false, true], [$status['version'], $status['is_active'], $status['is_installed']]);
        self::assertSame(['.', '..', 'probe'], scandir($plugins), 'no staging directory left');
    }

    public function testUpdateThatCannotBeRecordedRestoresThePreviousVersion(): void
    {
        $plugins = $this->dir . '/plugins';
        $this->plugin('plugins/probe', '1.0.0', ['old.php' => '<?php', 'uploads/a.css' => 'mine']);
        $this->manager->installPlugin('probe', $plugins);
        $package = $this->plugin('package', '1.1.0', ['new.php' => '<?php']);

        $this->db->pdo()->exec("CREATE TRIGGER refuse BEFORE UPDATE ON plugin_status BEGIN SELECT RAISE(ABORT, 'refused'); END");
        self::assertFalse($this->manager->updatePlugin('probe', $package, $plugins)['success']);
        self::assertFileExists($plugins . '/probe/old.php');
        self::assertFileDoesNotExist($plugins . '/probe/new.php');
        self::assertSame('mine', file_get_contents($plugins . '/probe/uploads/a.css'));
        self::assertSame(['.', '..', 'probe'], scandir($plugins));

        // The same package can be uploaded again.
        $this->db->pdo()->exec('DROP TRIGGER refuse');
        self::assertTrue($this->manager->updatePlugin('probe', $package, $plugins)['success']);
        self::assertFileExists($plugins . '/probe/new.php');
        self::assertSame('1.1.0', $this->manager->getPluginStatus('probe')['version']);
    }

    public function testFilesAreNotTouchedWhileAnotherRequestHoldsThePlugin(): void
    {
        $plugins = $this->dir . '/plugins';
        $this->plugin('plugins/probe', '1.0.0');
        $this->manager->installPlugin('probe', $plugins);
        $package = $this->plugin('package', '1.1.0');
        $wait = PluginPackage::$lockWaitSeconds;
        PluginPackage::$lockWaitSeconds = 0.0;
        $lock = PluginPackage::lock($plugins, 'probe');
        try {
            foreach (['updatePlugin', 'deployPackage'] as $method) {
                self::assertFalse($this->manager->{$method}('probe', $package, $plugins)['success'], $method);
            }
            self::assertFalse($this->manager->uninstallPlugin('probe', $plugins)['success']);
            self::assertStringContainsString('1.0.0', (string) file_get_contents($plugins . '/probe/plugin.php'));
            self::assertTrue($this->manager->deployPackage('other', $package, $plugins)['success'], 'one lock per plugin');
        } finally {
            fclose($lock);
            PluginPackage::$lockWaitSeconds = $wait;
        }
        // Released by every outcome above, and the version is read under it.
        self::assertTrue($this->manager->deployPackage('probe', $package, $plugins)['success']);
        self::assertSame('not_newer', $this->manager->deployPackage('probe', $package, $plugins)['reason']);
    }

    public function testUpdateClearsTheCachedPages(): void
    {
        $plugins = $this->dir . '/plugins';
        $this->plugin('plugins/probe', '1.0.0');
        $this->manager->installPlugin('probe', $plugins);
        preg_match('/CREATE TABLE IF NOT EXISTS [`"]?page_cache\b.*?;/s', (string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'), $table);
        $this->db->pdo()->exec($table[0]);
        $cache = new PageCacheService(new SettingsService($this->db), $this->db);
        $cache->set('home', ['footer' => 'old']);
        self::assertNotNull($cache->get('home'));
        $compiled = $this->dir . '/storage/cache/twig/release/ab';
        mkdir($compiled, 0777, true);
        file_put_contents($compiled . '/compiled.php', '<?php // old template');

        $this->manager->updatePlugin('probe', $this->plugin('package', '1.1.0'), $plugins);
        self::assertNull((new PageCacheService(new SettingsService($this->db), $this->db))->get('home'));
        self::assertFileDoesNotExist($compiled . '/compiled.php');
    }

    private function rows(): int
    {
        return (int) $this->db->pdo()->query('SELECT COUNT(*) FROM probe_data')->fetchColumn();
    }
}
