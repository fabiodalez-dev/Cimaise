<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/** Template uploads, their public assets and the custom homepages, over HTTP. */
final class CustomTemplatesTest extends TestCase
{
    private const EMAIL = 'admin@templates.test';
    private const PASSWORD = 'Templates-Test-123!';
    private const ASSETS = '/plugins/custom-templates-pro/uploads/';

    private AppSandbox $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = AppSandbox::create();
        $this->sandbox->startServer();
        $this->sandbox->installThroughWizard(self::EMAIL, self::PASSWORD, 'Templates Site');
        $this->sandbox->forgetCookies();
        $this->sandbox->request('/admin/login', ['csrf' => $this->csrf('/admin/login'), 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame(200, $this->sandbox->request('/admin/custom-templates')['status']);
    }

    protected function tearDown(): void
    {
        $this->sandbox->destroy();
    }

    public function testEveryTemplateOfAMultiZipIsFullyValidated(): void
    {
        $good = fn (string $slug, array $more = [], array $files = []): array => $files + [
            'metadata.json' => (string) json_encode($more + ['type' => 'gallery', 'name' => ucfirst($slug), 'slug' => $slug, 'version' => '1.0.0', 'assets' => ['css' => ['styles.css']]]),
            'template.twig' => '<div>{{ images|length }}</div>',
            'styles.css' => '.a{color:red}',
        ];
        $this->upload('gallery', [
            'a-good' => $good('a-good'),
            'b-type' => $good('b-type', ['type' => 'homepage']),
            'c-version' => $good('c-version', ['version' => 'latest']),
            'd-name' => $good('d-name', ['name' => ['x']]),
            'e-escape' => $good('e-escape', ['assets' => ['js' => ['../a-good/styles.css']]]),
            'f-js' => $good('f-js', [], ['extra.js' => 'eval("1")']),
            'g-twig' => $good('g-twig', [], ['partial.twig' => "{{ ['id']|find('system') }}"]),
            'h-slug' => $good('../../h-slug'),
            'i-good' => $good('i-good', ['assets' => ['js' => ['script.js']]], [
                'script.js' => "import('./helper.js');",
                'helper.js' => "export const result = /x/.exec('x'); console.assert(result);",
            ]),
            'k-php' => $good('k-php', [], ['extra.js' => '<?= 1 ?>']),
            'l-function' => $good('l-function', [], ['extra.js' => 'new Function("a")()']),
            'j-dup' => $good('a-good'),
        ]);

        $rows = $this->sandbox->database()->query('SELECT slug FROM custom_templates WHERE plugin_slug IS NULL ORDER BY slug')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['a-good', 'i-good'], $rows);
        foreach (['b-type', 'c-version', 'd-name', 'e-escape', 'f-js', 'g-twig', 'h-slug', 'k-php', 'l-function'] as $slug) {
            self::assertDirectoryDoesNotExist($this->sandbox->root . self::ASSETS . 'galleries/' . $slug);
        }
        $page = $this->sandbox->request('/admin/custom-templates')['body'];
        self::assertStringContainsString('a-good', $page);
    }

