<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;

/**
 * Service for progressive image loading with album diversity priority.
 *
 * This service ensures that images from all albums are represented before
 * showing multiple images from the same album. Useful for home pages that
 * need to showcase portfolio variety.
 *
 * Algorithm:
 * 1. Initial load: 1 image per album (up to limit), fill remainder if needed
 * 2. Subsequent loads: prioritize albums not yet shown, then fill with any remaining
 */
class HomeImageService
{
    private const ALBUM_ORDERS = [
        'name' => 'a.title ASC, a.id ASC',
        'oldest' => 'a.published_at ASC, a.id ASC',
        'latest' => 'a.published_at DESC, a.id DESC',
    ];

    private const DEFAULT_INITIAL_LIMIT = 30;
    private const DEFAULT_BATCH_LIMIT = 20;
    private const COVER_SLIDES = 6;
    // Keep thumbnail-only uploads available, but avoid enlarging them on the opening spread.
    private const DISPLAY_SIZE = '(i.width >= 640 OR i.height >= 640)';

    public static function albumOrderSql(string $template): string
    {
        $recent = 'a.published_at DESC, a.id DESC';
        if ($template !== 'snap') {
            return $recent;
        }
        return 'CASE WHEN EXISTS (SELECT 1 FROM images i WHERE i.album_id = a.id
            AND (a.cover_image_id IS NULL OR a.cover_image_id = i.id) AND ' . self::DISPLAY_SIZE . ')
            THEN 0 ELSE 1 END, ' . $recent;
    }

    /**
     * Maximum images to fetch from database per query.
     * Reduced from 500 to 150 to limit memory usage and improve TTFB.
     * For very large libraries, use progressive loading API instead.
     */
    private const MAX_FETCH_LIMIT = 150;

    /**
     * Default cap for the full-grid path (getAllImages) when no explicit limit
     * is configured (masonry_max_images = 0/unset). 0 used to mean "unlimited"
     * — fetching, LQIP-inlining and caching the ENTIRE library on the home
     * page. NOTE: the admin settings UI may still describe 0 as "unlimited";
     * in code 0 now means "use this sane default".
     */
    private const DEFAULT_GRID_LIMIT = 150;

    /**
     * Hard ceiling for an EXPLICIT admin-configured grid limit. Matches the
     * 0..5000 clamp applied to home.masonry_max_images in PageController /
     * CacheWarmService, so admins who deliberately set a high value get it.
     */
    private const MAX_GRID_LIMIT = 5000;

    /**
     * Normalize category_slugs for cross-database consistency.
     * GROUP_CONCAT order is non-deterministic (SQLite vs MySQL), so we sort and dedupe in PHP.
     * This ensures stable cache keys and ETags regardless of database driver.
     *
     * @param array $images Array of image records with category_slugs field
     * @return array Images with normalized category_slugs
     */
    private function normalizeCategorySlugs(array $images): array
    {
        foreach ($images as &$image) {
            if (!empty($image['category_slugs'])) {
                $slugs = array_unique(explode(',', (string) $image['category_slugs']));
                sort($slugs);
                $image['category_slugs'] = implode(',', $slugs);
            }
        }
        return $images;
    }

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The normal render and cache warmer must select identical covers and limits.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function homeBatch(array $settings, bool $includeNsfw): array
    {
        $template = $settings['template'];
        $options = (new Appearance(new SettingsService($this->db), Appearance::preview()))->resolve('home', $template);
        $sort = $options['sort'] ?? 'default';
        $grid = in_array($template, ['masonry', 'editorial', 'justified', 'slideshow', 'split', 'bento', 'filmstrip'], true);
        $limit = $template === 'masonry' ? $settings['masonry_max_images'] : 0;
        $visible = ['slideshow' => 15, 'split' => 24, 'classic' => 18][$template] ?? null;
        if ($template === 'classic') {
            // The moving wall needs four photos for each lane.
            $visible = max($visible, 4 * max((int) ($options['lanes'] ?? 3), (int) ($options['lanesTablet'] ?? 0)));
        } elseif (!$grid) {
            // These pages have no "load more": a higher limit is honoured here.
            $visible = min((int) ($options['limit'] ?? 0) ?: 12, self::MAX_FETCH_LIMIT);
        }
        if ($settings['content_mode'] === 'albums' && in_array($template, \App\Support\HomeTemplates::BUILT_IN, true)) {
            $result = $this->albumCovers($visible ?? ($grid ? ($limit ?: self::DEFAULT_GRID_LIMIT) : 12), $includeNsfw, [], $sort);
        } elseif ($grid) {
            $result = $this->getAllImages($limit, $includeNsfw, $sort);
            if ($visible !== null) {
                $result['images'] = array_slice($result['images'], 0, $visible);
            }
        } else {
            $result = $this->getInitialImages($visible, $includeNsfw, $template, $sort);
        }
        if (!empty($options['limit'])) {
            $result['images'] = array_slice($result['images'],0,$options['limit']);
            $result['totalImages'] = min($result['totalImages'],$options['limit']);
        }
        $result['hasMore'] = !$grid && $result['totalImages'] > count($result['images']);
        return $result;
    }

    /**
     * Page by album, so later requests cannot reintroduce a previously shown series.
     *
     * @param array<array-key, int|string> $excludeAlbums
     * @return array{images: list<array<string, mixed>>, totalImages: int, hasMore: bool, newAlbumIds: list<int>}
     */
    public function albumCovers(int $limit, bool $includeNsfw, array $excludeAlbums = [], string $sort = 'default'): array
    {
        $limit = max(1, min($limit, self::MAX_GRID_LIMIT));
        $eligible = 'a.is_published = 1'
            . ($includeNsfw ? '' : ' AND a.is_nsfw = 0')
            . (new HomeAlbumVisibility($this->db))->eligibleSql();
        if ($excludeAlbums) {
            $eligible .= ' AND a.id NOT IN (' . implode(',', array_map(intval(...), $excludeAlbums)) . ')';
        }
        // A missing or stale cover falls back to the first image in the album's own order.
        $from = " FROM albums a JOIN images i ON i.album_id = a.id AND i.id = COALESCE(
            (SELECT cover.id FROM images cover WHERE cover.id = a.cover_image_id AND cover.album_id = a.id),
            (SELECT first_image.id FROM images first_image WHERE first_image.album_id = a.id
             ORDER BY first_image.sort_order, first_image.id LIMIT 1)
        ) WHERE {$eligible}";
        $pdo = $this->db->pdo();
        $total = (int) $pdo->query("SELECT COUNT(*) FROM albums a WHERE {$eligible}
            AND EXISTS (SELECT 1 FROM images p WHERE p.album_id = a.id)")->fetchColumn();
        // Sort the complete eligible set before pagination, including subsequent requests.
        $order = self::ALBUM_ORDERS[$sort]
            ?? self::DISPLAY_SIZE . ' DESC, images_count DESC, a.published_at DESC, a.id DESC';
        $rows = $pdo->query("SELECT i.id, a.id AS album_id,
            (SELECT COUNT(*) FROM images p WHERE p.album_id = a.id) AS images_count"
            . $from . " ORDER BY {$order} LIMIT {$limit}")->fetchAll(\PDO::FETCH_ASSOC);
        $images = $this->loadImages(array_column($rows, 'id'), $eligible);
        $counts = array_column($rows, 'images_count', 'id');
        foreach ($images as &$image) {
            $image['images_count'] = (int) $counts[$image['id']];
        }
        unset($image);
        return [
            'images' => $images,
            'totalImages' => $total,
            'hasMore' => $total > count($images),
            'newAlbumIds' => array_map(intval(...), array_column($images, 'album_id')),
        ];
    }

    private function classicAlbumLimitSql(?string $template): string
    {
        $settings = new SettingsService($this->db);
        $cap = ($template ?? $settings->get('home.template', 'classic')) === 'classic'
            ? max(0, min(100, (int)((new Appearance($settings, Appearance::preview()))->resolve('home','classic')['perAlbum'] ?? $settings->get('home.gallery_per_album', 0)))) : 0;
        if ($cap === 0) { return ''; }
        // Rank within the album before pagination, so every batch shares the cap.
        return " AND (SELECT COUNT(*) FROM images prior WHERE prior.album_id = i.album_id
            AND (COALESCE(prior.sort_order, 0) < COALESCE(i.sort_order, 0)
            OR (COALESCE(prior.sort_order, 0) = COALESCE(i.sort_order, 0) AND prior.id <= i.id))) <= {$cap}";
    }

    /**
     * Get initial batch of images ensuring album diversity.
     * Returns 1 image per album, then fills to reach limit.
     *
     * @param int $limit Maximum images to return
     * @param bool $includeNsfw Include NSFW albums
     * @return array{images: array, shownImageIds: int[], shownAlbumIds: int[], totalAlbums: int, totalImages: int}
     */
    public function getInitialImages(int $limit = self::DEFAULT_INITIAL_LIMIT, bool $includeNsfw = false, ?string $template = null, string $sort = 'default'): array
    {
        $limit = max(1, min($limit, self::MAX_FETCH_LIMIT));
        // ETag stability: the order is seeded from the current UTC date plus the
        // eligible content, so it is the same within a day for a given library
        // (page_cache data_hash, 304s) but still rotates daily.
        $pick = $this->pickAcrossAlbums($limit, $includeNsfw, [], [], gmdate('Y-m-d'), $template, $sort);

        return [
            'images' => $pick['images'],
            'shownImageIds' => array_map(static fn (array $image): int => (int) $image['id'], $pick['images']),
            'shownAlbumIds' => $pick['newAlbumIds'],
            'totalAlbums' => $pick['albums'],
            'totalImages' => $pick['available'],
        ];
    }

    /**
     * One photo of every album first, then further rounds until the limit.
     *
     * The albums are chosen from a per-album count BEFORE any LIMIT: cutting the
     * photo list first let one large album take every place and kept the others
     * off the home page.
     *
     * @param int[] $excludeImageIds
     * @param int[] $representedAlbumIds Albums already on the page: they only fill up
     * @param string $sort Key of ALBUM_ORDERS: albums are taken and shown in that order; anything else = shuffled
     * @param string|null $seed Makes the choice repeatable for the same content; null = random
     * @return array{images: list<array<string, mixed>>, newAlbumIds: list<int>, albums: int, available: int}
     */
    private function pickAcrossAlbums(
        int $limit,
        bool $includeNsfw,
        array $excludeImageIds,
        array $representedAlbumIds,
        ?string $seed = null,
        ?string $template = null,
        string $sort = 'default'
    ): array {
        $pdo = $this->db->pdo();
        $excluded = array_values(array_unique(array_filter(array_map(intval(...), $excludeImageIds), static fn (int $id): bool => $id > 0)));
        $eligible = 'a.is_published = 1'
            . ($includeNsfw ? '' : ' AND a.is_nsfw = 0')
            . (new HomeAlbumVisibility($this->db))->eligibleSql()
            . $this->classicAlbumLimitSql($template);
        $where = $eligible . ($excluded === [] ? '' : ' AND i.id NOT IN (' . implode(',', $excluded) . ')');

        $rows = $pdo->query("
            SELECT i.album_id, COUNT(*) AS photos, MAX(i.id) AS newest,
                   MAX(" . self::DISPLAY_SIZE . ") AS display_size,
                   MAX(CASE WHEN i.width >= 1200 AND i.width > i.height THEN 1 ELSE 0 END) AS wide
            FROM images i
            JOIN albums a ON a.id = i.album_id
            WHERE {$where}
            GROUP BY i.album_id
            ORDER BY i.album_id
        ")->fetchAll(\PDO::FETCH_ASSOC);
        $left = [];
        foreach ($rows as $row) {
            $left[(int) $row['album_id']] = (int) $row['photos'];
        }
        $result = ['images' => [], 'newAlbumIds' => [], 'albums' => count($left), 'available' => array_sum($left)];
        if ($left === []) {
            return $result;
        }

        if ($seed !== null) {
            mt_srand(crc32($seed . ':' . json_encode(array_map(array_values(...), $rows), JSON_NUMERIC_CHECK)));
        }
        try {
            $order = array_keys($left);
            shuffle($order);
            // Reserve only the cover slots. The rest of the daily shuffle must
            // still give portrait-only albums a chance on the first page.
            $cover = [];
            $sorted = isset(self::ALBUM_ORDERS[$sort]);
            if ($sorted) {
                $ids = $pdo->query("SELECT a.id FROM albums a WHERE a.is_published = 1 ORDER BY " . self::ALBUM_ORDERS[$sort])
                    ->fetchAll(\PDO::FETCH_COLUMN);
                $order = array_values(array_intersect(array_map(intval(...), $ids), $order));
            } elseif ($seed !== null) {
                $wide = [];
                $fullSize = [];
                foreach ($rows as $row) {
                    if ($row['display_size']) {
                        $fullSize[(int) $row['album_id']] = true;
                    }
                    if ($row['wide']) {
                        $wide[(int) $row['album_id']] = true;
                    }
                }
                $shuffled = array_fill_keys($order, true);
                $cover = array_slice(array_intersect_key($shuffled, $wide), 0, self::COVER_SLIDES, true);
                $order = array_keys($cover + array_intersect_key($shuffled, $fullSize) + $shuffled);
            }
            $new = array_values(array_diff($order, array_map(intval(...), $representedAlbumIds)));
            $result['newAlbumIds'] = array_slice($new, 0, $limit);

            $quota = array_fill_keys($result['newAlbumIds'], 1);
            $free = $limit - count($quota);
            while ($free > 0) {
                $given = 0;
                foreach ($order as $albumId) {
                    if ($free > 0 && ($quota[$albumId] ?? 0) < $left[$albumId]) {
                        $quota[$albumId] = ($quota[$albumId] ?? 0) + 1;
                        $free--;
                        $given++;
                    }
                }
                if ($given === 0) {
                    break;
                }
            }

            $ids = $this->pickIds($quota, $eligible, $excluded, $cover);
            shuffle($ids);
        } finally {
            if ($seed !== null) {
                // Do not leave other code on this predictable sequence.
                mt_srand();
            }
        }

        $result['images'] = $this->loadImages($ids, $where);
        if ($sorted) {
            $rank = array_flip($order);
            usort($result['images'], static fn (array $a, array $b): int => $rank[(int) $a['album_id']] <=> $rank[(int) $b['album_id']]);
        } elseif ($seed !== null) {
            $isWide = static fn (array $image): bool => $image['width'] >= 1200 && $image['width'] > $image['height'];
            usort($result['images'], static fn (array $a, array $b): int => $isWide($b) <=> $isWide($a));
        }
        $result['newAlbumIds'] = array_values(array_intersect($result['newAlbumIds'], array_column($result['images'], 'album_id')));

        return $result;
    }

    /**
     * Random photos of each album, chosen by the database: an album can hold
     * far more photos than the page needs. One statement for all albums.
     *
     * @param array<int, int> $quota Album ID => number of photos, at most MAX_FETCH_LIMIT albums
     * @param int[] $excluded
     * @param array<int, true> $cover Albums eligible for a full-width slide
     * @return list<int>
     */
    private function pickIds(array $quota, string $eligible, array $excluded, array $cover): array
    {
        $pdo = $this->db->pdo();
        // Each part below lists only the exclusions of its own album, so a long
        // list is not repeated for every album.
        $shown = $excluded === [] ? [] : $pdo->query(
            'SELECT album_id, id FROM images WHERE id IN (' . implode(',', $excluded) . ')'
        )->fetchAll(\PDO::FETCH_COLUMN | \PDO::FETCH_GROUP);

        $parts = [];
        foreach ($quota as $albumId => $wanted) {
            $skip = isset($shown[$albumId]) ? ' AND i.id NOT IN (' . implode(',', array_map(intval(...), $shown[$albumId])) . ')' : '';
            // Random order that also works with a seed, unlike RAND(): the
            // factor keeps the product of a 32-bit ID inside 64 bits.
            $order = '(i.id * ' . mt_rand(1, 0x3FFFFFFF) . ' + ' . mt_rand(0, 0x3FFFFFFF) . ') % 2147483647';
            if (isset($cover[$albumId])) {
                $order = 'CASE WHEN i.width >= 1200 AND i.width > i.height THEN 0 ELSE 1 END, ' . $order;
            }
            $order = self::DISPLAY_SIZE . ' DESC, ' . $order;
            $parts[] = "SELECT id FROM (
                SELECT i.id FROM images i JOIN albums a ON a.id = i.album_id
                WHERE i.album_id = {$albumId} AND {$eligible}{$skip}
                ORDER BY {$order}, i.id LIMIT {$wanted}
            ) pick{$albumId}";
        }
        $ids = array_map(intval(...), $pdo->query(implode(' UNION ALL ', $parts))->fetchAll(\PDO::FETCH_COLUMN));
        sort($ids); // UNION promises no order, and the seeded shuffle needs one

        return $ids;
    }

    /**
     * @param int[] $ids
     * @param string $where Who may be shown, checked again: an album can be withdrawn after the choice
     * @return list<array<string, mixed>> Rows in the order of $ids
     */
    private function loadImages(array $ids, string $where): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->pdo()->query("
            SELECT i.id, i.album_id, i.original_path, i.width, i.height, i.alt_text, i.caption,
                   a.title as album_title, a.published_at, a.slug as album_slug, a.excerpt as album_description,
                   GROUP_CONCAT(c.slug) as category_slugs
            FROM images i
            JOIN albums a ON a.id = i.album_id
            LEFT JOIN album_category ac ON ac.album_id = a.id
            LEFT JOIN categories c ON c.id = ac.category_id
            WHERE {$where} AND i.id IN (" . implode(',', array_map(intval(...), $ids)) . ')
            GROUP BY i.id
        ')->fetchAll(\PDO::FETCH_ASSOC);
        $byId = array_column($this->normalizeCategorySlugs($rows), null, 'id');

        return array_values(array_filter(array_map(static fn (int $id): ?array => $byId[$id] ?? null, $ids)));
    }

    /**
     * Get all images for masonry-style layouts.
     * Display-sized originals first, then smaller images. Never wrap around.
     *
     * @param int $limit Maximum images to return (0 = use DEFAULT_GRID_LIMIT)
     * @param bool $includeNsfw Include NSFW albums
     * @param string $sort Key of ALBUM_ORDERS; anything else = the mixed default order
     * @return array{images: array, totalImages: int, hasMore: bool}
     */
    public function getAllImages(int $limit = 0, bool $includeNsfw = false, string $sort = 'default'): array
    {
        // 0/unset no longer means "unlimited" (which loaded the entire library
        // unbounded); it falls back to a sane default. Explicit values are
        // honoured up to MAX_GRID_LIMIT (the admin-side 5000 clamp).
        $limit = $limit > 0 ? min($limit, self::MAX_GRID_LIMIT) : self::DEFAULT_GRID_LIMIT;
        $pdo = $this->db->pdo();
        $homeVisibilitySql = (new HomeAlbumVisibility($this->db))->eligibleSql();

        // Base query for reuse
        $baseQuery = "
            SELECT i.id, i.album_id, i.original_path, i.width, i.height, i.alt_text, i.caption,
                   a.title as album_title, a.published_at, a.slug as album_slug, a.excerpt as album_description,
                   GROUP_CONCAT(c.slug) as category_slugs
            FROM images i
            JOIN albums a ON a.id = i.album_id
            LEFT JOIN album_category ac ON ac.album_id = a.id
            LEFT JOIN categories c ON c.id = ac.category_id
            WHERE a.is_published = 1
              AND (:include_nsfw = 1 OR a.is_nsfw = 0)
              {$homeVisibilitySql}
        ";

        // Query 1: Fetch initial batch
        // REFACTORED: Removed subquery, used LEFT JOIN + GROUP BY, Sorted by Date
        $sql = $baseQuery . "
            GROUP BY i.id
            ORDER BY " . (self::ALBUM_ORDERS[$sort] ?? self::DISPLAY_SIZE . ' DESC, a.published_at DESC, a.id DESC') . ", i.sort_order ASC, i.id ASC
            LIMIT :max_fetch
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':include_nsfw', $includeNsfw ? 1 : 0, \PDO::PARAM_INT);
        $stmt->bindValue(':max_fetch', $limit, \PDO::PARAM_INT);
        $stmt->execute();
        $images = $this->normalizeCategorySlugs($stmt->fetchAll(\PDO::FETCH_ASSOC));

        // NOTE: deliberately NO wrap-around padding here. This method is the unique-image
        // path for the home grid templates (masonry/editorial/justified/bento/...), so it
        // must never repeat a photo to reach `limit`. If fewer unique images exist than
        // `limit`, callers simply get all of them. Dedup by id as a hard guarantee.
        $byId = [];
        foreach ($images as $img) {
            $byId[$img['id']] = $img;
        }
        $images = array_values($byId);

        // Total count of UNIQUE images. The fetch above is always LIMIT-capped
        // now (default or explicit), so an uncapped COUNT is required for an
        // accurate total_images value.
        $countStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM images i
            JOIN albums a ON a.id = i.album_id
            WHERE a.is_published = 1
              AND (:include_nsfw = 1 OR a.is_nsfw = 0)
              {$homeVisibilitySql}
        ");
        $countStmt->bindValue(':include_nsfw', $includeNsfw ? 1 : 0, \PDO::PARAM_INT);
        $countStmt->execute();
        $totalImages = (int) $countStmt->fetchColumn();

        // Spread images out so two photos from the same album are never adjacent on the
        // home grid (the DB order groups an album's images together, which looks like
        // repeated/identical photos). Applies to every home template that uses this path.
        if (!isset(self::ALBUM_ORDERS[$sort])) {
            $images = $this->interleaveByAlbum($images);
        }

        return [
            'images' => $images,
            'totalImages' => $totalImages,
            'hasMore' => $totalImages > count($images), // more remain only if not all loaded
        ];
    }

    /**
     * Reorder images so consecutive items come from different albums where possible.
     * Greedy "most-remaining-first, never repeat the previous album" scheduling — the
     * standard way to spread a multiset apart and minimise same-album adjacency.
     *
     * @param array<int,array<string,mixed>> $images
     * @return array<int,array<string,mixed>>
     */
    private function interleaveByAlbum(array $images): array
    {
        if (count($images) < 3) {
            return $images;
        }

        /** @var array<int|string,array<int,array<string,mixed>>> $buckets */
        $buckets = [];
        foreach ($images as $img) {
            $buckets[$img['album_id'] ?? 0][] = $img;
        }
        if (count($buckets) < 2) {
            return $images;
        }

        $result = [];
        $lastAlbum = null;
        $remaining = count($images);
        while ($remaining > 0) {
            $pick = null;
            $pickCount = -1;
            foreach ($buckets as $aid => $items) {
                $n = count($items);
                if ($n === 0) {
                    continue;
                }
                if ($aid === $lastAlbum) {
                    continue;
                }
                if ($n > $pickCount) {
                    $pickCount = $n;
                    $pick = $aid;
                }
            }
            // Only the previous album still has items — unavoidable, place it.
            if ($pick === null) {
                foreach ($buckets as $aid => $items) {
                    if (count($items) > 0) {
                        $pick = $aid;
                        break;
                    }
                }
            }
            $result[] = array_shift($buckets[$pick]);
            if (empty($buckets[$pick])) {
                unset($buckets[$pick]); // drop drained buckets so the scan stays ~O(n)
            }
            $lastAlbum = $pick;
            $remaining--;
        }

        return $result;
    }

    /**
     * Get more images for masonry progressive loading.
     * Ordered by newest albums first.
     *
     * @param array $excludeImageIds Image IDs already shown
     * @param int $limit Maximum images to return
     * @param bool $includeNsfw Include NSFW albums
     * @return array{images: array, hasMore: bool}
     */
    public function getMoreMasonryImages(
        array $excludeImageIds = [],
        int $limit = self::DEFAULT_BATCH_LIMIT,
        bool $includeNsfw = false
    ): array {
        $limit = max(1, min($limit, self::MAX_FETCH_LIMIT));
        $pdo = $this->db->pdo();
        $homeVisibilitySql = (new HomeAlbumVisibility($this->db))->eligibleSql();

        // Build exclude clause
        $excludeClause = '';
        $excludeIds = array_filter(array_map(intval(...), $excludeImageIds), fn ($id) => $id > 0);
        if ($excludeIds !== []) {
            $placeholders = implode(',', array_fill(0, count($excludeIds), '?'));
            $excludeClause = " AND i.id NOT IN ({$placeholders})";
        }

        // Base Query Structure
        $baseSql = "
            SELECT i.id, i.album_id, i.original_path, i.width, i.height, i.alt_text, i.caption,
                   a.title as album_title, a.published_at, a.slug as album_slug, a.excerpt as album_description,
                   GROUP_CONCAT(c.slug) as category_slugs
            FROM images i
            JOIN albums a ON a.id = i.album_id
            LEFT JOIN album_category ac ON ac.album_id = a.id
            LEFT JOIN categories c ON c.id = ac.category_id
            WHERE a.is_published = 1
              AND (? = 1 OR a.is_nsfw = 0)
              {$homeVisibilitySql}
        ";

        $sql = $baseSql . "
              {$excludeClause}
            GROUP BY i.id
            ORDER BY a.published_at DESC, a.id DESC, i.sort_order ASC, i.id ASC
            LIMIT ?
        ";

        $stmt = $pdo->prepare($sql);
        $paramIndex = 1;
        $stmt->bindValue($paramIndex++, $includeNsfw ? 1 : 0, \PDO::PARAM_INT);
        foreach ($excludeIds as $id) {
            $stmt->bindValue($paramIndex++, $id, \PDO::PARAM_INT);
        }
        $stmt->bindValue($paramIndex, $limit + 1, \PDO::PARAM_INT); // one extra tells whether more remain
        $stmt->execute();
        $images = $this->normalizeCategorySlugs($stmt->fetchAll(\PDO::FETCH_ASSOC));

        // Only photos not shown yet: repeating the first ones filled the batch
        // with photos the page drops as duplicates and never ended the loading.
        $hasMore = count($images) > $limit;
        $images = array_slice($images, 0, $limit);

        return [
            'images' => $images,
            'hasMore' => $hasMore,
        ];
    }

    /**
     * Get next batch of images prioritizing unrepresented albums.
     *
     * Algorithm:
     * 1. First, get images from albums NOT in excludeAlbumIds
     * 2. If batch not full, fill with random images excluding excludeImageIds
     *
     * @param array $excludeImageIds Image IDs already shown
     * @param array $excludeAlbumIds Album IDs already represented
     * @param int $limit Maximum images to return
     * @param bool $includeNsfw Include NSFW albums
     * @return array{images: array, newAlbumIds: int[], hasMore: bool}
     */
    public function getMoreImages(
        array $excludeImageIds = [],
        array $excludeAlbumIds = [],
        int $limit = self::DEFAULT_BATCH_LIMIT,
        bool $includeNsfw = false,
        ?string $template = null,
        string $sort = 'default'
    ): array {
        $limit = max(1, min($limit, self::MAX_FETCH_LIMIT));
        $pick = $this->pickAcrossAlbums($limit, $includeNsfw, $excludeImageIds, $excludeAlbumIds, null, $template, $sort);

        return [
            'images' => $pick['images'],
            'newAlbumIds' => $pick['newAlbumIds'],
            'hasMore' => $pick['available'] > count($pick['images']),
        ];
    }
}
