<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/TempQueryCache.php';

use App\Controllers\Admin\AlbumsController;
use App\Services\CustomFieldService;
use App\Services\ImageAttachmentService;
use App\Services\SettingsService;
use App\Support\Database;
use App\Support\Hooks;
use App\Support\Str;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;

/** What the album form keeps when a value or the schema is not as expected. */
final class AlbumSavingTest extends TestCase
{
    private Database $db;
    private Closure $restoreCache;
    private mixed $settingsSnapshot;
    private array $session;
    private string $scriptName;

    protected function setUp(): void
    {
        $this->restoreCache = TempQueryCache::install();
        $this->session = $_SESSION ?? [];
        $this->scriptName = $_SERVER['SCRIPT_NAME'];
        $_SESSION = ['csrf' => 'album-saving'];
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $property = new ReflectionProperty(SettingsService::class, 'cache');
        $this->settingsSnapshot = $property->getValue();
        $this->db = new Database(database: ':memory:', isSqlite: true);
        $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        $settings = new SettingsService($this->db);
        $property->setValue(null, array_replace($settings->defaults(), [
            'cache.auto_warm' => false, 'cache.storage_backend' => 'database', 'seo.sitemap_enabled' => false,
        ]));
        $this->db->pdo()->exec("INSERT INTO categories(id, name, slug) VALUES(876551, 'Fixture', 'fixture-saving')");
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(SettingsService::class, 'cache'))->setValue(null, $this->settingsSnapshot);
        ($this->restoreCache)();
        $_SESSION = $this->session;
        $_SERVER['SCRIPT_NAME'] = $this->scriptName;
    }

    private function controller(): AlbumsController
    {
        return new class($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views')) extends AlbumsController {
            protected function ensureSession(): void {}
        };
    }

    private function request(array $body): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/admin/albums')
            ->withParsedBody($body + ['csrf' => 'album-saving', 'category_id' => '876551']);
    }

    private function create(array $body): array
    {
        $this->controller()->store($this->request($body), new Response());
        return $this->album((int) $this->db->pdo()->query('SELECT MAX(id) FROM albums')->fetchColumn());
    }

    private function update(int $id, array $body): array
    {
        $this->controller()->update($this->request($body), new Response(), ['id' => $id]);
        return $this->album($id);
    }

    private function album(int $id): array
    {
        return $this->db->pdo()->query("SELECT * FROM albums WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function testAnOverlongFieldCostsOnlyItself(): void
    {
        $album = $this->create(['title' => 'Long', 'seo_title' => 'Kept']);
        $_SESSION['flash'] = [];
        $saved = $this->update((int) $album['id'], [
            'title' => 'Renamed', 'seo_title' => str_repeat('é', 256), 'og_title' => str_repeat('é', 255),
            'custom_cameras' => 'Leica', 'canonical_url' => 'https://example.com/a',
        ]);
        self::assertSame(['Renamed', 'Kept', 'Leica', 'https://example.com/a'], [$saved['title'], $saved['seo_title'], $saved['custom_cameras'], $saved['canonical_url']]);
        self::assertSame(255, mb_strlen($saved['og_title']));
        self::assertSame(['warning', 'success'], array_column($_SESSION['flash'], 'type'));

        self::assertSame(200, mb_strlen($this->create(['title' => str_repeat('ж', 300)])['title']));
    }

    public function testOnlyAMissingColumnUsesTheShorterStatement(): void
    {
        $album = $this->create(['title' => 'Schema']);
        $this->db->pdo()->exec("CREATE TRIGGER refuse BEFORE UPDATE OF seo_title ON albums BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $_SESSION['flash'] = [];
        self::assertSame('Schema', $this->update((int) $album['id'], ['title' => 'Half saved'])['title']);
        self::assertSame(['danger'], array_column($_SESSION['flash'], 'type'));
        $this->db->pdo()->exec('DROP TRIGGER refuse');

        $this->db->pdo()->exec('ALTER TABLE albums DROP COLUMN custom_labs');
        $saved = $this->update((int) $album['id'], ['title' => 'Old schema', 'seo_title' => 'SEO', 'is_nsfw' => '1']);
        self::assertSame(['Old schema', 'SEO', 1], [$saved['title'], $saved['seo_title'], (int) $saved['is_nsfw']]);
        self::assertSame('Created', $this->create(['title' => 'Created'])['title']);
    }

    public function testTitlesWithoutLatinLettersGetAnAddress(): void
    {
        $first = $this->create(['title' => '東京'])['slug'];
        $second = $this->create(['title' => '東京'])['slug'];
        self::assertMatchesRegularExpression('/^[a-z0-9-]+$/', $first);
        self::assertNotSame($first, $second);
        self::assertMatchesRegularExpression('/^album-[0-9a-f]{8}$/', $this->create(['title' => '***'])['slug']);
        self::assertSame('hello-world', Str::slugOr('Hello World', 'album'));
        self::assertLessThanOrEqual(220, strlen($this->create(['title' => str_repeat('щ', 200)])['slug']));
    }

    public function testEmptyAddressesOfOlderAlbumsAreRepaired(): void
    {
        $id = (int) $this->create(['title' => 'Old'])['id'];
        $this->db->pdo()->exec("UPDATE albums SET slug = '', title = '***' WHERE id = {$id}");
        $repair = new ReflectionMethod(AlbumsController::class, 'repairEmptySlugs');
        $repair->invoke($this->controller());
        $slug = $this->album($id)['slug'];
        self::assertStringStartsWith('album-', $slug);
        $repair->invoke($this->controller());
        self::assertSame($slug, $this->album($id)['slug']);

        foreach (['trip', "trip-{$id}", 'trip-2'] as $taken) {
            $this->create(['title' => 'Other', 'slug' => $taken]);
        }
        $this->db->pdo()->exec("UPDATE albums SET slug = '', title = 'Trip' WHERE id = {$id}");
        $repair->invoke($this->controller());
        self::assertSame('trip-3', $this->album($id)['slug']);
    }

    public function testThePublicationDateSurvivesAPeriodOffline(): void
    {
        $id = (int) $this->create(['title' => 'Dated', 'is_published' => '1'])['id'];
        $this->db->pdo()->exec("UPDATE albums SET published_at = '2020-01-02 03:04:05' WHERE id = {$id}");
        self::assertSame('2020-01-02 03:04:05', $this->update($id, ['title' => 'Dated'])['published_at']);
        self::assertSame('2020-01-02 03:04:05', $this->update($id, ['title' => 'Dated', 'is_published' => '1'])['published_at']);
    }

    public function testNumbersTypedInCustomFieldsStayText(): void
    {
        $album = (int) $this->create(['title' => 'Fields'])['id'];
        $fields = new CustomFieldService($this->db->pdo());
        $iso = $fields->createFieldType(['name' => 'iso_x', 'label' => 'ISO']);
        $other = $fields->createFieldType(['name' => 'other_x', 'label' => 'Other']);
        $option = $fields->createFieldValue($iso, '400');
        $foreign = $fields->createFieldValue($other, 'foreign');
        $read = fn (): array => $this->db->pdo()->query("SELECT field_value_id, custom_value FROM album_custom_fields WHERE album_id = {$album} ORDER BY id")->fetchAll(PDO::FETCH_NUM);

        $fields->setAlbumMetadata($album, $iso, [(string) $option, (string) $foreign, '99999', '0', '1.5']);
        self::assertSame([[$option, null], [null, (string) $foreign], [null, '99999'], [null, '0'], [null, '1.5']], $read());
        self::assertSame([(string) $foreign, '99999', '0', '1.5'], $fields->getAlbumMetadataForForm($album)[$iso]['custom_values']);

        $fields->setAlbumMetadata($album, $iso, ['400']);
        self::assertSame([[$option, null]], $read(), 'text equal to an option selects it');
        $this->update($album, ['title' => 'Fields', 'custom_fields_marked' => 'option-77', 'custom_fields' => [$iso => ["option-77:{$option}", 'option-77:99999', (string) $option]]]);
        self::assertSame([[$option, null], [null, (string) $option]], $read(), 'an option deleted meanwhile is left out');
    }

    public function testTextThatLooksLikeAnOptionMarkStaysText(): void
    {
        $album = (int) $this->create(['title' => 'Marks'])['id'];
        $fields = new CustomFieldService($this->db->pdo());
        $type = $fields->createFieldType(['name' => 'mark_x', 'label' => 'Mark']);
        $option = $fields->createFieldValue($type, 'Chosen');
        $read = fn (): array => $this->db->pdo()->query("SELECT field_value_id, custom_value FROM album_custom_fields WHERE album_id = {$album} ORDER BY id")->fetchAll(PDO::FETCH_NUM);
        $texts = ['option:99999', "option:{$option}"];
        $saved = [[null, $texts[0]], [null, $texts[1]], [$option, null]];

        $this->update($album, ['title' => 'Marks', 'custom_fields' => [$type => [...$texts, (string) $option]]]);
        self::assertSame($saved, $read(), 'form without marks');

        // The real form, sent back as it is, then with another text typed in.
        $twig = Twig::create(dirname(__DIR__, 2) . '/app/Views');
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Views/admin/albums/edit.twig');
        self::assertSame(1, preg_match('/\{% set optionMark.*?<\/select>/s', $source, $match));
        $html = $twig->getEnvironment()->createTemplate($match[0] . '{% endfor %}')->render([
            'customFieldTypes' => [['id' => $type, 'label' => 'Mark']],
            'customFieldValues' => [$type => $fields->getFieldValues($type)],
            'albumCustomFields' => $fields->getAlbumMetadata($album),
        ]);
        preg_match('/name="custom_fields_marked" value="([^"]+)"/', $html, $mark);
        preg_match_all('/<option value="([^"]+)" selected>/', $html, $values);
        self::assertCount(3, $values[1]);
        $this->update($album, ['title' => 'Marks', 'custom_fields_marked' => $mark[1], 'custom_fields' => [$type => $values[1]]]);
        self::assertEqualsCanonicalizing($saved, $read(), 'marked form');
    }

    public function testALockedDatabaseIsReportedByTheForm(): void
    {
        $file = sys_get_temp_dir() . '/cimaise_album_lock_' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $this->db = new Database(database: $file, isSqlite: true);
            $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
            $id = (int) $this->create(['title' => 'Before', 'category_id' => '1'])['id'];
            $this->db->pdo()->exec('PRAGMA busy_timeout = 0');
            $writer = new Database(database: $file, isSqlite: true);
            $writer->pdo()->beginTransaction();

            foreach (['1', ''] as $category) {
                $request = $this->request(['title' => 'Locked', 'category_id' => $category])->withHeader('Accept', 'application/json');
                $response = $this->controller()->store($request, new Response());
                self::assertSame(400, $response->getStatusCode());
                self::assertFalse(json_decode((string) $response->getBody(), true)['ok']);

                $_SESSION['flash'] = [];
                self::assertSame('Before', $this->update($id, ['title' => 'Locked', 'category_id' => $category])['title']);
                self::assertSame(['danger'], array_column($_SESSION['flash'], 'type'));
            }
            $writer->pdo()->rollBack();
            self::assertSame('After', $this->update($id, ['title' => 'After', 'category_id' => '1'])['title']);
        } finally {
            unset($writer);
            array_map(unlink(...), glob($file . '*') ?: []);
        }
    }

    public function testTheUpdateEventHoldsOnlyTheChangesOfItsRequest(): void
    {
        $id = (int) $this->create(['title' => 'Mine'])['id'];
        // Another administrator saves as soon as this request expires the caches.
        $this->db->pdo()->exec("INSERT INTO page_cache(cache_key, cache_type, data, data_hash, size_bytes, created_at, expires_at) VALUES('home', 'home', '{}', 'x', 2, '2020-01-01 00:00:00', '2999-01-01 00:00:00');
            CREATE TRIGGER other_admin AFTER UPDATE ON page_cache BEGIN UPDATE albums SET title = 'Theirs' WHERE id = {$id}; END;
            CREATE TRIGGER other_admin_delete AFTER DELETE ON page_cache BEGIN UPDATE albums SET title = 'Theirs' WHERE id = {$id}; END");
        $seen = [];
        $listener = static function (int $album, array $old, array $new) use (&$seen): void {
            $seen = [$old['title'], $new['title']];
        };
        Hooks::addAction('album_updated', $listener, 10, 'album-saving-test');
        try {
            $saved = $this->update($id, ['title' => 'Mine, edited']);
        } finally {
            Hooks::removeHook('album_updated', $listener);
        }
        self::assertSame('Theirs', $saved['title'], 'the other save came after the commit');
        self::assertSame(['Mine', 'Mine, edited'], $seen);
    }

    public function testAPhotoNeverMovesBehindAWeakerGate(): void
    {
        $open = ['is_nsfw' => 0, 'password_hash' => null];
        $nsfw = ['is_nsfw' => 1, 'password_hash' => null];
        $password = ['is_nsfw' => 0, 'password_hash' => 'x'];
        $allowed = ImageAttachmentService::keepsProtection(...);
        self::assertTrue($allowed($open, $open));
        self::assertTrue($allowed($nsfw, $password));
        self::assertFalse($allowed($nsfw, $open));
        self::assertFalse($allowed($password, $open));
        self::assertFalse($allowed($password, $nsfw));
    }
}
