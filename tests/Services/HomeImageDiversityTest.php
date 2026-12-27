<?php

declare(strict_types=1);

use App\Services\HomeImageService;
use App\Support\Database;
use PHPUnit\Framework\TestCase;

/** The home page shows one photo of every album before a second one of any. */
final class HomeImageDiversityTest extends TestCase
{
    private Database $db;
    private HomeImageService $images;
    private Closure $restoreCache;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Support/TempQueryCache.php';
        $this->restoreCache = TempQueryCache::install();
        $this->db = new Database(database: ':memory:', isSqlite: true);
        $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        // The first album alone exceeds every old fetch limit.
        $this->album(1, 400);
        for ($album = 2; $album <= 10; $album++) {
            $this->album($album, 3);
        }
        $this->images = new HomeImageService($this->db);
    }

    protected function tearDown(): void
    {
        ($this->restoreCache)();
    }

    private function album(int $id, int $photos): void
    {
        $this->db->execute('INSERT INTO albums(id,title,slug,category_id,is_published) VALUES(?,?,?,1,1)', [$id, 'A' . $id, 'a' . $id]);
        for ($n = 1; $n <= $photos; $n++) {
            $this->db->execute('INSERT INTO images(id,album_id,original_path,file_hash,width,height,mime) VALUES(?,?,?,?,9,9,?)', [$id * 1000 + $n, $id, 'x', "$id-$n", 'image/jpeg']);
        }
    }

    /** @param list<array<string, mixed>> $images @return array<int, int> */
    private static function perAlbum(array $images): array
    {
        $count = array_count_values(array_column($images, 'album_id'));
        ksort($count);
        return $count;
    }

    public function testCoverSortAppliesBeforeThePageBoundary(): void
    {
        $first = $this->images->albumCovers(2, false, [], 'name');
        self::assertSame(['A1','A10'], array_column($first['images'], 'album_title'));
        $next = $this->images->albumCovers(2, false, $first['newAlbumIds'], 'name');
        self::assertSame(['A2','A3'], array_column($next['images'], 'album_title'));
    }

    public function testAlbumHomeUsesOnlyTheSelectedCoverAndPaginatesByAlbum(): void
    {
        $this->db->execute('UPDATE albums SET cover_image_id = 1250 WHERE id = 1');
        $this->db->execute('UPDATE albums SET cover_image_id = 1001 WHERE id = 2');
        $this->db->execute('UPDATE albums SET is_nsfw = 1 WHERE id = 3');
        $this->db->execute("UPDATE albums SET password_hash = 'private' WHERE id = 4");
        $this->db->execute('UPDATE albums SET is_published = 0 WHERE id = 5');
        (new App\Services\HomeAlbumVisibility($this->db))->save(6, true);
        $first = $this->images->albumCovers(4, false);
        self::assertTrue($first['hasMore']);
        $next = $this->images->albumCovers(4, false, $first['newAlbumIds']);
        self::assertFalse($next['hasMore']);
        $all = [...$first['images'], ...$next['images']];
        self::assertCount(6, $all);
        self::assertSame([1, 2, 7, 8, 9, 10], array_keys(self::perAlbum($all)));
        $byAlbum = array_column($all, null, 'album_id');
        self::assertSame(1250, $byAlbum[1]['id']);
        self::assertSame(400, $byAlbum[1]['images_count']);
        self::assertSame(2001, $byAlbum[2]['id']);
        self::assertSame(7, $this->images->albumCovers(10, true)['totalImages']);
        $settings = ['template' => 'classic', 'content_mode' => 'albums'];
        self::assertCount(6, $this->images->homeBatch($settings, false)['images']);
        $settings['content_mode'] = 'photos';
        self::assertCount(18, $this->images->homeBatch($settings, false)['images']);
    }

    public function testEveryAlbumIsRepresentedBeforeFillingUp(): void
    {
        $first = $this->images->getInitialImages(12);
        self::assertCount(12, $first['images']);
        self::assertSame(range(1, 10), array_keys(self::perAlbum($first['images'])));
        self::assertLessThanOrEqual(2, max(self::perAlbum($first['images'])), 'the two extra places go to different albums');
        self::assertSame(427, $first['totalImages']);
        self::assertSame(10, $first['totalAlbums']);
        self::assertSame($first['images'], $this->images->getInitialImages(12)['images'], 'stable within a day (ETag)');
    }

    public function testCoverPrefersALargeLandscapeWithoutLosingOtherAlbums(): void
    {
        $this->db->execute('UPDATE images SET width = 1600, height = 900 WHERE id = 1001');
        $this->db->execute('UPDATE images SET width = 1600, height = 2400 WHERE album_id = 2');
        $first = $this->images->getInitialImages(3);
        self::assertSame(1001, $first['shownImageIds'][0]);
        self::assertSame($first, $this->images->getInitialImages(3));
        $next = $this->images->getMoreImages($first['shownImageIds'], $first['shownAlbumIds'], 7);
        self::assertSame(range(1, 10), array_keys(self::perAlbum([...$first['images'], ...$next['images']])));
    }

    public function testHomePrioritizesDisplaySizedOriginalsBeforeTheLimit(): void
    {
        $this->db->execute('UPDATE images SET width = 900, height = 1400 WHERE id = 1001');
        self::assertSame(1001, $this->images->getInitialImages(1)['shownImageIds'][0]);
        $grid = $this->images->getAllImages(1);
        self::assertSame(1001, (int) $grid['images'][0]['id']);
        self::assertSame(427, $grid['totalImages']);
        $sql = 'SELECT a.id FROM albums a ORDER BY ' . HomeImageService::albumOrderSql('snap');
        self::assertSame(1, (int) $this->db->pdo()->query($sql)->fetchColumn());
    }

    public function testFewerPlacesThanAlbumsThenTheMissingAlbumsComeNext(): void
    {
        $first = $this->images->getInitialImages(4);
        self::assertCount(4, self::perAlbum($first['images']));
        $next = $this->images->getMoreImages($first['shownImageIds'], $first['shownAlbumIds'], 6);
        self::assertSame(range(1, 10), array_keys(self::perAlbum([...$first['images'], ...$next['images']])));
        self::assertCount(6, $next['newAlbumIds']);
    }

    public function testProgressiveLoadingShowsEveryPhotoOnce(): void
    {
        foreach (['default', 'masonry'] as $mode) {
            $seen = [];
            $albums = [];
            for ($batch = 0; $batch < 40; $batch++) {
                $next = $mode === 'masonry'
                    ? $this->images->getMoreMasonryImages($seen, 30)
                    : $this->images->getMoreImages($seen, $albums, 30);
                $seen = [...$seen, ...array_column($next['images'], 'id')];
                $albums = [...$albums, ...($next['newAlbumIds'] ?? [])];
                if (!$next['hasMore']) {
                    break;
                }
            }
            self::assertCount(427, $seen, $mode);
            self::assertCount(427, array_unique($seen), $mode);
            self::assertSame(14, $batch, $mode . ' stops with the last photo');
        }
    }

    public function testTheDatabaseReturnsOnlyWhatThePageNeeds(): void
    {
        $statement = new class extends PDOStatement {
            public static int $queries = 0;
            public static int $rows = 0;

            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                $rows = parent::fetchAll($mode, ...$args);
                self::$queries++;
                self::$rows += count($rows, $mode & PDO::FETCH_GROUP ? COUNT_RECURSIVE : COUNT_NORMAL);
                return $rows;
            }
        };
        $shown = range(1001, 1050);
        $this->images->getMoreImages($shown, [1], 20); // loads the settings
        $this->db->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [$statement::class]);
        $next = $this->images->getMoreImages($shown, [1], 20);
        self::assertCount(20, $next['images']);
        self::assertSame([], array_intersect($shown, array_column($next['images'], 'id')));
        self::assertLessThanOrEqual(4, $statement::$queries, 'not one query per album');
        self::assertLessThanOrEqual(10 + 51 + 20 + 20, $statement::$rows, 'counts, exclusions, IDs, photos');
    }

    public function testEveryPhotoOfAnAlbumCanBeChosen(): void
    {
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            foreach ($this->images->getMoreImages([], [], 10)['images'] as $image) {
                $seen[$image['album_id']][$image['id']] = true;
            }
        }
        self::assertGreaterThan(100, count($seen[1]), 'out of 400');
        for ($album = 2; $album <= 10; $album++) {
            self::assertCount(3, $seen[$album]);
        }
    }

    public function testAnAlbumWithdrawnDuringTheChoiceIsNotShown(): void
    {
        $db = new class(database: ':memory:', isSqlite: true) extends Database {
            public bool $withdraw = false;

            public function pdo(): PDO
            {
                if ($this->withdraw && debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] === 'loadImages') {
                    parent::pdo()->exec('UPDATE albums SET is_published = 0 WHERE id = 3');
                }
                return parent::pdo();
            }
        };
        $db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        $this->db = $db;
        foreach ([1, 2, 3, 4] as $album) {
            $this->album($album, 2);
        }
        $images = new HomeImageService($db);
        $before = $images->getInitialImages(4);
        $db->withdraw = true;
        $after = $images->getInitialImages(4);
        self::assertContains(3, $before['shownAlbumIds']);
        self::assertSame(array_values(array_diff($before['shownAlbumIds'], [3])), $after['shownAlbumIds']);
        self::assertSame(array_values(array_diff($before['shownImageIds'], [3001, 3002])), $after['shownImageIds'], 'same order');
    }

    public function testEmptyLibrary(): void
    {
        $this->db->pdo()->exec('UPDATE albums SET is_published = 0');
        self::assertSame([], $this->images->getInitialImages(12)['images']);
        self::assertFalse($this->images->getMoreImages([], [], 12)['hasMore']);
        self::assertFalse($this->images->getMoreMasonryImages([], 12)['hasMore']);
    }

    public function testChosenOrderAppliesToTheWholeLibraryInPhotoMode(): void
    {
        for ($album = 1; $album <= 10; $album++) {
            $this->db->execute('UPDATE albums SET published_at = ? WHERE id = ?', [sprintf('2026-01-%02d 00:00:00', $album), $album]);
        }
        $settings = new App\Services\SettingsService($this->db);
        try {
            foreach (['slideshow', 'split', 'classic', 'modern'] as $template) {
                $settings->set("appearance.home.$template", ['sort' => 'latest']);
                $images = $this->images->homeBatch(['template' => $template, 'content_mode' => 'photos'], false)['images'];
                $albums = array_map(intval(...), array_column($images, 'album_id'));
                self::assertSame(10, $albums[0], $template);
                $sorted = $albums;
                rsort($sorted);
                self::assertSame($sorted, $albums, $template);
            }
            $first = $this->images->getInitialImages(4, false, 'classic', 'latest');
            self::assertSame([10, 9, 8, 7], $first['shownAlbumIds']);
            $next = $this->images->getMoreImages($first['shownImageIds'], $first['shownAlbumIds'], 3, false, 'classic', 'latest');
            self::assertSame([6, 5, 4], $next['newAlbumIds']);

            $settings->set('appearance.home.classic', ['lanes' => 6]);
            self::assertCount(24, $this->images->homeBatch(['template' => 'classic', 'content_mode' => 'photos'], false)['images']);
            $settings->set('appearance.home.modern', ['limit' => 40]);
            self::assertCount(40, $this->images->homeBatch(['template' => 'modern', 'content_mode' => 'photos'], false)['images']);
        } finally {
            $settings->clearCache();
        }
    }
}