    public function testCustomHomeIsSelectableRenderedAndRemoved(): void
    {
        $this->upload('homepage', ['my-home' => [
            'metadata.json' => (string) json_encode(['type' => 'homepage', 'name' => 'My <Home>', 'slug' => 'my-home', 'version' => '1.0.0', 'assets' => ['css' => ['styles.css'], 'js' => ['js/app.js']]]),
            'home.twig' => "{# {% extends 'x' %} #}<main id=\"my-home\">{{ site_title }} {{ albums|length }}</main>",
            'styles.css' => '.my-home{color:red}',
            'js/app.js' => 'window.myHome = 1;',
            'README.md' => 'private notes',
        ], 'full-home' => [
            'metadata.json' => (string) json_encode(['type' => 'homepage', 'name' => 'Full', 'slug' => 'full-home', 'version' => '1.0.0', 'assets' => ['css' => ['styles.css']]]),
            'home.twig' => "{% extends 'frontend/_layout_modern.twig' %}{% block content %}<main id=\"full-home\"></main>{% endblock %}",
            'styles.css' => '.full-home{color:red}',
        ]]);

        $form = $this->sandbox->request('/admin/pages/home')['body'];
        self::assertStringContainsString('value="custom_my-home"', $form);
        self::assertStringContainsString('My &lt;Home&gt;', $form);

        $this->selectHome('custom_unknown');
        self::assertSame('classic', $this->homeSetting());
        $this->selectHome('custom_my-home');
        self::assertSame('custom_my-home', $this->homeSetting());

        $cookies = (string) file_get_contents($this->sandbox->root . '/.cookies');
        $this->sandbox->forgetCookies();
        foreach (['built', 'cached'] as $pass) {
            $home = $this->sandbox->request('/');
            self::assertSame(200, $home['status'], $pass);
            self::assertStringContainsString('<main id="my-home">Templates Site 0</main>', $home['body'], $pass);
            self::assertStringContainsString('href="' . self::ASSETS . 'homepages/my-home/styles.css"', $home['body'], $pass);
            self::assertMatchesRegularExpression('#<script src="' . self::ASSETS . 'homepages/my-home/js/app\.js" nonce="[^"]+"#', $home['body'], $pass);
            self::assertSame(1, substr_count($home['body'], '</html>'), $pass);
        }

        // The assets are plain files under the web root; nothing else is.
        $public = $this->sandbox->root . '/public' . self::ASSETS . 'homepages/my-home';
        self::assertFileEquals($this->sandbox->root . self::ASSETS . 'homepages/my-home/styles.css', $public . '/styles.css');
        self::assertFileExists($public . '/js/app.js');
        foreach (['home.twig', 'metadata.json', 'README.md'] as $file) {
            self::assertFileDoesNotExist($public . '/' . $file);
            self::assertStringNotContainsString('private notes', $this->sandbox->request(self::ASSETS . 'homepages/my-home/' . $file)['body']);
        }

        file_put_contents($this->sandbox->root . '/.cookies', $cookies);
        $this->selectHome('custom_full-home');
        $home = $this->sandbox->request('/')['body'];
        self::assertStringContainsString('<main id="full-home">', $home);
        self::assertStringContainsString('homepages/full-home/styles.css', $home);
        self::assertSame(1, substr_count($home, '</html>'));

        $this->selectHome('custom_my-home');
        $this->sandbox->forgetCookies();
        self::assertStringContainsString('id="my-home"', $this->sandbox->request('/')['body']);
        file_put_contents($this->sandbox->root . '/.cookies', $cookies);
        $id = $this->sandbox->database()->query("SELECT id FROM custom_templates WHERE slug = 'my-home'")->fetchColumn();
        $this->sandbox->request('/admin/custom-templates/' . $id . '/delete', ['csrf' => $this->csrf('/admin/pages/home')]);
        self::assertFileDoesNotExist($public . '/styles.css');
        $this->sandbox->forgetCookies();
        $home = $this->sandbox->request('/');
        self::assertSame(200, $home['status']);
        self::assertStringNotContainsString('id="my-home"', $home['body']);
    }

    public function testHomepageWithOnlyImagesIsPublishedAndDeletionCanBeRetried(): void
    {
        $this->upload('homepage', ['photo-home' => [
            'metadata.json' => (string) json_encode(['type' => 'homepage', 'name' => 'Photo', 'slug' => 'photo-home', 'version' => '1.0.0', 'assets' => ['css' => [], 'js' => []]]),
            'home.twig' => '<main id="photo-home"></main>',
            'cover.jpg' => 'jpeg',
        ]]);
        $public = $this->sandbox->root . '/public' . self::ASSETS . 'homepages/photo-home';
        self::assertFileExists($public . '/cover.jpg');
        // A site whose template was uploaded before it was published at once.
        unlink($public . '/cover.jpg');
        $this->selectHome('custom_photo-home');
        self::assertStringContainsString('id="photo-home"', $this->sandbox->request('/')['body']);
        self::assertFileExists($public . '/cover.jpg');

        $id = $this->sandbox->database()->query("SELECT id FROM custom_templates WHERE slug = 'photo-home'")->fetchColumn();
        $delete = function () use ($id): int {
            $this->sandbox->request('/admin/custom-templates/' . $id . '/delete', ['csrf' => $this->csrf('/admin/pages/home')]);

            return (int) $this->sandbox->database()->query('SELECT COUNT(*) FROM custom_templates WHERE id = ' . (int) $id)->fetchColumn();
        };
        chmod($public, 0555);
        clearstatcache();
        if (!is_writable($public)) {
            self::assertSame(1, $delete(), 'the record stays while the public copy does');
            $this->plugin('uninstall');
            $installed = $this->sandbox->database()->query("SELECT is_installed FROM plugin_status WHERE slug = 'custom-templates-pro'")->fetchColumn();
            self::assertSame(1, (int) $installed);
            self::assertFileExists($public . '/cover.jpg');
        }
        chmod($public, 0755);
        self::assertSame(0, $delete());
        self::assertDirectoryDoesNotExist($public);
        self::assertDirectoryDoesNotExist($this->sandbox->root . self::ASSETS . 'homepages/photo-home');
    }

