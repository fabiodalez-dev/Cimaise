<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/**
 * App\Installer\Installer, as driven by `bin/console install`.
 *
 * The MySQL/MariaDB cases need a server where a throwaway database may be
 * created: CIMAISE_TEST_MYSQL=host:port:user:password, and optionally
 * CIMAISE_TEST_MYSQL_DATABASE for its name.
 */
final class CliInstallerTest extends TestCase
{
    private AppSandbox $site;
    private ?PDO $server = null;
    private string $database = '';

    protected function setUp(): void
    {
        $this->site = AppSandbox::create();
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->exec("DROP DATABASE IF EXISTS `{$this->database}`");
        }
        $this->site->destroy();
    }

    /**
     * @param array<string, string> $data
     * @return array{ok: bool, error: string}
     */
    private function install(array $data, bool $checkInstalledFirst = false, bool $reinstall = true): array
    {
        $data += ['admin_name' => 'Cli Tester', 'admin_email' => 'cli@install.test', 'admin_password' => 'Cli-Test-123!',
            'site_title' => 'Cli Site', 'site_description' => '', 'site_copyright' => '', 'site_email' => '', 'app_url' => 'http://localhost'];
        [$exit, $output] = $this->site->php(
            '$installer = new App\Installer\Installer(__DIR__);'
            . ($checkInstalledFirst ? '$installer->isInstalled();' : '')
            . 'try { $installer->install(' . var_export($data, true) . ', ' . var_export($reinstall, true) . '); $r = ["ok" => true, "error" => ""]; }'
            . ' catch (Throwable $e) { $r = ["ok" => false, "error" => $e->getMessage()]; } echo "\nRESULT:" . json_encode($r);'
        );
        self::assertSame(0, $exit, $output);
        self::assertSame(1, preg_match('/RESULT:(\{.*\})\s*$/', $output, $match), $output);
        return json_decode($match[1], true);
    }

    private function breakSchema(string $engine): void
    {
        file_put_contents($this->site->root . "/database/schema.{$engine}.sql", "\nINSERT INTO no_such_table VALUES (1);\n", FILE_APPEND);
    }

    public function testInstallsAtTheChosenSqlitePath(): void
    {
        $path = $this->site->root . '/database/custom.sqlite';
        $result = $this->install(['db_connection' => 'sqlite', 'db_database' => $path]);
        self::assertTrue($result['ok'], $result['error']);
        self::assertFileExists($path);
        self::assertFileDoesNotExist($this->site->root . '/database/database.sqlite');
        self::assertStringContainsString('custom.sqlite', (string) file_get_contents($this->site->root . '/.env'));
        self::assertSame(1, (int) (new PDO('sqlite:' . $path))->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->site->startServer();
        self::assertSame(200, $this->site->request('/')['status']);
    }

    public function testNeverOverwritesAnExistingFile(): void
    {
        $root = $this->site->root;
        $pdo = new PDO('sqlite:' . $root . '/database/database.sqlite');
        $pdo->exec('CREATE TABLE precious (v TEXT)');
        $pdo = null;
        file_put_contents($root . '/notes.txt', 'not a database');
        foreach (['database/database.sqlite', 'notes.txt', ''] as $path) {
            $file = $root . '/' . ($path ?: 'database/database.sqlite');
            $before = md5_file($file);
            $result = $this->install(['db_connection' => 'sqlite', 'db_database' => $path]);
            self::assertFalse($result['ok'], $path);
            self::assertStringContainsString('not empty', $result['error']);
            self::assertSame($before, md5_file($file), $path);
            self::assertFileDoesNotExist($root . '/.env');
        }
    }

    public function testFailureRestoresTheStartingPoint(): void
    {
        $root = $this->site->root;
        $this->breakSchema('sqlite');
        file_put_contents($root . '/.env', "KEEP=me\n");
        touch($root . '/database/empty.sqlite');
        self::assertFalse($this->install(['db_connection' => 'sqlite', 'db_database' => 'database/new.sqlite'])['ok']);
        self::assertFalse($this->install(['db_connection' => 'sqlite', 'db_database' => 'database/empty.sqlite'])['ok']);
        self::assertSame([], glob($root . '/database/new.sqlite*'));
        self::assertSame([$root . '/database/empty.sqlite'], glob($root . '/database/empty.sqlite*'));
        self::assertSame(0, filesize($root . '/database/empty.sqlite'));
        self::assertSame("KEEP=me\n", file_get_contents($root . '/.env'));
    }

    public function testTheConfigurationFileIsNotADatabase(): void
    {
        $root = $this->site->root;
        touch($root . '/.env');
        foreach (['.env', $root . '/database/../.env'] as $path) {
            $result = $this->install(['db_connection' => 'sqlite', 'db_database' => $path]);
            self::assertFalse($result['ok'], $path);
            self::assertStringContainsString('configuration file', $result['error']);
            self::assertSame('', file_get_contents($root . '/.env'));
        }
        // Docker links .env into the storage volume; the target does not exist yet.
        unlink($root . '/.env');
        symlink('storage/.env', $root . '/.env');
        self::assertStringContainsString('configuration file', $this->install(['db_connection' => 'sqlite', 'db_database' => 'storage/.env'])['error']);
        self::assertFileDoesNotExist($root . '/storage/.env');
        self::assertTrue($this->install(['db_connection' => 'sqlite', 'db_database' => 'storage/site.sqlite'])['ok']);
    }

    public function testOneInstallationAtATime(): void
    {
        $data = ['db_connection' => 'sqlite', 'db_database' => ''];
        $lock = App\Installer\InstallGuard::acquireLock($this->site->root);
        $result = $this->install($data);
        self::assertFalse($result['ok']);
        self::assertStringContainsString('Another installation is running', $result['error']);
        self::assertFileDoesNotExist($this->site->root . '/database/database.sqlite');
        App\Installer\InstallGuard::releaseLock($lock);
        self::assertTrue($this->install($data)['ok']);

        // Finished by somebody else while this run was asking its questions.
        $env = file_get_contents($this->site->root . '/.env');
        $late = $this->install(['db_database' => 'database/late.sqlite'] + $data, reinstall: false);
        self::assertFalse($late['ok']);
        self::assertStringContainsString('in the meantime', $late['error']);
        self::assertSame($env, file_get_contents($this->site->root . '/.env'));
        self::assertFileDoesNotExist($this->site->root . '/database/late.sqlite');
    }

    /** @return array<string, string> */
    private function mysql(): array
    {
        $config = explode(':', (string) getenv('CIMAISE_TEST_MYSQL'), 4);
        if (count($config) !== 4) {
            self::markTestSkipped('Set CIMAISE_TEST_MYSQL=host:port:user:password to run');
        }
        [$host, $port, $user, $password] = $config;
        $server = new PDO("mysql:host={$host};port={$port}", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->database = (string) (getenv('CIMAISE_TEST_MYSQL_DATABASE') ?: 'cimaise_test_' . bin2hex(random_bytes(4)));
        // Fails, and nothing is dropped later, if the name is already taken.
        $server->exec("CREATE DATABASE `{$this->database}`");
        $this->server = $server;
        $server->exec("USE `{$this->database}`");
        return ['db_connection' => 'mysql', 'db_host' => $host, 'db_port' => $port, 'db_database' => $this->database, 'db_username' => $user, 'db_password' => $password];
    }

    /** @return list<string> */
    private function tables(): array
    {
        return $this->server->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testPopulatedMysqlDatabaseIsRefusedAndUntouched(): void
    {
        $data = $this->mysql();
        $this->server->exec('CREATE TABLE users (id INT PRIMARY KEY)');
        $this->server->exec('INSERT INTO users VALUES (7)');
        $result = $this->install($data);
        self::assertFalse($result['ok']);
        self::assertStringContainsString('not empty', $result['error']);
        self::assertSame(['users'], $this->tables());
        self::assertSame(7, (int) $this->server->query('SELECT id FROM users')->fetchColumn());
    }

    public function testMysqlInstallCompletesAndAFailedOneCleansUp(): void
    {
        $data = $this->mysql();
        $schema = $this->site->root . '/database/schema.mysql.sql';
        $good = (string) file_get_contents($schema);
        $this->breakSchema('mysql');
        self::assertFalse($this->install($data)['ok']);
        self::assertSame([], $this->tables());
        self::assertFileDoesNotExist($this->site->root . '/.env');

        file_put_contents($schema, $good);
        $result = $this->install($data);
        self::assertTrue($result['ok'], $result['error']);
        self::assertSame(1, (int) $this->server->query('SELECT COUNT(*) FROM users')->fetchColumn());
        self::assertStringNotContainsString('PINNED', (string) file_get_contents($this->site->root . '/.env'));

        // A second, failing run must not roll back the site isInstalled() connected to.
        $count = count($this->tables());
        self::assertFalse($this->install($data, true)['ok']);
        self::assertFalse($this->install(['db_connection' => 'sqlite', 'db_database' => 'version.json'], true)['ok']);
        self::assertCount($count, $this->tables());
        self::assertFileExists($this->site->root . '/.env');
        self::assertFileExists($this->site->root . '/storage/tmp/.installed');

        // Both upserts write, then overwrite, on this server.
        [$exit, $output] = $this->site->php(<<<'PHP'
$db = (require __DIR__ . '/app/Config/bootstrap.php')['db'];
$cache = new App\Services\PageCacheService(new App\Services\SettingsService($db), $db);
$cache->set('probe', ['v' => 1]);
$cache->set('probe', ['v' => 2]);
$row = $db->query("SELECT COUNT(*) c FROM page_cache WHERE cache_key LIKE '%probe%'")->fetch();
$meta = new App\Services\MetadataExtensionService($db->pdo());
$db->pdo()->exec("INSERT INTO cameras (id, make, model) VALUES (901, 'M', 'X')");
foreach (['a', 'b'] as $v) { $meta->setExtension('camera', 901, 'k', $v, 'plug'); }
echo "\nRESULT:" . json_encode([(int) $row['c'], $cache->get('probe')['v'] ?? null, $meta->getExtension('camera', 901, 'k')]);
PHP);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('RESULT:[1,2,"b"]', $output);
    }

    public function testWebInstallerAppliesTheSameRulesOnMysql(): void
    {
        $data = $this->mysql();
        $this->site->startServer();
        $page = $this->site->request('/installer.php?step=database');
        self::assertSame(1, preg_match('/name="_csrf"[^>]*value="([a-f0-9]{64})"/', $page['body'], $csrf));
        $post = fn (string $step, array $fields): array => $this->site->request('/installer.php?step=' . $step, ['_csrf' => $csrf[1]] + $fields);
        $db = ['db_type' => 'mysql', 'db_host' => $data['db_host'], 'db_port' => $data['db_port'], 'db_database' => $data['db_database'],
            'db_username' => $data['db_username'], 'db_password' => $data['db_password']];

        self::assertStringContainsString('not allowed', $post('database', ['db_host' => '169.254.169.254'] + $db)['body']);

        $this->server->exec('CREATE TABLE precious (id INT)');
        self::assertStringContainsString('already contains tables', $post('database', $db)['body']);
        $this->server->exec('DROP TABLE precious');

        $post('database', $db);
        $post('admin', ['admin_name' => 'Web', 'admin_email' => 'web@install.test', 'admin_password' => 'Web-Test-123!', 'admin_password_confirm' => 'Web-Test-123!', 'admin_language' => 'en']);
        $post('settings', ['site_title' => 'Web Mysql', 'site_description' => 'd', 'site_copyright' => 'c', 'site_email' => 'web@install.test', 'site_language' => 'en',
            'admin_language' => 'en', 'timezone' => 'UTC', 'date_format' => 'Y-m-d', 'home_template' => 'classic', 'gallery_template_id' => '4']);

        // Filled between the two steps: refused, untouched.
        $this->server->exec('CREATE TABLE precious (id INT)');
        $post('install', []);
        self::assertSame(['precious'], $this->tables());
        self::assertFileDoesNotExist($this->site->root . '/.env');
        $this->server->exec('DROP TABLE precious');

        // Half way failure: only this run's tables are dropped, and it can be retried.
        $schema = $this->site->root . '/database/schema.mysql.sql';
        $good = (string) file_get_contents($schema);
        $this->breakSchema('mysql');
        $post('install', []);
        self::assertSame([], $this->tables());
        self::assertFileDoesNotExist($this->site->root . '/.env');

        file_put_contents($schema, $good);
        $post('install', []);
        self::assertFileExists($this->site->root . '/storage/tmp/.installed');
        $home = $this->site->request('/');
        self::assertSame(200, $home['status'], substr($home['body'], 0, 300));
        self::assertStringContainsString('Web Mysql', $home['body']);

        // Emptied database, marker lost: still not a fresh system.
        unlink($this->site->root . '/storage/tmp/.installed');
        $this->server->exec('DELETE FROM users');
        self::assertSame(503, $this->site->request('/installer.php')['status']);
    }
}
