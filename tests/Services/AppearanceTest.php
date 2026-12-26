<?php
declare(strict_types=1);

use App\Services\Appearance;
use App\Services\SettingsService;
use App\Support\Database;
use PHPUnit\Framework\TestCase;

final class AppearanceTest extends TestCase
{
    private SettingsService $settings;
    private Closure $restoreCache;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Support/TempQueryCache.php';
        $this->restoreCache = TempQueryCache::install();
        $db = new Database(database: ':memory:', isSqlite: true);
        $db->pdo()->exec(file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        $this->settings = new SettingsService($db);
        // The in-memory settings outlive a test: drop the ones an earlier test left.
        $this->settings->clearCache();
    }

    protected function tearDown(): void
    {
        $this->settings->clearCache();
        ($this->restoreCache)();
    }

    public function testAllBuiltInModelsAcceptTheirSpecificOptions(): void
    {
        $families = array_intersect_key(Appearance::MODELS, array_flip(['home','archive','page','photo']));
        self::assertSame([12,11,10,15], array_values(array_map('count', $families)));
        foreach ($families as $family => $models) {
            foreach ($models as $model => $keys) {
                $fields = Appearance::fields($family, $model);
                $sample = isset($fields['gapMobile']) ? ['gapMobile'=>'0'] : [];
                foreach (explode(' ', $keys) as $key) {
                    $sample[$key] = $fields[$key][0];
                }
                $saved = Appearance::patch(['future'=>false], $sample, $fields);
                self::assertFalse($saved['future']);
                if (isset($fields['gapMobile'])) {
                    self::assertSame(0, $saved['gapMobile']);
                    self::assertArrayNotHasKey('gapMobile', Appearance::patch($saved, ['gapMobile'=>''], $fields));
                }
            }
        }
    }

    public function testProfilesAndExplicitHomeChoice(): void
    {
        $look = new Appearance($this->settings);
        self::assertSame('albums', Appearance::homeMode($this->settings,'filmstrip'));
        $this->settings->set('appearance.profile', 'legacy');
        self::assertSame('photos', Appearance::homeMode($this->settings,'filmstrip'));
        self::assertSame('hover', $look->resolve('home','filmstrip')['title']);
        self::assertSame('overlay', $look->resolve('archive','contact-sheet')['position']);
        $this->settings->setMany(['home.content_mode'=>'albums','appearance.home.split'=>['content'=>'photos']]);
        self::assertSame('albums', Appearance::homeMode($this->settings,'filmstrip'));
        self::assertSame('photos', Appearance::homeMode($this->settings,'split'));
    }

    public function testAlbumPreviewIsIsolatedAndSiteVetoWins(): void
    {
        $this->settings->setMany([
            'appearance.site'=>['hideNumbers'=>'on','hideCounters'=>'on','spacing'=>'compact'],
            'appearance.photo'=>['gap'=>17],
            'appearance.photo.quiet-masonry'=>['gap'=>22,'numbers'=>'index'],
            'appearance.album.8.photo.quiet-masonry'=>['gap'=>0,'lightboxCounter'=>'on'],
        ]);
        $draft = new Appearance($this->settings, ['scope'=>'album.8.photo.quiet-masonry','values'=>['gap'=>31]]);
        $saved = (new Appearance($this->settings))->resolve('photo','quiet-masonry',8);
        self::assertSame(0, $saved['gap']);
        self::assertSame('off', $saved['numbers']);
        self::assertSame('off', $saved['lightboxCounter']);
        self::assertSame(31, $draft->resolve('photo','quiet-masonry',8)['gap']);
        self::assertSame(22, $draft->resolve('photo','quiet-masonry',9)['gap']);
        self::assertSame(17, $draft->resolve('photo','mono-grid',8)['gap']);
        self::assertSame(8, $draft->resolve('page','classic',8)['gap']);
    }

    public function testInvalidInputCannotBecomeInlineCss(): void
    {
        $fields = Appearance::fields('home','filmstrip');
        foreach ([['height'=>-1],['gap'=>101],['title'=>[]],['title'=>'hover"'],['unknown'=>'on'],['gap'=>'1px']] as $input) {
            try {
                Appearance::patch([], $input, $fields);
                self::fail('Invalid appearance accepted');
            } catch (InvalidArgumentException $exception) {
                self::assertContains($exception->getMessage(), ['field','range','choice']);
            }
        }
    }

    public function testArchiveOrderKeepsOldSitesAndFollowsTheYearHeadings(): void
    {
        self::assertSame('series', Appearance::archiveSort($this->settings, 'classic'));
        $this->settings->set('appearance.profile', 'legacy');
        self::assertSame('published_desc', Appearance::archiveSort($this->settings, 'classic'));
        self::assertSame('shoot_date_desc', Appearance::archiveSort($this->settings, 'chronicle'));
        $this->settings->set('appearance.archive.chronicle', ['dateSource' => 'published']);
        self::assertSame('published_desc', Appearance::archiveSort($this->settings, 'chronicle'));
    }

    public function testLegacyHomeKeepsTheAlbumTitleAsLabel(): void
    {
        $this->settings->set('appearance.profile', 'legacy');
        self::assertArrayNotHasKey('source', (new Appearance($this->settings))->resolve('home', 'justified'));
    }

    public function testEditorStartsFromTheAlbumAndListsDrafts(): void
    {
        $db = new Database(database: ':memory:', isSqlite: true);
        $db->pdo()->exec(file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        $photo = (int) $db->query("SELECT id FROM templates WHERE slug = 'masonry-full'")->fetchColumn();
        $db->pdo()->exec("INSERT INTO albums(id,title,slug,category_id,is_published,album_page_template,template_id) VALUES
            (7,'Public','public',1,1,NULL,NULL), (8,'Draft','draft',1,0,'hero',$photo)");
        $seen = [];
        $twig = $this->createStub(Slim\Views\Twig::class);
        $twig->method('render')->willReturnCallback(static function ($response, $template, $data) use (&$seen) {
            $seen = $data;
            return $response;
        });
        $session = $_SESSION ?? [];
        $_SESSION = ['admin_role' => 'admin'];
        try {
            $controller = new App\Controllers\Admin\AppearanceController($db, $twig);
            foreach (['page' => 'hero', 'photo' => 'masonry-full'] as $family => $model) {
                $request = (new Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/admin/appearance')
                    ->withQueryParams(['family' => $family, 'album' => '8', 'local' => '1']);
                $controller->editor($request, new Slim\Psr7\Response());
                self::assertSame($model, $seen['model']);
                self::assertTrue($seen['local']);
                self::assertSame(8, $seen['selected']);
                self::assertArrayHasKey($seen['saved_preview'], $_SESSION['ap_previews']);
                self::assertSame([8, 7], array_map(intval(...), array_column($seen['albums'], 'id')));
            }
        } finally {
            $_SESSION = $session;
        }
    }
}
