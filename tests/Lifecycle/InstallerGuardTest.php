<?php

declare(strict_types=1);

use App\Installer\InstallGuard;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/**
 * The web installer opens only on a system that was never configured, and
 * never writes over data it did not create.
 */
final class InstallerGuardTest extends TestCase
{
    private const EMAIL = 'admin@guard.test';
    private const PASSWORD = 'Guard-Test-123!';

    private AppSandbox $site;

    protected function setUp(): void
    {
        $this->site = AppSandbox::create();
        $this->site->startServer();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function testALostDatabaseNeverReopensTheInstaller(): void
    {
        $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Guarded Site');
        self::assertSame(200, $this->site->request('/')['status']);
        $database = $this->site->root . '/database/database.sqlite';
        $marker = $this->site->root . '/storage/tmp/.installed';
        foreach (['-wal', '-shm'] as $suffix) {
            self::assertFileDoesNotExist($database . $suffix);
        }
        rename($database, $database . '.away');

        $paths = ['/', '/installer.php', '/installer.php?step=database', '/install', '/install/database', '/media/x.jpg', '/assets/missing.css', '/admin'];
        foreach ([true, false] as $withMarker) {
            if (!$withMarker) {
                unlink($marker);
            }
            foreach ($paths as $path) {
                $response = $this->site->request($path);
                self::assertSame(503, $response['status'], $path);
                self::assertSame('120', $response['headers']['retry-after'] ?? null, $path);
                self::assertStringContainsString('no-store', $response['headers']['cache-control'] ?? '', $path);
                self::assertFileDoesNotExist($database, $path . ' must not create an empty database');
            }
            self::assertSame($withMarker, is_file($marker));
        }
        $post = $this->site->request('/installer.php?step=install', ['_csrf' => str_repeat('a', 64)]);
        self::assertSame(503, $post['status']);

        // An empty file left by something else is not a database either.
        touch($database);
        self::assertSame(503, $this->site->request('/')['status']);
        self::assertSame(503, $this->site->request('/installer.php')['status']);
        unlink($database);

        // Putting the file back is all it takes.
        rename($database . '.away', $database);
        $home = $this->site->request('/');
        self::assertSame(200, $home['status']);
        self::assertStringContainsString('Guarded Site', $home['body']);
        self::assertFileExists($marker);
        self::assertSame(302, $this->site->request('/installer.php')['status']);
    }

    public function testQuotedRelativeAndCustomDatabasePathsAreRecognised(): void
    {
        $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Moved Site');
        mkdir($this->site->root . '/data');
        rename($this->site->root . '/database/database.sqlite', $this->site->root . '/data/my site.sqlite');
        $env = (string) file_get_contents($this->site->root . '/.env');
        $forms = [
            'DB_DATABASE="data/my site.sqlite"',
            "export DB_DATABASE='data/my site.sqlite' # moved",
            'DB_DATABASE="' . $this->site->root . '/data/my site.sqlite"',
        ];
        foreach ($forms as $form) {
            file_put_contents($this->site->root . '/.env', preg_replace('/^DB_DATABASE=.*$/m', $form, $env));
            self::assertSame(200, $this->site->request('/')['status'], $form);
            self::assertSame(302, $this->site->request('/installer.php')['status'], $form);
        }
    }

    public function testUnreachableMysqlKeepsTheInstallerShut(): void
    {
        file_put_contents($this->site->root . '/.env', "DB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=1\nDB_DATABASE=x\nDB_USERNAME=x\nDB_PASSWORD=\nSESSION_SECRET=abc\n");
        self::assertSame(503, $this->site->request('/')['status']);
        self::assertSame(503, $this->site->request('/installer.php')['status']);
    }

    public function testACopiedTemplateEnvStillInstalls(): void
    {
        copy(dirname(__DIR__, 2) . '/.env.example', $this->site->root . '/.env');
        self::assertSame(302, $this->site->request('/')['status']);
        $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'From Template');
        self::assertSame(200, $this->site->request('/')['status']);
    }

    /** Docker links .env into the storage volume; on first boot the link dangles. */
    public function testDanglingEnvLinkIsAFirstInstall(): void
    {
        symlink($this->site->root . '/storage/.env', $this->site->root . '/.env');
        self::assertSame(302, $this->site->request('/')['status']);
        $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Docker Site');
        self::assertTrue(is_link($this->site->root . '/.env'));
        self::assertFileExists($this->site->root . '/storage/.env');
        self::assertSame(200, $this->site->request('/')['status']);
    }

    public function testExistingSqliteDataIsRefusedAndUntouched(): void
    {
        $database = $this->site->root . '/database/database.sqlite';
        $pdo = new PDO('sqlite:' . $database);
        $pdo->exec("CREATE TABLE precious (v TEXT); INSERT INTO precious VALUES ('keep')");
        $pdo = null;
        $before = md5_file($database);

        $failed = false;
        try {
            $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Nope');
        } catch (RuntimeException) {
            $failed = true;
        }
        self::assertTrue($failed);
        self::assertSame($before, md5_file($database));
        self::assertFileDoesNotExist($this->site->root . '/.env');
        self::assertFileDoesNotExist($this->site->root . '/storage/tmp/.installed');
    }

