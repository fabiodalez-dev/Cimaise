<?php

declare(strict_types=1);

use App\Support\RouterPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/**
 * The maintenance and demo gates must decide on the path the router serves:
 * `//admin/users` and `///galleries` used to reach the site past both of them.
 */
final class RequestGateTest extends TestCase
{
    private const EMAIL = 'admin@gates.test';
    private const PASSWORD = 'Gates-Test-123!';

    private static ?AppSandbox $sandbox = null;

    public static function setUpBeforeClass(): void
    {
        self::$sandbox = AppSandbox::create();
        self::$sandbox->startServer();
        self::$sandbox->installThroughWizard(self::EMAIL, self::PASSWORD, 'Gate Test Site');
    }

    public static function tearDownAfterClass(): void
    {
        self::$sandbox?->destroy();
        self::$sandbox = null;
    }

    protected function setUp(): void
    {
        self::$sandbox->forgetCookies();
        $this->maintenance(false);
        $this->activate('demo-mode', false);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function paths(): iterable
    {
        yield 'plain' => ['/index.php', '/admin/users', '/admin/users'];
        yield 'double slash' => ['/index.php', '//admin/users', '/admin/users'];
        yield 'triple slash' => ['/index.php', '///admin/users?x=//y', '/admin/users'];
        yield 'encoded letter' => ['/index.php', '/%61dmin/users', '/admin/users'];
        yield 'encoded slash' => ['/index.php', '/%2Fadmin/users', '/admin/users'];
        yield 'trailing slash is kept' => ['/index.php', '/admin/users/', '/admin/users/'];
        yield 'port-like path' => ['/index.php', '/admin:80/x', '/admin:80/x'];
        yield 'subfolder' => ['/portfolio/index.php', '/portfolio/admin/users', '/admin/users'];
        yield 'subfolder, public in script' => ['/portfolio/public/index.php', '/portfolio/admin/users', '/admin/users'];
        yield 'subfolder, double slash' => ['/portfolio/index.php', '//portfolio/admin/users', '/admin/users'];
        yield 'subfolder root' => ['/portfolio/index.php', '/portfolio', '/'];
        yield 'subfolder on a segment boundary' => ['/portfolio/index.php', '/portfolio-admin/users', '/portfolio-admin/users'];
        yield 'empty' => ['/index.php', '', '/'];
    }

    #[DataProvider('paths')]
    public function testRouterPath(string $script, string $uri, string $expected): void
    {
        $server = ['SCRIPT_NAME' => $script, 'REQUEST_URI' => $uri, 'HTTP_HOST' => 'photos.test'];
        self::assertSame($expected, RouterPath::fromServer($server, 'fpm-fcgi'));
    }

    public function testMaintenanceCannotBeWalkedAround(): void
    {
        $this->maintenance(true);

        foreach (['/', '/galleries', '//galleries', '///galleries', '/%67alleries', '//x/galleries', '/galleries/', '//x/login', '/galleries?a=/login', '/galleries?x.css'] as $path) {
            $response = self::$sandbox->request($path);
            self::assertSame(503, $response['status'], $path);
        }
        foreach (['/admin/login', '//admin/login', '/admin%2Flogin'] as $path) {
            self::assertStringContainsString('name="password"', self::$sandbox->request($path)['body'], $path);
        }

        // An admin who signs in during maintenance sees the site, and can sign out.
        $csrf = $this->login(self::EMAIL, self::PASSWORD);
        self::assertSame(200, self::$sandbox->request('/galleries')['status']);
        self::assertSame(302, self::$sandbox->request('/admin/logout', ['csrf' => $csrf])['status']);
        self::assertSame(503, self::$sandbox->request('/galleries')['status']);
    }

    public function testMaintenanceInASubfolder(): void
    {
        $this->maintenance(true);
        $code = <<<'PHP'
        $container = require __DIR__ . '/app/Config/bootstrap.php';
        $GLOBALS['container'] = $container;
        require_once __DIR__ . '/plugins/maintenance-mode/plugin.php';
        $_SERVER['SCRIPT_NAME'] = '/portfolio/index.php';
        $_SERVER['HTTP_HOST'] = 'photos.test';
        $seen = '';
        foreach (['/portfolio/', '//portfolio/galleries', '///portfolio/galleries', '/portfolio/admin/login', '//portfolio/login'] as $uri) {
            $_SERVER['REQUEST_URI'] = $uri;
            $seen .= MaintenanceModePlugin::shouldShowMaintenancePage($container['db']) ? 'C' : 'O';
        }
        // A host the PSR-7 factory rejects must not open the site.
        $_SERVER['HTTP_HOST'] = 'photos.test:99999999';
        $_SERVER['REQUEST_URI'] = '/portfolio/galleries';
        $seen .= MaintenanceModePlugin::shouldShowMaintenancePage($container['db']) ? 'C' : 'O';
        echo 'seen=' . $seen;
        PHP;
        [$exit, $output] = self::$sandbox->php($code);
        self::assertSame(0, $exit, $output);
        self::assertStringEndsWith('seen=CCCOOC', trim($output));
    }

    public function testDemoUserCannotReachBlockedPagesOrWrite(): void
    {
        $this->activate('demo-mode', true);
        $home = self::$sandbox->request('/?template=classic')['body'];
        $document = new DOMDocument();
        @$document->loadHTML($home);
        $xpath = new DOMXPath($document);
        $templates = $xpath->query('//*[@id="template-switcher-menu"]//a/@href');
        self::assertSame(
            array_map(static fn(string $slug): string => '/?template=' . $slug, \App\Support\HomeTemplates::BUILT_IN),
            array_map(static fn(DOMAttr $href): string => $href->value, iterator_to_array($templates))
        );
        self::assertCount(1, $xpath->query('//footer//a[@href="/admin/login"]'));
        self::assertCount(0, $xpath->query('//header//a[@href="/admin/login"]'));
        $csrf = $this->login('demo@cimaise.local', 'password123');
        self::assertSame(403, self::$sandbox->request('/admin/demo-seed', ['csrf' => $csrf])['status']);
        self::assertStringNotContainsString('Demo Data Seeder', self::$sandbox->request('/admin/settings')['body']);

        foreach (['/admin/users', '//admin/users', '///admin/users', '/%61dmin/users', '/admin%2Fusers', '/admin/users/', '/ADMIN/users', '/admin//users'] as $path) {
            self::assertSame(403, self::$sandbox->request($path)['status'], $path);
        }
        foreach (['/admin/tags', '//admin/tags', '///admin/tags', '/%61dmin/tags'] as $path) {
            self::assertSame(403, self::$sandbox->request($path, ['csrf' => $csrf, 'name' => 'Written by demo'])['status'], $path);
        }
        self::assertSame(0, (int) self::$sandbox->database()->query("SELECT COUNT(*) FROM tags WHERE name = 'Written by demo'")->fetchColumn());

        // Looking around and signing out still work.
        self::assertSame(200, self::$sandbox->request('/admin')['status']);
        self::assertSame(200, self::$sandbox->request('/galleries')['status']);
        self::assertSame(302, self::$sandbox->request('/admin/logout', ['csrf' => $csrf])['status']);

        // Real admins are not restricted.
        self::$sandbox->forgetCookies();
        $this->login(self::EMAIL, self::PASSWORD);
        self::assertSame(200, self::$sandbox->request('/admin/users')['status']);
    }

    private function login(string $email, string $password): string
    {
        $page = self::$sandbox->request('/admin/login');
        self::assertSame(1, preg_match('/name="csrf" value="([^"]+)"/', $page['body'], $match));
        $response = self::$sandbox->request('/admin/login', ['csrf' => $match[1], 'email' => $email, 'password' => $password]);
        self::assertSame(302, $response['status'], substr($response['body'], 0, 300));
        $admin = self::$sandbox->request('/admin')['body'];

        self::assertSame(1, preg_match('/name="csrf" value="([^"]+)"/', $admin, $token));

        return $token[1];
    }

    private function maintenance(bool $on): void
    {
        $this->activate('maintenance-mode', $on);
        $db = self::$sandbox->database();
        // The admin form stores the flag as a JSON string on some installs.
        $db->exec("DELETE FROM settings WHERE key = 'maintenance.enabled'");
        $db->exec("INSERT INTO settings(key, value) VALUES('maintenance.enabled', '" . ($on ? 'true' : 'false') . "')");
        $this->clearCaches();
    }

    private function activate(string $slug, bool $on): void
    {
        $db = self::$sandbox->database();
        $db->exec("DELETE FROM plugin_status WHERE slug = '{$slug}'");
        $db->exec("INSERT INTO plugin_status(slug, name, version, path, is_active, is_installed) VALUES('{$slug}', '{$slug}', '1.0.0', 'plugins/{$slug}', " . ($on ? 1 : 0) . ', 1)');
        $this->clearCaches();
    }

    private function clearCaches(): void
    {
        $tmp = self::$sandbox->root . '/storage/tmp';
        foreach ([...(glob($tmp . '/query_cache/*') ?: []), ...(glob($tmp . '/*.cache') ?: [])] as $file) {
            if (is_file($file)) {
                TestFilesystem::remove($file);
            }
        }
    }
}