    public function testUploadPageScriptIsPublished(): void
    {
        $script = '/plugins/custom-templates-pro/assets/js/upload.js';
        self::assertStringContainsString($script, $this->sandbox->request('/admin/custom-templates/upload')['body']);
        self::assertFileEquals($this->sandbox->root . $script, $this->sandbox->root . '/public' . $script);
    }

    public function testContactEmailCanBeCleared(): void
    {
        $save = fn (string $email) => $this->sandbox->request('/admin/pages/about', ['csrf' => $this->csrf('/admin/pages/about'), 'contact_email' => $email]);
        foreach ([['me@example.com', 'me@example.com'], ['not an address', 'me@example.com'], ['', '']] as [$sent, $stored]) {
            $save($sent);
            $value = $this->sandbox->database()->query("SELECT value FROM settings WHERE `key` = 'about.contact_email'")->fetchColumn();
            self::assertSame($stored, json_decode((string) $value, true));
        }
    }

    public function testUninstallDeletesUploadsAndKeepsTheCoreTable(): void
    {
        $this->upload('gallery', ['mine' => [
            'metadata.json' => (string) json_encode(['type' => 'gallery', 'name' => 'Mine', 'slug' => 'mine', 'version' => '1.0.0']),
            'template.twig' => '<p>mine</p>',
            'styles.css' => '.a{color:red}',
        ]]);
        $count = fn (string $where): int => (int) $this->sandbox->database()->query('SELECT COUNT(*) FROM custom_templates WHERE ' . $where)->fetchColumn();
        $bundled = $count('plugin_slug IS NOT NULL AND is_active = 1');
        self::assertGreaterThan(0, $bundled);
        $dir = $this->sandbox->root . '/plugins/custom-templates-pro';

        $this->plugin('deactivate');
        self::assertFileExists($dir . '/uploads/galleries/mine/template.twig');
        self::assertSame(1, $count("slug = 'mine'"));
        $this->plugin('activate');

        $this->plugin('uninstall');
        self::assertDirectoryDoesNotExist($dir . '/uploads/galleries/mine');
        self::assertSame(0, $count("slug = 'mine'"));
        self::assertSame([0, $bundled], [$count('is_active = 1'), $count('plugin_slug IS NOT NULL')]);
        self::assertFileExists($dir . '/uploads/galleries/mono-grid/template.twig');
        self::assertSame(200, $this->sandbox->request('/admin/templates')['status']);

        $this->plugin('install');
        self::assertSame($bundled, $count('is_active = 1'));
        $this->plugin('activate');
        self::assertSame(200, $this->sandbox->request('/admin/custom-templates')['status']);
    }

    private function plugin(string $action): void
    {
        $result = $this->sandbox->request('/admin/plugins/' . $action, ['csrf' => $this->csrf('/admin/plugins'), 'slug' => 'custom-templates-pro']);
        self::assertContains($result['status'], [200, 302], $action . ': ' . $result['body']);
    }

    private function homeSetting(): string
    {
        $value = $this->sandbox->database()->query("SELECT value FROM settings WHERE `key` = 'home.template'")->fetchColumn();

        return (string) json_decode((string) $value, true);
    }

    private function selectHome(string $template): void
    {
        $this->sandbox->request('/admin/pages/home', ['csrf' => $this->csrf('/admin/pages/home'), 'home_template' => $template]);
    }

    private function csrf(string $page): string
    {
        preg_match('/name="csrf" value="([^"]+)"/', $this->sandbox->request($page)['body'], $match);

        return $match[1] ?? '';
    }