    public function testAFailedInstallLeavesNothingBehindAndCanBeRetried(): void
    {
        $schema = $this->site->root . '/database/schema.sqlite.sql';
        $good = (string) file_get_contents($schema);
        file_put_contents($schema, $good . "\nINSERT INTO no_such_table VALUES (1);\n");
        $failed = false;
        try {
            $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Broken');
        } catch (RuntimeException) {
            $failed = true;
        }
        self::assertTrue($failed);
        self::assertFileDoesNotExist($this->site->root . '/.env');
        self::assertFileDoesNotExist($this->site->root . '/database/database.sqlite');
        self::assertSame([], glob($this->site->root . '/database/.install-*'));

        file_put_contents($schema, $good);
        $this->site->forgetCookies();
        $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Second Try');
        self::assertStringContainsString('Second Try', $this->site->request('/')['body']);
    }

    public function testTheWizardRefusesToRunBesideAnotherInstallation(): void
    {
        $lock = InstallGuard::acquireLock($this->site->root);
        $failed = false;
        try {
            $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Too Early');
        } catch (RuntimeException) {
            $failed = true;
        }
        self::assertTrue($failed);
        self::assertFileDoesNotExist($this->site->root . '/.env');
        self::assertFileDoesNotExist($this->site->root . '/database/database.sqlite');
        InstallGuard::releaseLock($lock);

        $this->site->forgetCookies();
        $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'In Turn');
        self::assertStringContainsString('In Turn', $this->site->request('/')['body']);
    }

    public function testInstallationsWaitForEachOtherWithoutFileLocks(): void
    {
        $root = $this->site->root;
        stream_wrapper_register('nolocks', get_class(new class {
            public $context;
            private $handle;
            private static function real(string $path): string { return substr($path, strlen('nolocks://')); }
            public function stream_open(string $path, string $mode): bool { return ($this->handle = fopen(self::real($path), $mode)) !== false; }
            public function stream_lock(int $operation): bool { return false; }
            public function stream_close(): void { fclose($this->handle); }
            public function mkdir(string $path, int $mode): bool { return @mkdir(self::real($path), $mode); }
            public function rmdir(string $path): bool { return rmdir(self::real($path)); }
            public function url_stat(string $path): array|false { return @stat(self::real($path)); }
        }));
        try {
            $lock = InstallGuard::acquireLock('nolocks://' . $root);
            self::assertDirectoryExists($root . '/database/.install.lock.d');
            try {
                InstallGuard::acquireLock('nolocks://' . $root);
                self::fail('two installations at once');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('.install.lock.d', $e->getMessage());
            }
            InstallGuard::releaseLock($lock);
            self::assertDirectoryDoesNotExist($root . '/database/.install.lock.d');

            // The same when only one of the two can lock files, in either order.
            foreach (['nolocks://', ''] as $first) {
                $lock = InstallGuard::acquireLock($first . $root);
                try {
                    InstallGuard::acquireLock(($first === '' ? 'nolocks://' : '') . $root);
                    self::fail('two installations at once');
                } catch (RuntimeException $e) {
                    self::assertStringContainsString('Another installation is running', $e->getMessage());
                }
                InstallGuard::releaseLock($lock);
                self::assertDirectoryDoesNotExist($root . '/database/.install.lock.d');
            }

            // The lock of the next installation is not ours to release.
            mkdir($root . '/database/.install.lock.d');
            InstallGuard::releaseLock($lock);
            self::assertDirectoryExists($root . '/database/.install.lock.d');
        } finally {
            stream_wrapper_unregister('nolocks');
        }
    }

    public function testAKilledInstallationDoesNotBlockTheNextOne(): void
    {
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('posix is needed to kill the process');
        }
        $root = $this->site->root;
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/app/Installer/InstallGuard.php', true) . ';'
            . 'App\\Installer\\InstallGuard::acquireLock(' . var_export($root, true) . '); posix_kill(getmypid(), 9);';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
        self::assertFileExists($root . '/database/.install.lock.d/locked');

        InstallGuard::releaseLock(InstallGuard::acquireLock($root));
        self::assertDirectoryDoesNotExist($root . '/database/.install.lock.d');
    }

    public function testAnEmptyDatabaseFileIsPutBackAfterAFailure(): void
    {
        $database = $this->site->root . '/database/database.sqlite';
        touch($database);
        chmod($database, 0660);
        $inode = fileinode($database);
        mkdir($this->site->root . '/.env'); // cannot be written as a file
        $failed = false;
        try {
            $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'No Env');
        } catch (RuntimeException) {
            $failed = true;
        }
        self::assertTrue($failed);
        clearstatcache();
        self::assertSame($inode, fileinode($database));
        self::assertSame(0660, fileperms($database) & 0777);
        self::assertSame(0, filesize($database));
        self::assertSame([], glob($this->site->root . '/database/.install-*'));

        rmdir($this->site->root . '/.env');
        $this->site->forgetCookies();
        $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Retried');
        self::assertSame([], glob($this->site->root . '/database/.install-*'));
        self::assertSame(200, $this->site->request('/')['status']);
    }

    public function testACorruptDatabaseIsNotRecordedAsInstalled(): void
    {
        $this->site->installThroughWizard(self::EMAIL, self::PASSWORD, 'Corrupt');
        $marker = $this->site->root . '/storage/tmp/.installed';
        unlink($marker);
        file_put_contents($this->site->root . '/database/database.sqlite', str_repeat('not a database ', 100));
        self::assertSame(InstallGuard::UNVERIFIED, InstallGuard::state($this->site->root));
        self::assertSame(503, $this->site->request('/')['status']);
        self::assertSame(503, $this->site->request('/installer.php')['status']);
        self::assertFileDoesNotExist($marker);

        unlink($this->site->root . '/.env');
        self::assertSame(InstallGuard::ORPHANED, InstallGuard::state($this->site->root));
        self::assertSame(423, $this->site->request('/installer.php')['status']);
    }
}
