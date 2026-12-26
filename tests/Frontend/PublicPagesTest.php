<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/** The public site over HTTP: addresses, cache headers, odd parameters, lists. */
final class PublicPagesTest extends TestCase
{
    private static ?AppSandbox $sandbox = null;

    public static function setUpBeforeClass(): void
    {
        self::$sandbox = AppSandbox::create();
        self::$sandbox->startServer();
        self::$sandbox->installThroughWizard('admin@public.test', 'Public-Test-123!', 'Public Test Site');
        $pdo = self::$sandbox->database();
        $pdo->exec("INSERT INTO categories (id, name, slug) VALUES (50, 'Many', 'many'), (51, 'Api', 'apicat');
            INSERT INTO tags (id, name, slug) VALUES (50, 'Busy', 'busy')");
        $album = $pdo->prepare("INSERT INTO albums (id, title, slug, category_id, is_published, published_at, password_hash, is_nsfw) VALUES (?, ?, ?, ?, 1, '2026-01-01 00:00:00', ?, ?)");
        $tag = $pdo->prepare('INSERT INTO album_tag (album_id, tag_id) VALUES (?, 50)');
        for ($n = 1; $n <= 130; $n++) {
            $album->execute([1000 + $n, "Many $n", "many-$n", 50, null, 0]);
            $tag->execute([1000 + $n]);
        }
        for ($n = 1; $n <= 10; $n++) {
            $album->execute([2000 + $n, "Api $n", "api-$n", 51, $n % 2 ? password_hash('open-' . $n, PASSWORD_BCRYPT, ['cost' => 4]) : null, 0]);
        }
        $pdo->exec("UPDATE albums SET allow_template_switch = 1 WHERE id = 1001");
        $pdo->exec("INSERT INTO images (id, album_id, original_path, file_hash, width, height, mime, sort_order) VALUES
            (6401,1001,'/media/test-a.jpg','hash-a',900,600,'image/jpeg',1),
            (6402,1001,'/media/test-b.jpg','hash-b',900,600,'image/jpeg',2)");
        $pdo->exec("INSERT INTO image_variants (image_id, variant, format, path, width, height, size_bytes) VALUES
            (6401,'sm','jpg','/media/test-a.jpg',900,600,1),
            (6402,'sm','jpg','/media/test-b.jpg',900,600,1)");
        $album->execute([3000, 'Adults', 'adults', 1, null, 1]);
        $pdo->exec("INSERT INTO settings (`key`, `value`, `type`) VALUES ('license.slug', '\"licenza\"', 'string')
            ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`");
        $pdo->exec("INSERT INTO settings (`key`, `value`, `type`) VALUES ('galleries.slug', '\"portfolio\"', 'string'), ('privacy.slug', '\"admin\"', 'string'),
            ('about.slug', '\"chi-sono\"', 'string'), ('cookie.slug', '\"biscotti\"', 'string')
            ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`");
        self::clearCaches();
    }

    public static function tearDownAfterClass(): void
    {
        self::$sandbox?->destroy();
        self::$sandbox = null;
    }

    public function testArchivePagesKeepTheFilterAndCoverEveryAlbumOnce(): void
    {
        $seen = [];
        $pageSize = App\Services\PageCacheService::GALLERIES_PER_PAGE;
        $pages = (int) ceil(130 / $pageSize);
        for ($page = 1; $page <= $pages; $page++) {
            $result = self::get('/portfolio?category[]=50&page=' . $page);
            self::assertSame(200, $result['status']);
            $dom = new DOMDocument();
            @$dom->loadHTML($result['body']);
            $xpath = new DOMXPath($dom);
            $ids = $xpath->query('//*[@id="galleries-grid"]//article/@data-album-id');
            self::assertLessThanOrEqual($pageSize, $ids->length);
            foreach ($ids as $id) {
                $seen[] = (int) $id->value;
            }
            if ($page < $pages) {
                $href = $xpath->evaluate('string(//*[@id="gallery-pages"]/a[@rel="next"]/@href)');
                parse_str((string) parse_url($href, PHP_URL_QUERY), $params);
                self::assertSame(['50'], $params['category']);
                self::assertSame((string) ($page + 1), $params['page']);
            }
        }
        sort($seen);
        self::assertSame(range(1001, 1130), $seen);
        self::assertSame(404, self::get('/portfolio?page=999')['status']);
        $json = json_decode(self::get('/galleries/filter?category[]=50&paginate=1')['body'], true);
        self::assertCount($pageSize, $json['albums']);
        self::assertSame(130, $json['total']);
    }

    public function testStaticAlbumHeadersDoNotRepeatTheGalleryPhotos(): void
    {
        foreach (['classic', 'custom_atlas-editorial', 'custom_quiet-stack'] as $edition) {
            $page = self::get('/album/many-1?page_template=' . $edition);
            self::assertSame(200, $page['status']);
            self::assertStringContainsString('data-edition="' . str_replace('custom_', '', $edition) . '"', $page['body']);
            self::assertStringNotContainsString('data-frame=', $page['body']);
            self::assertStringNotContainsString('album-preview-', $page['body']);
            preg_match_all('/data-image-id="(\d+)"/', $page['body'], $photos);
            self::assertSame(['6401', '6402'], $photos[1], $edition);
        }
    }

    public function testAlbumIntroductionAndEquipmentRespectVisibilitySettings(): void
    {
        $pdo = self::$sandbox->database();
        $pdo->exec("UPDATE albums SET show_equipment = 1, show_date = 1, shoot_date = '2023-08-20',
            excerpt = 'Morning light', body = '<p>On the street</p>', custom_cameras = 'Leica M6',
            custom_lenses = 'Summicron', custom_films = 'Portra', custom_developers = 'C-41',
            custom_labs = 'Film Lab' WHERE id = 1003");
        $pdo->exec("INSERT INTO custom_field_types (id, name, label, show_in_gallery) VALUES
            (900, 'lighting', 'Lighting', 1), (901, 'internal', 'Internal', 0)");
        $pdo->exec("INSERT INTO album_custom_fields (album_id, field_type_id, custom_value) VALUES
            (1003, 900, 'Window light'), (1003, 901, 'Private note')");
        self::clearCaches();
        $page = self::get('/album/many-3');
        self::assertSame(200, $page['status']);
        $doc = new DOMDocument();
        @$doc->loadHTML($page['body']);
        $xpath = new DOMXPath($doc);
        self::assertCount(1, $xpath->query('//time[@datetime="2023-08-20"]/i'));
        self::assertCount(1, $xpath->query('//header//p[normalize-space(.)="On the street"]'));
        $equipment = '//section[@data-gsap="equipment"]/table[@aria-labelledby="album-equipment"]';
        self::assertCount(1, $xpath->query($equipment));
        self::assertCount(6, $xpath->query($equipment . '/tbody/tr[th[@scope="row"]/span/i and td]'));
        self::assertSame('Leica M6', $xpath->evaluate('normalize-space(' . $equipment . '/tbody/tr[1]/td)'));
        self::assertCount(0, $xpath->query('//details//*[@data-gsap="equipment"]'));
        self::assertStringContainsString('Window light', $page['body']);
        self::assertStringNotContainsString('Private note', $page['body']);

        $pdo->exec('UPDATE albums SET show_equipment = 0, show_date = 0 WHERE id = 1003');
        self::clearCaches();
        $hidden = self::get('/album/many-3');
        self::assertSame(200, $hidden['status']);
        self::assertStringNotContainsString('data-gsap="equipment"', $hidden['body']);
        self::assertStringNotContainsString('datetime="2023-08-20"', $hidden['body']);
        self::assertStringNotContainsString('Window light', $hidden['body']);
    }

    public function testLockedAlbumRejectsVisitorLayoutChangesAcrossRoutes(): void
    {
        $pdo = self::$sandbox->database();
        $pdo->exec("UPDATE albums SET template_id = 6, album_page_template = 'hero', allow_template_switch = 0 WHERE id = 1002");
        self::clearCaches();
        foreach (['', '?template=3', '?page_template=classic&template=3'] as $query) {
            $result = self::get('/album/many-2' . $query);
            self::assertSame(200, $result['status']);
            self::assertStringContainsString('data-edition="hero"', $result['body']);
            self::assertStringContainsString('data-layout="creative_layout"', $result['body']);
            self::assertStringNotContainsString('id="template-switcher"', $result['body']);
        }
        foreach (['/api/album/many-2/template?template=3', '/api/gallery/template?album=many-2&template=3&series=1',
            '/api/gallery/template?album=1002&template=3'] as $path) {
            self::assertSame(403, self::get($path)['status'], $path);
        }
        $legacy = self::get('/gallery?album=1002&template=3');
        self::assertSame(302, $legacy['status']);
        self::assertSame('/album/many-2', $legacy['headers']['location']);
    }

    public function testInteractiveAlbumOpenersShareThePhotosWithTheGrid(): void
    {
        foreach (['hero', 'custom_panel-notes', 'custom_cover-rail', 'custom_minimal-album-page'] as $page) {
            $result = self::get('/album/many-1?page_template=' . $page);
            self::assertSame(200, $result['status']);
            $dom = new DOMDocument();
            @$dom->loadHTML($result['body']);
            $xpath = new DOMXPath($dom);
            self::assertSame(1, $xpath->query('//main//*[@data-frame]//img')->length, $page);
            self::assertSame(1, $xpath->query('//*[@id="images-gallery"]//img')->length, $page);
            self::assertSame(2, $xpath->query('//*[@id="images-gallery"]//a[@data-image-id]')->length, $page);
            self::assertSame(0, $xpath->query('//*[@id="images-gallery"]//a[@data-image-id="6401"]//img')->length, $page);
        }
    }

    public function testPagePreviewsAreIndependentOfPublishedPagesAndPhotoLayouts(): void
    {
        $album = '/album/many-1';
        self::assertStringContainsString('data-edition="classic"', self::get($album)['body']);
        $series = self::get($album . '?template=3')['body'];
        self::assertSame(1, preg_match('/data-view="([^"]+)"/', $series, $view));
        foreach (['hero', 'magazine', 'custom_signal-stack'] as $edition) {
            $preview = self::get($album . '?page_template=' . $edition . '&home_template=bento&template=3');
            self::assertSame(200, $preview['status']);
            self::assertPrivate($preview, $edition);
            self::assertStringContainsString('data-edition="' . str_replace('custom_', '', $edition) . '"', $preview['body']);
            self::assertStringContainsString($view[0], $preview['body']);
            self::assertStringContainsString('href="/?template=bento"', $preview['body']);
            self::assertStringContainsString('noindex', $preview['headers']['x-robots-tag']);
        }
        foreach (['', '?page_template[]=hero', '?page_template=not-a-template'] as $suffix) {
            $published = self::get($album . $suffix);
            self::assertStringContainsString('data-edition="classic"', $published['body']);
            self::assertStringNotContainsString('href="/?template=bento"', $published['body']);
        }
        $preview = self::get('/portfolio?page_template=mosaic');
        self::assertPrivate($preview, 'mosaic');
        self::assertStringContainsString('data-archive="mosaic"', $preview['body']);
        self::assertStringContainsString('page_template=mosaic&amp;page=2', $preview['body']);
        self::assertStringContainsString('data-archive="classic"', self::get('/portfolio')['body']);
    }

    public function testEveryGalleryIndexRendersPageNavigation(): void
    {
        $pdo = self::$sandbox->database();
        $set = $pdo->prepare("INSERT INTO settings (key, value, type) VALUES ('galleries.template', ?, 'string')
            ON CONFLICT(key) DO UPDATE SET value = excluded.value");
        try {
            foreach (App\Controllers\Frontend\GalleriesController::PAGE_TEMPLATES as $slug => $file) {
                $set->execute([json_encode($slug)]);
                self::clearCaches();
                $response = self::get('/portfolio?page=2');
                self::assertSame(200, $response['status'], $slug);
                self::assertStringContainsString('id="gallery-pages"', $response['body'], $slug);
                self::assertStringContainsString('href="?page=3"', $response['body'], $slug);
            }
        } finally {
            $set->execute(['"classic"']);
            self::clearCaches();
        }
    }

    public function testArchiveFilterUsesTheRequestedPresentationAndKeepsTheSearchApiSmall(): void
    {
        $base = '/galleries/filter?category[]=50&paginate=1';
        foreach (array_keys(App\Controllers\Frontend\GalleriesController::PAGE_TEMPLATES) as $slug) {
            $response = self::get($base . '&archive=' . $slug);
            self::assertPrivate($response, $slug);
            $result = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(count($result['albums']), substr_count($result['html'], 'data-album-id='), $slug);
            self::assertStringContainsString('href="/album/many-', $result['html'], $slug);
            self::assertStringNotContainsString('password_hash', $response['body']);
        }
        foreach ([$base, $base . '&archive=unknown', '/galleries/filter?limit=1&archive=classic'] as $path) {
            self::assertArrayNotHasKey('html', json_decode(self::get($path)['body'], true, 512, JSON_THROW_ON_ERROR));
        }
    }

    protected function setUp(): void
    {
        self::$sandbox->forgetCookies();
    }

    private static function clearCaches(): void
    {
        // Direct fixture writes bypass the admin controller's page invalidation.
        self::$sandbox->database()->exec('DELETE FROM page_cache');
        foreach (['storage/tmp', 'storage/cache'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$sandbox->root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile() && $file->getFilename() !== '.installed') {
                    unlink($file->getPathname());
                }
            }
        }
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private static function get(string $path): array
    {
        return self::$sandbox->request($path);
    }

    /** @param array{headers: array<string, string>} $response */
    private static function assertPrivate(array $response, string $what): void
    {
        self::assertStringContainsString('no-store', $response['headers']['cache-control'] ?? '', $what);
        self::assertStringContainsString('private', $response['headers']['cache-control'] ?? '', $what);
        self::assertSame('0', $response['headers']['expires'] ?? '', $what);
    }

    private static function canonical(string $html): string
    {
        return preg_match('/<link rel="canonical" href="([^"]+)"/', $html, $m) ? (string) parse_url(html_entity_decode($m[1]), PHP_URL_PATH) . (($q = parse_url(html_entity_decode($m[1]), PHP_URL_QUERY)) ? '?' . $q : '') : '';
    }

    public function testCustomAndDefaultPageAddresses(): void
    {
        foreach (['/chi-sono' => '/about', '/portfolio' => '/galleries', '/licenza' => '/license', '/biscotti' => '/cookie-policy'] as $custom => $default) {
            foreach ([$custom, $default] as $path) {
                $page = self::get($path);
                self::assertSame(200, $page['status'], $path);
                self::assertSame($custom, self::canonical($page['body']), $path);
            }
        }
        // "admin" is not available: the default address stays the only one.
        $privacy = self::get('/privacy-policy');
        self::assertSame(200, $privacy['status']);
        self::assertSame('/privacy-policy', self::canonical($privacy['body']));
        self::assertSame(302, self::get('/admin')['status']);
        // Served again with the route cache warm.
        self::assertSame(200, self::get('/portfolio')['status']);
        self::assertNotSame(404, self::$sandbox->request('/chi-sono/contact', ['name' => 'x'])['status']);
    }

    public function testVisitorCanReachLoginFromTheFooterAndGatedAlbum(): void
    {
        self::$sandbox->forgetCookies();
        foreach (['/', '/?template=modern', '/?template=snap', '/portfolio', '/album/adults'] as $path) {
            $page = self::get($path);
            self::assertSame(200, $page['status'], $path);
            $dom = new DOMDocument();
            @$dom->loadHTML($page['body']);
            $xpath = new DOMXPath($dom);
            self::assertSame(1, $xpath->query('//footer//a[@href="/admin/login"]')->length, $path);
            self::assertSame(0, $xpath->query('//header//a[@href="/admin/login"]')->length, $path);
        }
        $gate = self::get('/album/adults')['body'];
        self::assertStringContainsString('id="access-album">Adults</h1>', $gate);
        self::assertStringContainsString('action="/album/adults/nsfw-confirm"', $gate);
        self::assertStringContainsString('id="nsfw_confirmed" required', $gate);
    }

    public function testGatePagesAreNeitherStoredNorIndexed(): void
    {
        foreach (['/gallery?album=api-1', '/gallery?album=adults', '/album/api-1', '/album/adults'] as $path) {
            self::$sandbox->forgetCookies();
            $page = self::get($path);
            self::assertSame(200, $page['status'], $path);
            self::assertPrivate($page, $path);
            self::assertMatchesRegularExpression('/<meta name="robots" content="noindex/', $page['body'], $path);
        }
    }

    public function testVisitorDependentAnswersAreNeverStored(): void
    {
        $filter = self::get('/galleries/filter?limit=1');
        self::assertSame(200, $filter['status']);
        self::assertPrivate($filter, 'filter');
        $about = self::get('/about');
        self::assertArrayHasKey('set-cookie', $about['headers']);
        self::assertPrivate($about, 'page with a form and a new session');
        // Same visitor, session cookie now present: ordinary pages carry no token.
        $again = self::get('/category/many');
        self::assertStringStartsWith('public', $again['headers']['cache-control']);
        self::assertArrayNotHasKey('x-csrf-token', $again['headers']);
        self::assertArrayNotHasKey('set-cookie', $again['headers']);
    }

    public function testRenderedHomeIsStillServedFromTheCacheToCookielessVisitors(): void
    {
        self::get('/');
        self::get('/');
        $hit = self::get('/');
        self::assertSame('hit', $hit['headers']['x-cimaise-cache'] ?? '');
        self::assertStringStartsWith('public', $hit['headers']['cache-control']);
        self::assertArrayNotHasKey('set-cookie', $hit['headers']);
    }

    public function testFeedsAreCachedBriefly(): void
    {
        self::assertSame('public, max-age=900', self::get('/feed.xml')['headers']['cache-control']);
        self::assertSame('public, max-age=900', self::get('/feed/atom')['headers']['cache-control']);
    }

    public function testMalformedParametersNeverBreakAPage(): void
    {
        $values = ['[]=x', '[a][b]=x', '=%FF', '=%C3%28', '=a%00b', '=99999999999999999999'];
        $addresses = [
            '/' => ['template'], '/api/home/gallery' => ['exclude', 'excludeAlbums', 'limit', 'mode'],
            '/galleries' => ['search', 'sort', 'category', 'tags', 'year'],
            '/galleries/filter' => ['search', 'sort', 'category', 'tags', 'year', 'limit'],
            '/search' => ['q', 'search', 'page'], '/api/albums' => ['category', 'tag', 'sort', 'page', 'per_page'],
            '/api/album/1001/images' => ['process', 'camera', 'page', 'per_page'],
            '/gallery' => ['album', 'template', 'error'], '/api/gallery/template' => ['album', 'template'],
            '/album/many-1' => ['template'], '/album/api-1' => ['error'], '/category/many' => ['page'], '/tag/busy' => ['page'],
        ];
        foreach ($addresses as $path => $names) {
            foreach ($names as $name) {
                foreach ($values as $value) {
                    // The limits on these addresses are not what is tested here.
                    array_map(unlink(...), glob(self::$sandbox->root . '/storage/rate_limits/*.json') ?: []);
                    $response = self::get($path . '?' . $name . $value);
                    self::assertContains($response['status'], [200, 400, 404], "$path?$name$value");
                    self::assertDoesNotMatchRegularExpression('/(Warning|Deprecated|Fatal error)<\/b>/', $response['body'], "$path?$name$value");
                }
            }
        }
        foreach (['/category/%FF', '/tag/%FF', '/album/%FF', '/collection/%FF'] as $path) {
            self::assertSame(404, self::get($path)['status'], $path);
        }
        $filter = json_decode(self::get('/galleries/filter?category[]=50&limit=2')['body'], true);
        self::assertCount(2, $filter['albums'], 'real multi-choice arrays keep working');
    }

    public function testAlbumsApiPagesAreFullAndDoNotCountLockedAlbums(): void
    {
        $slugs = [];
        foreach ([1, 2, 3] as $page) {
            $data = json_decode(self::get("/api/albums?category=apicat&per_page=2&page=$page")['body'], true);
            self::assertSame(5, $data['pagination']['total']);
            self::assertSame(3, $data['pagination']['pages']);
            self::assertSame($page < 3, $data['pagination']['has_next']);
            preg_match_all('#/album/(api-\d+)"#', $data['itemsHtml'], $m);
            $found = array_values(array_unique($m[1]));
            self::assertCount($page < 3 ? 2 : 1, $found);
            $slugs = [...$slugs, ...$found];
        }
        sort($slugs);
        self::assertSame(['api-10', 'api-2', 'api-4', 'api-6', 'api-8'], $slugs);

        // Unlocked by this visitor: now it counts.
        preg_match('/name="csrf" value="([a-f0-9]{64})"/', self::get('/album/api-1')['body'], $token);
        $unlock = self::$sandbox->request('/album/api-1/unlock', ['csrf' => $token[1] ?? '', 'password' => 'open-1']);
        self::assertSame(302, $unlock['status']);
        $api = self::get('/api/albums?category=apicat');
        self::assertSame(6, json_decode($api['body'], true)['pagination']['total']);
        self::assertPrivate($api, 'depends on the unlocked album');
        self::assertPrivate(self::get('/album/api-1'), 'unlocked album page');
    }

    public function testCategoryAndTagListsArePagedWithoutLosingAlbums(): void
    {
        foreach (['/category/many', '/tag/busy'] as $path) {
            $seen = [];
            foreach ([1 => 60, 2 => 60, 3 => 10] as $page => $expected) {
                foreach (['built', 'cached'] as $run) {
                    $html = self::get($path . ($page > 1 ? "?page=$page" : ''));
                    self::assertSame(200, $html['status'], "$path $page $run");
                    preg_match_all('#/album/(many-\d+)"#', $html['body'], $m);
                    self::assertCount($expected, array_unique($m[1]), "$path $page $run");
                    self::assertSame($path . ($page > 1 ? "?page=$page" : ''), self::canonical($html['body']));
                    self::assertSame($page > 1, str_contains($html['body'], 'rel="prev"'), "$path $page: previous link");
                    self::assertSame($page < 3, str_contains($html['body'], "$path?page=" . ($page + 1) . '"'), "$path $page: next link");
                }
                $seen = [...$seen, ...array_unique($m[1])];
            }
            self::assertCount(130, array_unique($seen), $path);
            self::assertSame(404, self::get("$path?page=4")['status']);
        }
    }

    public function testMissingCategoryShowsTheNotFoundPage(): void
    {
        $missing = self::get('/category/nope');
        self::assertSame(404, $missing['status']);
        self::assertStringContainsString('</html>', $missing['body']);
        self::assertSame(strlen($missing['body']) > 1000, strlen(self::get('/tag/nope')['body']) > 1000);
    }

    public function testHeroLayoutUsesTheChosenCover(): void
    {
        $pdo = self::$sandbox->database();
        $pdo->exec("INSERT INTO albums (id, title, slug, category_id, is_published, album_page_template, cover_image_id) VALUES (4000, 'Hero', 'hero', 1, 1, 'hero', 4002);
            INSERT INTO images (id, album_id, original_path, file_hash, width, height, mime, sort_order) VALUES
                (4001, 4000, 'storage/originals/a.jpg', 'h4001', 900, 600, 'image/jpeg', 1), (4002, 4000, 'storage/originals/b.jpg', 'h4002', 900, 600, 'image/jpeg', 2);
            INSERT INTO image_variants (image_id, variant, format, path, width, height, size_bytes) VALUES
                (4001, 'lg', 'jpg', '/media/4001_lg.jpg', 900, 600, 1), (4002, 'lg', 'jpg', '/media/4002_lg.jpg', 900, 600, 1),
                (4002, 'blur', 'jpg', '/media/4002_blur.jpg', 5000, 600, 1), (4002, 'lg', 'jxl', '/media/4002_lg.jxl', 900, 600, 1)");
        foreach (['built', 'cached'] as $run) {
            $html = self::get('/album/hero')['body'];
            preg_match('#<img src="([^"]*)"[^>]*data-hero-image#', $html, $hero);
            self::assertSame('/media/4002_lg.jpg', $hero[1] ?? '', $run);
        }
    }

    public function testInlinePlaceholderIsReadFromThePublicFolder(): void
    {
        file_put_contents(self::$sandbox->root . '/public/media/77_lqip.jpg', 'tiny');
        [$code, $out] = self::$sandbox->php(<<<'PHP'
            $c = (new ReflectionClass(App\Controllers\Frontend\PageController::class))->newInstanceWithoutConstructor();
            echo (new ReflectionMethod($c, 'generateLQIPDataUri'))->invoke($c, '/media/77_lqip.jpg');
            PHP);
        self::assertSame(0, $code, $out);
        self::assertSame('data:image/jpeg;base64,' . base64_encode('tiny'), $out);
    }

    /** Real concurrency is covered by ParallelAttemptsTest; this is the wiring. */
    public function testWrongPasswordsStopAtTheLimitAndASuccessForgivesThem(): void
    {
        array_map(unlink(...), glob(self::$sandbox->root . '/storage/rate_limits/*.json') ?: []);
        $statuses = [];
        foreach (['wrong', 'wrong', 'wrong', 'wrong', 'Public-Test-123!', 'wrong', 'wrong', 'wrong', 'wrong', 'wrong', 'Public-Test-123!'] as $password) {
            self::$sandbox->forgetCookies();
            preg_match('/name="csrf" value="([a-f0-9]{64})"/', self::get('/admin/login')['body'], $token);
            $statuses[] = self::$sandbox->request('/admin/login', ['csrf' => $token[1] ?? '', 'email' => 'admin@public.test', 'password' => $password])['status'];
        }
        self::assertSame([200, 200, 200, 200, 302, 200, 200, 200, 200, 200, 429], $statuses);
    }

    public function testPhotoLabelsAreShownBelowThePhoto(): void
    {
        $pdo = self::$sandbox->database();
        $pdo->exec("UPDATE images SET caption = 'Harbour' WHERE id = 6402");
        $id = $pdo->query("SELECT id FROM templates WHERE slug = 'masonry-portfolio'")->fetchColumn();
        self::clearCaches();
        $html = self::get('/album/many-1?template=' . $id)['body'];
        self::assertStringContainsString('data-photo-model="masonry-portfolio"', $html);
        self::assertStringContainsString('class="series-legend"', $html);
        self::assertStringNotContainsString('class="series-overlay"', $html);
    }
}