    /** @param array<string, array<string, string>> $templates files by folder */
    private function upload(string $type, array $templates): void
    {
        $file = $this->sandbox->root . '/storage/tmp/templates.zip';
        $zip = new ZipArchive();
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($templates as $folder => $files) {
            foreach ($files as $name => $content) {
                $zip->addFromString($folder . '/' . $name, $content);
            }
        }
        $zip->close();

        $curl = curl_init($this->sandbox->baseUrl() . '/admin/custom-templates/upload');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->sandbox->root . '/.cookies',
            CURLOPT_POSTFIELDS => [
                'csrf' => $this->csrf('/admin/custom-templates/upload'),
                'template_type' => $type,
                'template_zip' => new CURLFile($file, 'application/zip', 'templates.zip'),
            ],
        ]);
        curl_exec($curl);
        self::assertSame(302, curl_getinfo($curl, CURLINFO_RESPONSE_CODE));
        curl_close($curl);
    }

    /** Templates written before the shared photo component keep their markup, libraries and downloads. */
    public function testTemplatesOfUsersKeepWorking(): void
    {
        $read = function (string $example, string $slug): array {
            $files = [];
            foreach (glob($this->sandbox->root . '/plugins/custom-templates-pro/examples/' . $example . '/*') ?: [] as $file) {
                $files[basename($file)] = (string) file_get_contents($file);
            }
            $files['metadata.json'] = (string) json_encode(['slug' => $slug] + json_decode($files['metadata.json'], true));
            return $files;
        };
        $this->upload('gallery', ['old-wall' => $read('polaroid-gallery', 'old-wall')]);
        $this->upload('album_page', ['old-page' => $read('minimal-album-page', 'old-page')]);
        $pdo = $this->sandbox->database();
        $id = (int) $pdo->query("SELECT id FROM custom_templates WHERE slug = 'old-wall'")->fetchColumn();
        self::assertGreaterThan(0, $id);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM custom_templates WHERE slug = 'old-page'")->fetchColumn());
        $pdo->exec("INSERT INTO categories (id, name, slug) VALUES (70, 'Old', 'old');
            INSERT INTO albums (id, title, slug, category_id, is_published, published_at, allow_downloads, allow_template_switch) VALUES (70, 'Old', 'old', 70, 1, '2026-01-01 00:00:00', 1, 1);
            INSERT INTO images (id, album_id, original_path, file_hash, width, height, mime) VALUES (70, 70, '/storage/originals/a.jpg', 'a', 30, 20, 'image/jpeg')");
        $this->sandbox->forgetCookies();

        $template = 1000 + $id;
        $page = $this->sandbox->request('/album/old?template=' . $template);
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('class="polaroid-frame"', $page['body']);
        self::assertStringContainsString('galleries/old-wall/styles.css', $page['body']);
        self::assertMatchesRegularExpression('#<script[^>]+src="[^"]*masonry[^"]*"#', $page['body']);
        self::assertStringContainsString('downloadOriginal', $page['body']);

        // The same markup and assets when a visitor switches to it.
        $partial = $this->sandbox->request('/api/gallery/template?album=old&series=1&template=' . $template);
        self::assertSame(200, $partial['status']);
        self::assertStringContainsString('class="polaroid-frame"', $partial['body']);
        self::assertStringContainsString('galleries/old-wall/styles.css', str_replace('\/', '/', html_entity_decode($partial['body'], ENT_QUOTES | ENT_HTML5)));

        // A page of the user draws its own photos: a layout switcher would have nothing to change.
        $pdo->exec("UPDATE albums SET album_page_template = 'custom_old-page' WHERE id = 70");
        $page = $this->sandbox->request('/album/old?template=1');
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('class="minimal-album-page"', $page['body']);
        self::assertStringNotContainsString('id="template-switcher"', $page['body']);
    }

    public function testAMissingAssetIsNotRequested(): void
    {
        $root = $this->sandbox->root;
        $pdo = $this->sandbox->database();
        // As left by an installation older than the template on disk.
        $pdo->exec("UPDATE custom_templates SET js_paths = '[\"plugins/custom-templates-pro/uploads/galleries/drift-scape/script.js\"]' WHERE slug = 'drift-scape'");
        self::assertFileDoesNotExist($root . self::ASSETS . 'galleries/drift-scape/script.js');
        $pdo->exec("INSERT INTO categories (id, name, slug) VALUES (71, 'New', 'new');
            INSERT INTO albums (id, title, slug, category_id, is_published, published_at, allow_template_switch) VALUES (71, 'New', 'new', 71, 1, '2026-01-01 00:00:00', 1);
            INSERT INTO images (id, album_id, original_path, file_hash, width, height, mime) VALUES (71, 71, '/storage/originals/b.jpg', 'b', 30, 20, 'image/jpeg')");
        $id = 1000 + (int) $pdo->query("SELECT id FROM custom_templates WHERE slug = 'drift-scape'")->fetchColumn();
        foreach (['/album/new?template=' . $id, '/api/gallery/template?album=new&series=1&template=' . $id] as $path) {
            $response = $this->sandbox->request($path);
            self::assertSame(200, $response['status'], $path);
            self::assertStringContainsString('drift-scape', $response['body'], $path);
            self::assertStringNotContainsString('script.js', $response['body'], $path);
        }
    }
}
