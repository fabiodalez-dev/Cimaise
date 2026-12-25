<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/TempQueryCache.php';

use App\Controllers\Admin\CategoriesController;
use App\Controllers\Admin\CollectionsController;
use App\Controllers\Admin\FilterSettingsController;
use App\Controllers\Admin\MediaController;
use App\Controllers\Admin\SettingsController;
use App\Controllers\Admin\TextsController;
use App\Services\ExifService;
use App\Services\SettingsService;
use App\Support\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;
use Slim\Views\Twig;

/** EXIF editor, site texts, custom CSS, categories, filters and settings cache. */
final class AdminFormsTest extends TestCase
{
    private Database $db;
    private Closure $restoreCache;
    private mixed $settingsSnapshot;
    private array $session;
    private string $scriptName;
    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        $this->restoreCache = TempQueryCache::install();
        $this->session = $_SESSION ?? [];
        $this->scriptName = $_SERVER['SCRIPT_NAME'];
        $_SESSION = ['csrf' => 'admin-forms'];
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $property = new ReflectionProperty(SettingsService::class, 'cache');
        $this->settingsSnapshot = $property->getValue();
        $this->db = new Database(database: ':memory:', isSqlite: true);
        $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        $this->seedSettings(['site.language' => 'it']);
        $this->db->pdo()->exec("INSERT INTO categories(id, name, slug) VALUES(876561, 'Fixture', 'fixture-forms');
            INSERT INTO albums(id, title, slug, category_id) VALUES(876561, 'Album', 'album-forms', 876561);
            INSERT INTO images(id, album_id, original_path, file_hash, width, height, mime, exif, exif_make, artist, gps_lat, gps_lng, caption)
            VALUES(8765610, 876561, '/storage/originals/missing-forms.jpg', 'forms', 10, 10, 'image/jpeg', '{\"Make\":\"Nikon\",\"GPS\":{\"lat\":1,\"lng\":2}}', 'Nikon', 'Ann', 1, 2, 'Harbour')");
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(SettingsService::class, 'cache'))->setValue(null, $this->settingsSnapshot);
        ($this->restoreCache)();
        $_SESSION = $this->session;
        $_SERVER['SCRIPT_NAME'] = $this->scriptName;
        array_map(static fn (string $file): bool => @unlink($file), $this->files);
    }

    private function seedSettings(array $values): void
    {
        (new ReflectionProperty(SettingsService::class, 'cache'))->setValue(null, array_replace(
            (new SettingsService($this->db))->defaults(),
            ['cache.auto_warm' => false, 'cache.storage_backend' => 'database', 'seo.sitemap_enabled' => false],
            $values
        ));
    }

    private function post(array $body): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/admin')->withParsedBody($body + ['csrf' => 'admin-forms']);
    }

    private function exif(array $body): ResponseInterface
    {
        $controller = new class($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views'), new ExifService($this->db)) extends MediaController {
            protected function ensureSession(): void {}
        };
        return $controller->updateExif($this->post($body), new Response(), ['id' => 8765610]);
    }

    private function image(): array
    {
        return $this->db->pdo()->query('SELECT * FROM images WHERE id = 8765610')->fetch(PDO::FETCH_ASSOC);
    }

    public function testAnInvalidExifDateIsRefused(): void
    {
        $response = $this->exif(['date_original' => '2024-13-45', 'artist' => 'Nobody']);
        self::assertSame(422, $response->getStatusCode());
        self::assertFalse(json_decode((string) $response->getBody(), true)['ok']);
        self::assertSame('Ann', $this->image()['artist']);
    }

    public function testAPartialExifFormClearsNothingElse(): void
    {
        $response = $this->exif(['date_original' => '2024-05-06T07:08', 'artist' => '']);
        self::assertTrue(json_decode((string) $response->getBody(), true)['ok']);
        $image = $this->image();
        self::assertSame('2024:05:06 07:08:00', $image['date_original']);
        self::assertSame(['Nikon', null, 1.0], [$image['exif_make'], $image['artist'], (float) $image['gps_lat']]);
        self::assertSame('Nikon', json_decode($image['exif'], true)['Make']);

        $this->exif(['gps_lat' => '', 'gps_lng' => '']);
        self::assertNull($this->image()['gps_lat']);
        self::assertArrayNotHasKey('GPS', json_decode($this->image()['exif'], true));
    }

    public function testAPositionIsSavedAsAPair(): void
    {
        $position = function (): array {
            $image = $this->image();
            $raw = json_decode($image['exif'], true)['GPS'] ?? null;
            return [$image['gps_lat'], $image['gps_lng'], $raw['lat'] ?? null, $raw['lng'] ?? null];
        };
        // One coordinate only: the other is the stored one.
        $this->exif(['gps_lat' => '45.5']);
        self::assertEquals([45.5, 2, 45.5, 2], $position());
        $this->exif(['gps_lat' => '0', 'gps_lng' => '9']);
        self::assertEquals([0, 9, 0, 9], $position());
        // Emptying one removes the position, whatever came with it.
        $this->exif(['gps_lat' => '', 'gps_lng' => '9']);
        self::assertSame([null, null, null, null], $position());
        // Half of a new position is refused.
        $response = $this->exif(['gps_lat' => '', 'gps_lng' => '9', 'artist' => 'Nobody']);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([null, null, null, null], $position());
        self::assertSame('Ann', $this->image()['artist']);
        // Nothing stored and nothing given is an ordinary save.
        self::assertSame(200, $this->exif(['gps_lat' => '', 'gps_lng' => '', 'artist' => 'Bob'])->getStatusCode());
        self::assertSame('Bob', $this->image()['artist']);
    }

    public function testAFailedFileWriteIsNotReportedAsSuccess(): void
    {
        // An original that is not really a JPEG cannot be written.
        $hash = 'forms-test-' . bin2hex(random_bytes(6));
        $this->files[] = $file = dirname(__DIR__, 2) . "/storage/originals/{$hash}.jpg";
        is_dir(dirname($file)) || mkdir(dirname($file), 0775, true);
        file_put_contents($file, 'not a photo');
        $this->db->pdo()->exec("UPDATE images SET file_hash = '{$hash}', original_path = '/storage/originals/{$hash}.jpg' WHERE id = 8765610");
        $payload = json_decode((string) $this->exif(['artist' => 'New', 'write_exif_to_file' => '1'])->getBody(), true);
        self::assertFalse($payload['ok']);
        self::assertTrue($payload['saved']);
        self::assertNotSame('', $payload['error']);
        self::assertSame('New', $this->image()['artist']);
    }

    public function testSearchesUseEachPlaceholderOnce(): void
    {
        foreach ([MediaController::class, CollectionsController::class] as $class) {
            $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());
            self::assertStringContainsString(':q3', $source);
            self::assertDoesNotMatchRegularExpression('/:q\b/', $source, 'native MySQL prepares reject a repeated name');
        }
        $collections = new CollectionsController($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views'));
        $this->db->pdo()->exec("INSERT INTO collections(id, title, slug) VALUES(5, 'C', 'c')");
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin')->withQueryParams(['q' => 'Harbour']);
        $response = $collections->pickerImages($request, new Response(), ['id' => 5]);
        self::assertStringContainsString('8765610', (string) $response->getBody());
    }

    private function texts(): TextsController
    {
        return new class($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views')) extends TextsController {
            protected function ensureSession(): void {}
        };
    }

    private function text(string $key): string|false
    {
        $stmt = $this->db->pdo()->prepare('SELECT text_value FROM frontend_texts WHERE text_key = ?');
        $stmt->execute([$key]);
        return $stmt->fetchColumn();
    }

    public function testGpsPolicyChangeClearsThePageCache(): void
    {
        $pdo = $this->db->pdo();
        $controller = new class($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views')) extends \App\Controllers\Admin\SeoController {
            protected function ensureSession(): void {}
        };
        $controller->save($this->post(['expose_gps' => 'on']), new Response());
        self::assertTrue(SettingsService::boolean((new SettingsService($this->db))->get('seo.expose_gps')));
        $pdo->exec("INSERT INTO page_cache (cache_key, cache_type, data, data_hash, size_bytes, created_at, expires_at) VALUES ('album', 'album', 'GPS', 'test', 3, datetime('now'), datetime('now','+1 hour'))");
        $controller->save($this->post([]), new Response());
        self::assertFalse(SettingsService::boolean((new SettingsService($this->db))->get('seo.expose_gps')));
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM page_cache')->fetchColumn());
    }

    public function testTranslationExportsAndReplacementAreScoped(): void
    {
        $this->db->pdo()->exec("INSERT OR REPLACE INTO frontend_texts(text_key, text_value, context) VALUES
            ('nav.home', 'Casa mia', 'nav'), ('admin.example', 'Editor', 'example')");
        foreach (['frontend', 'admin'] as $scope) {
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/texts/export')->withQueryParams(['scope' => $scope]);
            $json = (string) $this->texts()->export($request, new Response())->getBody();
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($scope, $data['_meta']['type']);
            unset($data['_meta']);
            $keys = array_merge(...array_values($data));
            self::assertSame($scope === 'admin' ? 'Editor' : 'Casa mia', $keys[$scope === 'admin' ? 'admin.example' : 'nav.home']);
            self::assertSame([], array_filter(array_keys($keys), static fn ($k) => str_starts_with($k, 'admin.') !== ($scope === 'admin')));
        }
        $file = $this->files[] = tempnam(sys_get_temp_dir(), 'translations');
        file_put_contents($file, $json);
        $upload = new \Slim\Psr7\UploadedFile($file, 'admin.json', 'application/json', strlen($json));
        $this->texts()->upload($this->post(['scope' => 'frontend', 'mode' => 'replace'])->withUploadedFiles(['json_file' => $upload]), new Response());
        self::assertSame('Casa mia', $this->text('nav.home'));
        self::assertSame('Editor', $this->text('admin.example'));
    }

    public function testCameraSearchFiltersBeforePagination(): void
    {
        $insert = $this->db->pdo()->prepare("INSERT INTO cameras (make, model) VALUES ('Camera_100%', ?)");
        foreach (range(1, 25) as $index) {
            $insert->execute([sprintf('Model %02d', $index)]);
        }
        $catalog = new \App\Services\MetadataCatalog($this->db);
        $page = $catalog->page('cameras', ['search' => 'Camera_100% Model', 'page' => 999]);
        self::assertSame([25, 2, 2], [$page['total'], $page['pages'], $page['page']]);
        self::assertCount(5, $page['items']);
        self::assertSame('Model 21', $page['items'][0]['model']);
        self::assertSame(0, $catalog->page('cameras', ['search' => 'Camera%Model'])['total']);
    }

    public function testLoadingTheDefaultsAddsOnlyWhatIsMissing(): void
    {
        $this->db->pdo()->exec("DELETE FROM frontend_texts; INSERT INTO frontend_texts(text_key, text_value, context) VALUES('nav.home', 'Casa mia', 'nav')");
        $this->texts()->seed($this->post([]), new Response());
        self::assertSame('Casa mia', $this->text('nav.home'));

        $italian = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/storage/translations/it.json'), true);
        $english = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/storage/translations/en.json'), true);
        $checked = 0;
        foreach ($italian as $context => $group) {
            foreach ($context === '_meta' || !is_array($group) ? [] : $group as $key => $value) {
                if ($key !== 'nav.home' && $value !== ($english[$context][$key] ?? $value) && ($stored = $this->text($key)) !== false) {
                    self::assertSame($value, $stored, $key);
                    $checked++;
                }
            }
        }
        self::assertGreaterThan(20, $checked, 'the texts are in the language of the site');
    }

    public function testImportingKeepsCustomisedTextsUnlessAsked(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec("DELETE FROM frontend_texts; INSERT INTO frontend_texts(text_key, text_value, context) VALUES
            ('nav.home', 'Custom', 'nav'), ('admin.flash.error_generic', 'Custom admin', 'admin'), ('my.own', 'Mine', 'general')");
        $import = fn (array $body) => $this->texts()->import($this->post($body + ['language' => 'it']), new Response());

        $import(['scope' => 'frontend']);
        $import(['scope' => 'frontend', 'mode' => 'nonsense']);
        self::assertSame('Custom', $this->text('nav.home'));
        self::assertGreaterThan(100, (int) $pdo->query('SELECT COUNT(*) FROM frontend_texts')->fetchColumn());

        $import(['scope' => 'admin', 'mode' => 'replace']);
        self::assertSame(['Custom', 'Mine'], [$this->text('nav.home'), $this->text('my.own')]);
        self::assertNotSame('Custom admin', $this->text('admin.flash.error_generic'));

        $import(['scope' => 'frontend', 'mode' => 'merge']);
        self::assertNotSame('Custom', $this->text('nav.home'));
        self::assertSame('Mine', $this->text('my.own'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function css(): array
    {
        return [
            'range query' => ['@media (400px <= width < 900px) { a > b { color: red } }', '@media (400px <= width < 900px) { a > b { color: red } }'],
            'pasted tags' => ['<style type="text/css">a{b:c}</style>', 'a{b:c}'],
            'multibyte' => ['a::before{content:"é"}', 'a::before{content:"é"}'],
            'end tag in a string' => ['a{content:"</p>"}', 'a{content:"</p>"}'],
            'already escaped' => ['a{content:"<\/p>"}', 'a{content:"<\/p>"}'],
            'line breaks of a form' => ["a{b:c}\r\nd{e:f}", "a{b:c}\nd{e:f}"],
        ];
    }

    #[DataProvider('css')]
    public function testCustomCssKeepsItsSyntax(string $input, string $expected): void
    {
        self::assertSame($expected, SettingsController::sanitizeCustomCss($input));
    }

    public function testCustomCssNeverClosesItsElement(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader());
        $twig->addExtension(new \App\Extensions\SecurityTwigExtension());
        $blocks = [];
        $views = dirname(__DIR__, 2) . '/app/Views';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($views, FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = (string) file_get_contents((string) $file);
            $printed = preg_match_all('/\{\{-?\s*custom_css\b/', $source);
            $found = preg_match_all('/<style[^>]*>(?:(?!<\/style).)*\{\{ custom_css\|style_text \}\}\s*<\/style>/s', $source, $match);
            self::assertSame($printed, $found, $file . ' prints the custom CSS without its filter');
            array_push($blocks, ...$match[0]);
        }
        self::assertCount(3, $blocks);

        foreach (['</style><script>x</script>', '<</style>/style>', '</sty<!-- -->le >', '<<!-- -->/style>', "</STYLE\n", '</style', '<@import x;/style>'] as $attack) {
            foreach ([$attack, SettingsController::sanitizeCustomCss($attack)] as $stored) {
                foreach ($blocks as $block) {
                    $html = $twig->createTemplate($block)->render(['custom_css' => $stored]);
                    self::assertSame(1, substr_count($html, '</'), $attack);
                    self::assertStringEndsWith('</style>', $html);
                }
            }
        }
        $escaped = 'a{content:"<\/style>"}';
        self::assertStringContainsString($escaped, $twig->createTemplate($blocks[0])->render(['custom_css' => $escaped]), 'saved by an older version');
        self::assertSame(50000, mb_strlen(SettingsController::sanitizeCustomCss(str_repeat('é', 60000))));
    }

    public function testSavingTheCustomCssAgainChangesNothing(): void
    {
        $full = 'a{content:"</span>"}' . str_repeat("\nb{c:d}", 7000);
        $full = substr($full, 0, 49999) . '}';
        self::assertSame($full, SettingsController::sanitizeCustomCss(str_replace("\n", "\r\n", $full)), 'nothing is cut');

        $sheets = [
            '@import url(x.css); a{b:c} d{e:f}',
            '<sty<style>le>a{b:c}', '<!<!-- -->-- x -->a{b:c}',
            'a{behavior: url(x.htc)} b{width: expression(1)} c{background:url(data:x)}',
            str_repeat('a{background:url(data:x)}', 2000),
        ];
        foreach ($sheets as $sheet) {
            $saved = SettingsController::sanitizeCustomCss($sheet);
            self::assertSame($saved, SettingsController::sanitizeCustomCss($saved), substr($sheet, 0, 60));
        }
    }

    public function testASavedCategoryOrderIsConfirmedWhenTheCacheFails(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO categories(id, name, slug, sort_order) VALUES(876562, 'Second', 'second-forms', 9);
            INSERT INTO page_cache(cache_key, cache_type, data, data_hash, size_bytes, created_at, expires_at) VALUES('home', 'home', '{}', 'x', 2, '2020-01-01 00:00:00', '2999-01-01 00:00:00');
            CREATE TRIGGER no_cache BEFORE UPDATE ON page_cache BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $controller = new CategoriesController($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views'));
        foreach (['reorder' => 'tree', 'reorderWordPress' => 'hierarchy'] as $method => $key) {
            $pdo->exec('UPDATE categories SET sort_order = 9');
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin');
            $request->getBody()->write((string) json_encode(['csrf' => 'admin-forms', $key => [['id' => 876562], ['id' => 876561]]]));
            $response = $controller->$method($request, new Response());
            self::assertSame([200, ['ok' => true]], [$response->getStatusCode(), json_decode((string) $response->getBody(), true)], $method);
            self::assertSame([1, 0], array_map(intval(...), $pdo->query('SELECT sort_order FROM categories WHERE id IN (876561, 876562) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
        }
    }

    private function category(array $body, ?string $image = null): void
    {
        $request = $this->post($body + ['name' => 'Fixture', 'slug' => 'fixture-forms']);
        if ($image !== null) {
            $request = $request->withUploadedFiles(['image' => new UploadedFile($image, 'a.jpg', 'image/jpeg', (int) filesize($image), UPLOAD_ERR_OK)]);
        }
        (new class($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views')) extends CategoriesController {
            protected function ensureSession(): void {}
        })->update($request, new Response(), ['id' => 876561]);
    }

    public function testAFailedCategoryUpdateKeepsItsImage(): void
    {
        $path = '/media/categories/forms-test-' . bin2hex(random_bytes(4)) . '.jpg';
        $file = dirname(__DIR__, 2) . '/public' . $path;
        $this->files[] = $file;
        is_dir(dirname($file)) || mkdir(dirname($file), 0775, true);
        file_put_contents($file, 'x');
        $pdo = $this->db->pdo();
        $pdo->exec("UPDATE categories SET image_path = '{$path}' WHERE id = 876561");
        $pdo->exec("INSERT INTO categories(name, slug) VALUES('Other', 'taken')");

        $this->category(['slug' => 'taken', 'remove_image' => '1']);
        self::assertFileExists($file);
        self::assertSame($path, $pdo->query('SELECT image_path FROM categories WHERE id = 876561')->fetchColumn());

        $this->category(['remove_image' => '1']);
        self::assertFileDoesNotExist($file);
        self::assertNull($pdo->query('SELECT image_path FROM categories WHERE id = 876561')->fetchColumn());
    }

    public function testFilterMessagesAreAListTheLayoutCanShow(): void
    {
        $controller = new class($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views')) extends FilterSettingsController {
            protected function ensureSession(): void {}
        };
        $controller->update($this->post([]), new Response());
        $controller->reset($this->post([]), new Response());
        $controller->update($this->post(['csrf' => 'wrong']), new Response());
        self::assertSame(['success', 'success', 'danger'], array_column($_SESSION['flash'], 'type'));
    }

    public function testDefaultsAfterAFailedReadAreNotCached(): void
    {
        $property = new ReflectionProperty(SettingsService::class, 'cache');
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT OR REPLACE INTO settings(key, value, type) VALUES('site.title', '\"Mine\"', 'string')");
        $pdo->exec('ALTER TABLE settings RENAME TO settings_away');
        $property->setValue(null, null);
        self::assertNotSame('Mine', (new SettingsService($this->db))->get('site.title'));
        $pdo->exec('ALTER TABLE settings_away RENAME TO settings');
        $property->setValue(null, null);
        self::assertSame('Mine', (new SettingsService($this->db))->get('site.title'));
    }

    public function testMessagesUsedByTheAdminExistInEveryLanguage(): void
    {
        $root = dirname(__DIR__, 2);
        $keys = [];
        foreach (glob($root . '/app/Controllers/Admin/*.php') ?: [] as $file) {
            preg_match_all("/trans\('(admin\.[a-z0-9_.]+)'/", (string) file_get_contents($file), $found);
            $keys = array_merge($keys, $found[1]);
        }
        foreach (['en', 'it', 'fr'] as $language) {
            $data = json_decode((string) file_get_contents("{$root}/storage/translations/{$language}_admin.json"), true);
            unset($data['_meta']);
            self::assertSame([], array_values(array_diff(array_unique($keys), array_keys(array_merge(...array_values($data))))), $language);
        }
    }

    public function testASavedPresetCanBeImportedAgainButShippedLanguagesAreNotReplaced(): void
    {
        $folder = dirname(__DIR__, 2) . '/storage/translations/';
        $upload = function (string $code, string $home) use ($folder): void {
            $json = (string) json_encode(['_meta' => ['type' => 'frontend', 'code' => $code], 'nav' => ['nav.home' => $home]]);
            $this->files[] = $file = (string) tempnam(sys_get_temp_dir(), 'preset');
            file_put_contents($file, $json);
            $_SESSION['flash'] = [];
            $this->texts()->upload($this->post(['scope' => 'frontend', 'save_file' => '1'])
                ->withUploadedFiles(['json_file' => new UploadedFile($file, 'preset.json', 'application/json', strlen($json))]), new Response());
        };
        $code = 'x' . substr(bin2hex(random_bytes(4)), 0, 4);
        $this->files[] = $preset = $folder . $code . '.json';
        foreach (['First', 'Second'] as $home) {
            $upload($code, $home);
            self::assertNotContains('warning', array_column($_SESSION['flash'], 'type'));
            self::assertSame($home, json_decode((string) file_get_contents($preset), true)['nav']['nav.home']);
        }
        $shipped = md5_file($folder . 'it.json');
        $upload('it', 'Mine');
        self::assertContains('warning', array_column($_SESSION['flash'], 'type'));
        self::assertSame($shipped, md5_file($folder . 'it.json'));
        self::assertSame([], glob($folder . '*.tmp'));
    }

    public function testAnInvalidCanonicalAddressKeepsTheStoredOneAndSavesTheRest(): void
    {
        $controller = new class($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views')) extends \App\Controllers\Admin\SeoController {
            protected function ensureSession(): void {}
        };
        $stored = fn (string $key): string => (string) (new SettingsService($this->db))->get($key, '');
        $controller->save($this->post(['canonical_base_url' => 'https://città.it']), new Response());
        self::assertSame('https://città.it', $stored('seo.canonical_base_url'));
        $_SESSION['flash'] = [];
        $controller->save($this->post(['canonical_base_url' => 'https://example.com/?a=1', 'expose_gps' => 'on']), new Response());
        self::assertSame('https://città.it', $stored('seo.canonical_base_url'));
        self::assertTrue(SettingsService::boolean((new SettingsService($this->db))->get('seo.expose_gps')));
        self::assertContains('warning', array_column($_SESSION['flash'], 'type'));
    }

    public function testTheDefaultLayoutSurvivesAFormWithoutTheField(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(SettingsController::class))->getFileName());
        self::assertMatchesRegularExpression("/array_key_exists\('default_template_id', \\\$data\)\) \{\s+\\\$changes\['gallery\.default_template_id'\]/", $source);
        self::assertSame(1, substr_count($source, "\$changes['gallery.default_template_id']"));
    }

    public function testNoAdminFormIsNestedInAnother(): void
    {
        $views = dirname(__DIR__, 2) . '/app/Views/admin';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($views, FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = (string) preg_replace('/\{#.*?#\}|<script\b.*?<\/script>/s', '', (string) file_get_contents((string) $file));
            $depth = 0;
            preg_match_all('/<(\/?)form\b/', $source, $tags);
            foreach ($tags[1] as $slash) {
                $depth += $slash === '' ? 1 : -1;
                self::assertLessThanOrEqual(1, $depth, $file . ' nests a form: browsers drop the inner one');
            }
        }
    }
}
