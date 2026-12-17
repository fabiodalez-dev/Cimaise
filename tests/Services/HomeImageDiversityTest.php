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

    public function testEmptyLibrary(): void
    {
        $this->db->pdo()->exec('UPDATE albums SET is_published = 0');
        self::assertSame([], $this->images->getInitialImages(12)['images']);
        self::assertFalse($this->images->getMoreImages([], [], 12)['hasMore']);
        self::assertFalse($this->images->getMoreMasonryImages([], 12)['hasMore']);
    }
}
