<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Support\Database;
use App\Services\BaseUrlService;
use App\Services\CacheTags;
use App\Services\CacheWarmService;
use App\Services\CustomFieldService;
use App\Services\PageCacheService;
use App\Services\SettingsService;
use App\Services\HomeAlbumVisibility;
use App\Services\ImageAttachmentService;
use App\Services\ImageJobQueue;
use App\Services\SitemapService;
use App\Support\Hooks;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

class AlbumsController extends BaseController
{
    private function fallbackCategory(): int
    {
        $this->db->execute($this->db->insertIgnoreKeyword() . " INTO categories(name, slug) VALUES('None', 'none')");
        $stmt = $this->db->pdo()->prepare("SELECT id FROM categories WHERE slug = 'none'");
        $stmt->execute();
        $id = (int)$stmt->fetchColumn();
        $stmt->closeCursor();
        return $id;
    }
    private const SLUG_MAX = 220;

    private ?CustomFieldService $customFieldService = null;
    private ?PageCacheService $pageCacheService = null;

    public function __construct(private readonly Database $db, private readonly Twig $view)
    {
        parent::__construct();
        try {
            $this->customFieldService = new CustomFieldService($this->db->pdo());
        } catch (\Throwable) {
            // Service unavailable, continue without custom fields
        }
    }

    /**
     * Invalidate page caches when album content changes.
     * Called after album create/update/delete to ensure fresh data.
     * Uses tag-based invalidation for efficient bulk cache clearing.
     * Home and galleries are then re-warmed (synchronously with auto_warm,
     * otherwise after the response). The album page itself is keyed by id and
     * rebuilt on its next anonymous visit, so a rename needs no extra handling.
     *
     * @param string|null $albumSlug Current album slug to invalidate
     * @param int|null $albumId Album ID for tag-based invalidation
     * @param string[]|null $invalidationTags Tags captured before a destructive mutation
     */
    private function invalidatePageCaches(?string $albumSlug = null, ?int $albumId = null, ?array $invalidationTags = null, bool $allowStaleHome = true): void
    {
        // Publication, protection and tag changes alter the header tag menu.
        \App\Services\NavigationService::invalidateTagsCache();
        try {
            $settings = new SettingsService($this->db);
            if (!$this->pageCacheService instanceof \App\Services\PageCacheService) {
                $this->pageCacheService = new PageCacheService($settings, $this->db);
            }

            // Use tag-based invalidation for efficient bulk clearing
            if ($albumId !== null) {
                $tags = $invalidationTags ?? $this->albumInvalidationTags($albumId);
                $this->pageCacheService->invalidateByTags(array_unique($tags));
            } else {
                // Fallback to direct invalidation if no album ID
                $this->pageCacheService->invalidate('home');
                $this->pageCacheService->invalidate('galleries');
            }

            // Warmed entries may predate tag registration; cover every listing key.
            $this->pageCacheService->invalidateHome($allowStaleHome);
            $this->pageCacheService->invalidateGalleries();
            if ($albumId !== null) {
                $this->pageCacheService->invalidate(PageCacheService::albumPageKey($albumId));
            }

            // Invalidate specific album if slug provided
            if ($albumSlug !== null) {
                $this->pageCacheService->invalidateAlbum($albumSlug);
            }

            // Drop the galleries filter-options cache — same file used by
            // GalleriesController::getFilterOptions() (storage/cache/filter_options.cache)
            @unlink(dirname(__DIR__, 3) . '/storage/cache/filter_options.cache');

            // Auto-warm: regenerate cache if setting is enabled (synchronous,
            // the admin request waits for the rebuild). When disabled, still
            // schedule a BACKGROUND warm after the response: invalidation is
            // soft (stale-while-revalidate), so without it the next visitor —
            // usually the admin checking their change — got the OLD page once.
            $autoWarm = (bool) $settings->get('cache.auto_warm', false);
            if ($autoWarm) {
                $warmService = new CacheWarmService($this->db);
                $warmService->warmHome();
                $warmService->warmGalleries();
            } else {
                CacheWarmService::scheduleWarm($this->db, ['home', 'galleries']);
            }
        } catch (\Throwable) {
            // Cache invalidation/warming failure should not break admin operations
        }
    }

    /** @return string[] Album and category tags, captured before deletion if necessary. */
    private function albumInvalidationTags(int $albumId): array
    {
        // Collect all categories from pivot table (multi-category support)
        $categoryIds = [];
        try {
            $pivotStmt = $this->db->pdo()->prepare('SELECT category_id FROM album_category WHERE album_id = ?');
            $pivotStmt->execute([$albumId]);
            $categoryIds = array_map(intval(...), $pivotStmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
        } catch (\Throwable) {
            // Schema legacy: pivot table may not exist yet
        }
        // Fallback to legacy albums.category_id if pivot is empty
        if ($categoryIds === []) {
            $fallbackStmt = $this->db->pdo()->prepare('SELECT category_id FROM albums WHERE id = ?');
            $fallbackStmt->execute([$albumId]);
            $fbId = (int)($fallbackStmt->fetchColumn() ?: 0);
            if ($fbId > 0) {
                $categoryIds[] = $fbId;
            }
        }
        $tags = CacheTags::albumRelated($albumId);
        foreach ($categoryIds as $cid) {
            if ($cid > 0) {
                $tags[] = CacheTags::category($cid);
            }
        }
        return array_values(array_unique($tags));
    }

    private function getAlbumSlug(int $albumId): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT slug FROM albums WHERE id = ?');
        $stmt->execute([$albumId]);
        return $stmt->fetchColumn() ?: null;
    }

    /**
     * Regenerate the XML sitemap after a change that alters what is publicly
     * listed (album publish/unpublish/delete, image add/remove) so it never
     * goes stale between manual "Generate sitemap" runs.
     *
     * Best-effort and fully isolated: any failure is swallowed so it can never
     * block or break the admin action that triggered it.
     */
    private function regenerateSitemap(): void
    {
        try {
            $settings = new SettingsService($this->db);
            if (!SettingsService::boolean($settings->get('seo.sitemap_enabled', true), true)) {
                return;
            }
            $canonical = trim((string) ($settings->get('seo.canonical_base_url', '') ?? ''));
            $baseUrl = $canonical !== '' ? rtrim($canonical, '/') : BaseUrlService::getCurrentBaseUrl();
            $publicPath = dirname(__DIR__, 3) . '/public';

            (new SitemapService($this->db, $baseUrl, $publicPath))->generate();
        } catch (\Throwable) {
            // Never block the admin action on sitemap regeneration.
        }
    }

    public function index(Request $request, Response $response): Response
    {
        $page = max(1, (int)($request->getQueryParams()['page'] ?? 1));
        $perPage = 10;
        $params = $request->getQueryParams();
        $search = trim((string)($params['search'] ?? ''));
        $category = max(0, (int)($params['category'] ?? 0));
        $status = in_array($params['status'] ?? '', ['published','draft'], true) ? $params['status'] : '';
        $this->repairEmptySlugs();
        (new \App\Services\DataRepairService($this->db))->runPending();

        $pdo = $this->db->pdo();
        $conditions = [];
        $bindings = [];
        if ($search !== '') {
            $conditions[] = "(a.title LIKE :title ESCAPE '!' OR a.slug LIKE :slug ESCAPE '!')";
            $bindings[':title'] = $bindings[':slug'] = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        if ($status !== '') {
            $conditions[] = 'a.is_published = :published';
            $bindings[':published'] = (int)($status === 'published');
        }
        if ($category) {
            $conditions[] = '(a.category_id = :primaryCat OR EXISTS (SELECT 1 FROM album_category ac WHERE ac.album_id = a.id AND ac.category_id = :otherCat))';
            $bindings[':primaryCat'] = $bindings[':otherCat'] = $category;
        }
        $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $count = $pdo->prepare('SELECT COUNT(*) FROM albums a JOIN categories c ON c.id = a.category_id' . $where);
        $count->execute($bindings);
        $total = (int)$count->fetchColumn();
        $page = min($page, max(1, (int)ceil($total / $perPage)));
        $offset = ($page - 1) * $perPage;
        $orderParam = strtolower((string)($request->getQueryParams()['order'] ?? 'manual'));
        $orderParam = in_array($orderParam, ['manual','date'], true) ? $orderParam : 'manual';
        $orderBy = $orderParam === 'date'
            ? ($this->db->orderByNullsLast('a.published_at') . ' DESC, a.sort_order ASC')
            : ('a.sort_order ASC, ' . $this->db->orderByNullsLast('a.published_at') . ' DESC');
        $stmt = $pdo->prepare("SELECT a.id, a.title, a.slug, a.is_published, a.published_at, c.name AS category,
                               (SELECT COUNT(*) FROM images photos WHERE photos.album_id = a.id) AS photo_count,
                               iv.path AS cover_path
                               FROM albums a JOIN categories c ON c.id = a.category_id
                               LEFT JOIN images i ON i.id = a.cover_image_id
                               LEFT JOIN image_variants iv ON iv.id = (
                                   SELECT iv2.id
                                   FROM image_variants iv2
                                   WHERE iv2.image_id = i.id AND iv2.variant = 'sm'
                                   ORDER BY CASE iv2.format
                                       WHEN 'jpg' THEN 1
                                       WHEN 'webp' THEN 2
                                       WHEN 'avif' THEN 3
                                       ELSE 4
                                   END, iv2.id
                                   LIMIT 1
                               )
                               {$where}
                               ORDER BY {$orderBy}, a.id ASC
                               LIMIT :limit OFFSET :offset");
        foreach ($bindings as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $stmt->closeCursor();
        $storageUsage = (new \App\Services\AlbumStorageService($pdo))->usage(array_column($rows, 'id'));
        foreach ($rows as &$row) {
            $row['storage'] = $storageUsage[(int)$row['id']];
        }
        unset($row);

        $pages = (int)ceil(($total) / $perPage);
        $pagination = [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'pages' => $pages,
            'has_next' => $page < $pages,
            'has_prev' => $page > 1,
        ];
        return $this->view->render($response, 'admin/albums/index.twig', [
            'items' => $rows,
            'page' => $page,
            'pages' => $pages,
            'pagination' => $pagination,
            'order_mode' => $orderParam,
            'filters' => compact('search', 'status', 'category') + ['order' => $orderParam],
            'categories' => $pdo->query('SELECT id, name FROM categories ORDER BY name')->fetchAll(),
            'filtered' => (bool)$conditions,
            'csrf' => $_SESSION['csrf'] ?? ''
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $pdo = $this->db->pdo();
        $cats = $pdo->query('SELECT id, name, slug FROM categories ORDER BY COALESCE(parent_id, 0), sort_order, name')->fetchAll();
        $tags = $pdo->query('SELECT id, name FROM tags ORDER BY name')->fetchAll();

        // Load templates if table exists (core + custom)
        $templates = [];
        try {
            $templates = (new \App\Services\TemplateService($this->db))->getGalleryTemplatesForDropdown();
        } catch (\Throwable) {
            // Templates table doesn't exist yet, continue without templates
        }
        // Load equipment data
        $cameras = $pdo->query('SELECT id, make, model FROM cameras ORDER BY make, model')->fetchAll();
        $lenses = $pdo->query('SELECT id, brand, model FROM lenses ORDER BY brand, model')->fetchAll();
        $films = $pdo->query('SELECT id, brand, name FROM films ORDER BY brand, name')->fetchAll();
        $developers = $pdo->query('SELECT id, name FROM developers ORDER BY name')->fetchAll();
        $labs = $pdo->query('SELECT id, name FROM labs ORDER BY name')->fetchAll();

        // Load locations (optional table)
        try {
            $locations = $pdo->query('SELECT id, name FROM locations ORDER BY name')->fetchAll();
        } catch (\Throwable) {
            $locations = [];
        }

        // Load custom field types and values
        $customFieldTypes = [];
        $customFieldValues = [];
        if ($this->customFieldService) {
            try {
                $customFieldTypes = $this->customFieldService->getFieldTypes(includeSystem: false);
                foreach ($customFieldTypes as $type) {
                    $customFieldValues[$type['id']] = $this->customFieldService->getFieldValues((int)$type['id']);
                }
            } catch (\Throwable) {
                // Custom fields table may not exist yet
            }
        }

        $settingsService = new SettingsService($this->db);
        $defaultAlbumPageTemplate = (string)($settingsService->get('gallery.page_template', 'classic') ?? 'classic');
        $albumPageTemplates = $this->getAlbumPageTemplates();

        return $this->view->render($response, 'admin/albums/create.twig', [
            'categories' => $cats,
            'tags' => $tags,
            'templates' => $templates,
            'album_page_templates' => $albumPageTemplates,
            'default_album_page_template' => $defaultAlbumPageTemplate,
            'cameras' => $cameras,
            'lenses' => $lenses,
            'films' => $films,
            'developers' => $developers,
            'labs' => $labs,
            'locations' => $locations,
            'customFieldTypes' => $customFieldTypes,
            'customFieldValues' => $customFieldValues,
            'csrf' => $_SESSION['csrf'] ?? ''
        ]);
    }

    public function store(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $accept = $request->getHeaderLine('Accept');
            if (str_contains($accept, 'application/json')) {
                return $this->csrfErrorJson($response);
            }
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/albums/create'))->withStatus(302);
        }

        $d = (array)$request->getParsedBody();
        $title = trim((string)($d['title'] ?? ''));
        $slug = trim((string)($d['slug'] ?? ''));
        $categoryIds = array_values(array_filter(array_map(intval(...), (array)($d['categories'] ?? [])), static fn ($id) => $id > 0));
        $category_id = (int)($d['category_id'] ?? ($categoryIds[0] ?? 0));
        $excerpt = trim(strip_tags((string)($d['excerpt'] ?? ''))) ?: null;
        $bodyRaw = trim((string)($d['body'] ?? '')) ?: null;
        $body = $bodyRaw ? \App\Support\Sanitizer::html($bodyRaw) : null;
        $shoot_date = (string)($d['shoot_date'] ?? '') ?: null;
        $show_date = isset($d['show_date']) ? 1 : 0;
        $is_published = isset($d['is_published']) ? 1 : 0;
        $sort_order = (int)($d['sort_order'] ?? 0);
        $templateSelection = $this->normalizeTemplateSelection($d['template_id'] ?? null);
        $template_id = $templateSelection['template_id'];
        $custom_template_id = $templateSelection['custom_template_id'];
        $albumPageTemplate = $this->normalizeAlbumPageTemplate((string)($d['album_page_template'] ?? ''));
        $tagIds = array_map(intval(...), (array)($d['tags'] ?? []));
        $allow_downloads = isset($d['allow_downloads']) ? 1 : 0;
        $is_nsfw = isset($d['is_nsfw']) ? 1 : 0;
        $allow_template_switch = isset($d['allow_template_switch']) ? 1 : 0;
        $show_equipment = isset($d['show_equipment']) ? 1 : 0;
        $passwordRaw = (string)($d['password'] ?? '');
        $password_hash = $passwordRaw !== '' ? password_hash($passwordRaw, PASSWORD_ARGON2ID) : null;
        $cameraIds = array_map(intval(...), (array)($d['cameras'] ?? []));
        $lensIds = array_map(intval(...), (array)($d['lenses'] ?? []));
        $filmIds = array_map(intval(...), (array)($d['films'] ?? []));
        $developerIds = array_map(intval(...), (array)($d['developers'] ?? []));
        $labIds = array_map(intval(...), (array)($d['labs'] ?? []));
        $locationIds = array_map(intval(...), (array)($d['locations'] ?? []));

        // SEO fields for new albums (set defaults)
        $seoTitle = trim((string)($d['seo_title'] ?? '')) ?: null;
        $seoDescription = trim((string)($d['seo_description'] ?? '')) ?: null;
        $seoKeywords = trim((string)($d['seo_keywords'] ?? '')) ?: null;
        $ogTitle = trim((string)($d['og_title'] ?? '')) ?: null;
        $ogDescription = trim((string)($d['og_description'] ?? '')) ?: null;
        $ogImagePath = trim((string)($d['og_image_path'] ?? '')) ?: null;
        $schemaType = trim((string)($d['schema_type'] ?? 'ImageGallery'));
        $schemaData = trim((string)($d['schema_data'] ?? '')) ?: null;
        $canonicalUrl = trim((string)($d['canonical_url'] ?? '')) ?: null;
        // Robots directives. The create form has no technical-SEO block and API
        // callers may omit it: an ABSENT block must mean the column default
        // (index,follow), not noindex. With a bare isset() every album created
        // from the admin was persisted noindex,nofollow — de-indexed and dropped
        // from the sitemap until someone re-saved it from the edit form.
        $hasRobotsBlock = array_key_exists('robots_present', $d) || array_key_exists('seo_title', $d);
        $robotsIndex = $hasRobotsBlock ? (isset($d['robots_index']) ? 1 : 0) : 1;
        $robotsFollow = $hasRobotsBlock ? (isset($d['robots_follow']) ? 1 : 0) : 1;

        // Custom equipment fields
        $customCameras = trim((string)($d['custom_cameras'] ?? '')) ?: null;
        $customLenses = trim((string)($d['custom_lenses'] ?? '')) ?: null;
        $customFilms = trim((string)($d['custom_films'] ?? '')) ?: null;
        $customDevelopers = trim((string)($d['custom_developers'] ?? '')) ?: null;
        $customLabs = trim((string)($d['custom_labs'] ?? '')) ?: null;

        if (!\App\Services\TemplateService::usesGalleryPicker($albumPageTemplate)) {
            $allow_template_switch = 0;
        }

        if ($title === '') {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.title_category_required')];
            return $response->withHeader('Location', $this->redirect('/admin/albums/create'))->withStatus(302);
        }
        [$title, $seoTitle, $ogTitle, $ogImagePath, $canonicalUrl, $schemaType] = $this->fitAlbumFields([
            'title' => $title, 'seo_title' => $seoTitle, 'og_title' => $ogTitle,
            'og_image_path' => $ogImagePath, 'canonical_url' => $canonicalUrl, 'schema_type' => $schemaType,
        ], []);
        $slug = substr(\App\Support\Str::slugOr($slug !== '' ? $slug : $title, 'album'), 0, self::SLUG_MAX);
        $published_at = $is_published ? date('Y-m-d H:i:s') : null;
        $pdo = $this->db->pdo();

        try {
            // H7: Wrap slug check + album creation + pivot inserts in transaction
            $pdo->beginTransaction();
            if ($category_id <= 0) { $category_id = $this->fallbackCategory(); }
            $slug = $this->uniqueSlug($slug);

            // The shorter statements are for schemas older than these columns.
            $this->executeForSchema([
                ['INSERT INTO albums(title, slug, category_id, excerpt, body, shoot_date, show_date, is_published, published_at, sort_order, template_id, custom_template_id, album_page_template, custom_cameras, custom_lenses, custom_films, custom_developers, custom_labs, allow_downloads, is_nsfw, allow_template_switch, password_hash, seo_title, seo_description, seo_keywords, og_title, og_description, og_image_path, schema_type, schema_data, canonical_url, robots_index, robots_follow) VALUES(:t,:s,:c,:e,:b,:sd,:sh,:p,:pa,:o,:ti,:cti,:apt,:cc,:cl,:cf,:cd,:clab,:dl,:nsfw,:ats,:ph,:seo_title,:seo_desc,:seo_kw,:og_title,:og_desc,:og_img,:schema_type,:schema_data,:canonical_url,:robots_index,:robots_follow)', [
                    ':t' => $title,':s' => $slug,':c' => $category_id,':e' => $excerpt,':b' => $body,':sd' => $shoot_date,':sh' => $show_date,':p' => $is_published,':pa' => $published_at,':o' => $sort_order,':ti' => $template_id, ':cti' => $custom_template_id, ':apt' => $albumPageTemplate,':cc' => $customCameras,':cl' => $customLenses,':cf' => $customFilms,':cd' => $customDevelopers,':clab' => $customLabs, ':dl' => $allow_downloads, ':nsfw' => $is_nsfw, ':ats' => $allow_template_switch, ':ph' => $password_hash,
                    ':seo_title' => $seoTitle, ':seo_desc' => $seoDescription, ':seo_kw' => $seoKeywords,
                    ':og_title' => $ogTitle, ':og_desc' => $ogDescription, ':og_img' => $ogImagePath,
                    ':schema_type' => $schemaType, ':schema_data' => $schemaData, ':canonical_url' => $canonicalUrl,
                    ':robots_index' => $robotsIndex, ':robots_follow' => $robotsFollow
                ]],
                ['INSERT INTO albums(title, slug, category_id, excerpt, body, shoot_date, show_date, is_published, published_at, sort_order, template_id, allow_downloads, is_nsfw, allow_template_switch, password_hash) VALUES(:t,:s,:c,:e,:b,:sd,:sh,:p,:pa,:o,:ti,:dl,:nsfw,:ats,:ph)',
                    [':t' => $title,':s' => $slug,':c' => $category_id,':e' => $excerpt,':b' => $body,':sd' => $shoot_date,':sh' => $show_date,':p' => $is_published,':pa' => $published_at,':o' => $sort_order,':ti' => $template_id, ':dl' => $allow_downloads, ':nsfw' => $is_nsfw, ':ats' => $allow_template_switch, ':ph' => $password_hash]],
                ['INSERT INTO albums(title, slug, category_id, excerpt, body, shoot_date, show_date, is_published, published_at, sort_order, allow_downloads) VALUES(:t,:s,:c,:e,:b,:sd,:sh,:p,:pa,:o,:dl)',
                    [':t' => $title,':s' => $slug,':c' => $category_id,':e' => $excerpt,':b' => $body,':sd' => $shoot_date,':sh' => $show_date,':p' => $is_published,':pa' => $published_at,':o' => $sort_order, ':dl' => $allow_downloads]],
            ]);
            $albumId = (int)$pdo->lastInsertId();

            // Presentation flag only: the equipment metadata itself is always
            // saved. Written on its own so an install whose schema predates the
            // column still creates the album (the block then stays visible).
            try {
                $pdo->prepare('UPDATE albums SET show_equipment = :se WHERE id = :id')
                    ->execute([':se' => $show_equipment, ':id' => $albumId]);
            } catch (\Throwable) {
                // ignore if column not present
            }

            $cats = array_unique(array_filter(array_map(intval(...), array_merge([$category_id], $categoryIds))));
            if ($cats) {
                $sql = $this->db->insertIgnoreKeyword() . ' INTO album_category(album_id, category_id) VALUES(:a,:c)';
                $catStmt = $pdo->prepare($sql);
                foreach ($cats as $cid) {
                    $catStmt->execute([':a' => $albumId, ':c' => $cid]);
                }
            }
            if ($tagIds) {
                $tagSql = $this->db->insertIgnoreKeyword() . ' INTO album_tag(album_id, tag_id) VALUES (:a, :t)';
                $tagStmt = $pdo->prepare($tagSql);
                foreach (array_unique($tagIds) as $tid) {
                    $tagStmt->execute([':a' => $albumId, ':t' => $tid]);
                }
            }

            // Store equipment associations
            try {
                if ($cameraIds) {
                    $cameraSql = $this->db->insertIgnoreKeyword() . ' INTO album_camera(album_id, camera_id) VALUES (:a, :c)';
                    $cameraStmt = $pdo->prepare($cameraSql);
                    foreach (array_unique($cameraIds) as $cid) {
                        $cameraStmt->execute([':a' => $albumId, ':c' => $cid]);
                    }
                }

                if ($lensIds) {
                    $lensSql = $this->db->insertIgnoreKeyword() . ' INTO album_lens(album_id, lens_id) VALUES (:a, :l)';
                    $lensStmt = $pdo->prepare($lensSql);
                    foreach (array_unique($lensIds) as $lid) {
                        $lensStmt->execute([':a' => $albumId, ':l' => $lid]);
                    }
                }

                if ($filmIds) {
                    $filmSql = $this->db->insertIgnoreKeyword() . ' INTO album_film(album_id, film_id) VALUES (:a, :f)';
                    $filmStmt = $pdo->prepare($filmSql);
                    foreach (array_unique($filmIds) as $fid) {
                        $filmStmt->execute([':a' => $albumId, ':f' => $fid]);
                    }
                }

                if ($developerIds) {
                    $developerSql = $this->db->insertIgnoreKeyword() . ' INTO album_developer(album_id, developer_id) VALUES (:a, :d)';
                    $developerStmt = $pdo->prepare($developerSql);
                    foreach (array_unique($developerIds) as $did) {
                        $developerStmt->execute([':a' => $albumId, ':d' => $did]);
                    }
                }

                if ($labIds) {
                    $labSql = $this->db->insertIgnoreKeyword() . ' INTO album_lab(album_id, lab_id) VALUES (:a, :l)';
                    $labStmt = $pdo->prepare($labSql);
                    foreach (array_unique($labIds) as $lid) {
                        $labStmt->execute([':a' => $albumId, ':l' => $lid]);
                    }
                }
                // Locations pivot
                if ($locationIds) {
                    $locSql = $this->db->insertIgnoreKeyword() . ' INTO album_location(album_id, location_id) VALUES (:a, :l)';
                    $locStmt = $pdo->prepare($locSql);
                    foreach (array_unique($locationIds) as $lid) {
                        $locStmt->execute([':a' => $albumId, ':l' => $lid]);
                    }
                }
            } catch (\Throwable $e) {
                // Equipment tables might not exist yet, continue without error
            }

            // Save custom field data
            if ($this->customFieldService) {
                try {
                    $customFields = (array)($d['custom_fields'] ?? []);
                    $optionMark = $this->customFieldOptionMark($d);
                    foreach ($customFields as $typeId => $values) {
                        // Filter empty values, keep both numeric IDs and string values
                        $values = array_filter((array)$values, fn ($v) => $v !== '' && $v !== null);
                        if ($values !== []) {
                            $this->customFieldService->setAlbumMetadata($albumId, (int)$typeId, array_values($values), $optionMark);
                        }
                    }
                } catch (\Throwable) {
                    // Custom fields table may not exist yet
                }
            }

            (new HomeAlbumVisibility($this->db))->save($albumId, isset($d['hide_from_home']));
            $pdo->commit();

            // Invalidate page caches
            $this->invalidatePageCaches($slug, $albumId);

            // A new album (possibly created already-published) may change what
            // the sitemap lists — refresh it.
            $this->regenerateSitemap();

            // Let plugins observe album creation (e.g. analytics-pro).
            \App\Support\Hooks::doAction('album_created', (int)$albumId, [
                'title' => (string)($d['title'] ?? ''),
                'slug' => $slug,
            ]);

            // If client expects JSON, return album id for AJAX flows (e.g., upload on create)
            $accept = $request->getHeaderLine('Accept');
            if (str_contains($accept, 'application/json')) {
                $payload = json_encode(['ok' => true,'id' => $albumId,'redirect' => $this->redirect("/admin/albums/{$albumId}/edit")], JSON_UNESCAPED_SLASHES);
                $response->getBody()->write($payload);
                return $response->withHeader('Content-Type', 'application/json');
            }
            $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.album_created')];
            return $response->withHeader('Location', $this->redirect('/admin/albums'))->withStatus(302);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $accept = $request->getHeaderLine('Accept');
            if (str_contains($accept, 'application/json')) {
                $response->getBody()->write(json_encode(['ok' => false,'error' => $e->getMessage()]));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.error_generic') . ': ' . $e->getMessage()];
            return $response->withHeader('Location', $this->redirect('/admin/albums/create'))->withStatus(302);
        }
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $id = (int)($args['id'] ?? 0);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM albums WHERE id=:id');
        $stmt->execute([':id' => $id]);
        $item = $stmt->fetch();
        if (!$item) {
            $response->getBody()->write(trans('admin.flash.album_not_found'));
            return $response->withStatus(404);
        }
        // Add password flag for template (checks password_hash existence)
        $item['password'] = !empty($item['password_hash']);
        $item['hide_from_home'] = (new HomeAlbumVisibility($this->db))->isHidden($id);
        $item['template_id'] = $this->formatTemplateSelection(
            $item['template_id'] ?? null,
            $item['custom_template_id'] ?? null
        );

        $cats = $pdo->query('SELECT id, name, slug FROM categories ORDER BY COALESCE(parent_id, 0), sort_order, name')->fetchAll();
        $tags = $pdo->query('SELECT id, name FROM tags ORDER BY name')->fetchAll();

        // Load templates if table exists (core + custom)
        $templates = [];
        try {
            $templates = (new \App\Services\TemplateService($this->db))->getGalleryTemplatesForDropdown();
        } catch (\Throwable $e) {
            // Templates table doesn't exist yet, continue without templates
        }

        $settingsService = new SettingsService($this->db);
        $defaultAlbumPageTemplate = (string)($settingsService->get('gallery.page_template', 'classic') ?? 'classic');
        $albumPageTemplates = $this->getAlbumPageTemplates();

        // Load equipment data
        $cameras = $pdo->query('SELECT id, make, model FROM cameras ORDER BY make, model')->fetchAll();
        $lenses = $pdo->query('SELECT id, brand, model FROM lenses ORDER BY brand, model')->fetchAll();
        $films = $pdo->query('SELECT id, brand, name FROM films ORDER BY brand, name')->fetchAll();
        $developers = $pdo->query('SELECT id, name FROM developers ORDER BY name')->fetchAll();
        $labs = $pdo->query('SELECT id, name FROM labs ORDER BY name')->fetchAll();

        // Load locations
        try {
            $locations = $pdo->query('SELECT id, name FROM locations ORDER BY name')->fetchAll();
        } catch (\Throwable) {
            $locations = [];
        }

        $curTags = $pdo->prepare('SELECT tag_id FROM album_tag WHERE album_id = :a');
        $curTags->execute([':a' => $id]);
        $tagIds = array_map(intval(...), array_column($curTags->fetchAll(), 'tag_id'));
        $curCatsStmt = $pdo->prepare('SELECT category_id FROM album_category WHERE album_id = :a');
        $curCatsStmt->execute([':a' => $id]);
        $baseCats = $item['category_id'] ? [(int)$item['category_id']] : [];
        $additionalCats = array_column($curCatsStmt->fetchAll() ?: [], 'category_id');
        $categoryIds = array_values(array_unique(array_map(intval(...), array_merge($baseCats, $additionalCats))));

        // Load current equipment associations
        $cameraIds = [];
        $lensIds = [];
        $filmIds = [];
        $developerIds = [];
        $labIds = [];
        $locationIds = [];

        try {
            $cameraStmt = $pdo->prepare('SELECT camera_id FROM album_camera WHERE album_id = :a');
            $cameraStmt->execute([':a' => $id]);
            $cameraIds = array_map(intval(...), array_column($cameraStmt->fetchAll(), 'camera_id'));

            $lensStmt = $pdo->prepare('SELECT lens_id FROM album_lens WHERE album_id = :a');
            $lensStmt->execute([':a' => $id]);
            $lensIds = array_map(intval(...), array_column($lensStmt->fetchAll(), 'lens_id'));

            $filmStmt = $pdo->prepare('SELECT film_id FROM album_film WHERE album_id = :a');
            $filmStmt->execute([':a' => $id]);
            $filmIds = array_map(intval(...), array_column($filmStmt->fetchAll(), 'film_id'));

            $developerStmt = $pdo->prepare('SELECT developer_id FROM album_developer WHERE album_id = :a');
            $developerStmt->execute([':a' => $id]);
            $developerIds = array_map(intval(...), array_column($developerStmt->fetchAll(), 'developer_id'));

            $labStmt = $pdo->prepare('SELECT lab_id FROM album_lab WHERE album_id = :a');
            $labStmt->execute([':a' => $id]);
            $labIds = array_map(intval(...), array_column($labStmt->fetchAll(), 'lab_id'));
            // Locations
            try {
                $locStmt = $pdo->prepare('SELECT location_id FROM album_location WHERE album_id = :a');
                $locStmt->execute([':a' => $id]);
                $locationIds = array_map(intval(...), array_column($locStmt->fetchAll(), 'location_id'));
            } catch (\Throwable) {
                $locationIds = [];
            }
        } catch (\Throwable) {
            // Equipment tables might not exist yet
        }

        // Load custom field types and values
        $customFieldTypes = [];
        $customFieldValues = [];
        $albumCustomFields = [];
        if ($this->customFieldService) {
            try {
                $customFieldTypes = $this->customFieldService->getFieldTypes(includeSystem: false);
                foreach ($customFieldTypes as $type) {
                    $customFieldValues[$type['id']] = $this->customFieldService->getFieldValues((int)$type['id']);
                }
                // Load current album's custom field data
                $albumCustomFields = $this->customFieldService->getAlbumMetadata($id);
            } catch (\Throwable) {
                // Custom fields table may not exist yet
            }
        }

        $imgsStmt = $pdo->prepare("SELECT i.id, i.original_path, i.created_at, i.sort_order,
                                   i.alt_text, i.caption, i.width, i.height,
                                   i.camera_id, i.lens_id, i.film_id, i.developer_id, i.lab_id, i.location_id,
                                   i.custom_camera, i.custom_lens, i.custom_film,
                                   i.iso, i.shutter_speed, i.aperture,
                                   iv.path AS preview_path
                                   FROM images i
                                   LEFT JOIN image_variants iv ON iv.image_id = i.id AND iv.variant = 'sm' AND iv.format = 'jpg'
                                   WHERE i.album_id=:a
                                   ORDER BY i.sort_order ASC, i.id ASC");
        $imgsStmt->execute([':a' => $id]);
        $images = $imgsStmt->fetchAll();

        // Add base path to preview paths for subdirectory installations
        foreach ($images as &$image) {
            if (isset($image['preview_path']) && str_starts_with($image['preview_path'], '/')) {
                $image['preview_path'] = $this->basePath . $image['preview_path'];
            }
            if (isset($image['original_path']) && str_starts_with($image['original_path'], '/')) {
                $image['original_path'] = $this->basePath . $image['original_path'];
            }
        }
        return $this->view->render($response, 'admin/albums/edit.twig', [
            'item' => $item,
            'upload_max_pixels' => \App\Services\UploadService::MAX_IMAGE_PIXELS,
            'upload_max_bytes' => \App\Services\UploadService::maxUploadBytes(),
            'categories' => $cats,
            'tags' => $tags,
            'templates' => $templates,
            'album_page_templates' => $albumPageTemplates,
            'default_album_page_template' => $defaultAlbumPageTemplate,
            'has_published_layout' => (new \App\Services\AlbumLayoutService($this->db))->published($id) !== null,
            'cameras' => $cameras,
            'lenses' => $lenses,
            'films' => $films,
            'developers' => $developers,
            'labs' => $labs,
            'locations' => $locations,
            'tagIds' => $tagIds,
            'categoryIds' => $categoryIds,
            'cameraIds' => $cameraIds,
            'lensIds' => $lensIds,
            'filmIds' => $filmIds,
            'developerIds' => $developerIds,
            'labIds' => $labIds,
            'locationIds' => $locationIds,
            'images' => $images,
            'customFieldTypes' => $customFieldTypes,
            'customFieldValues' => $customFieldValues,
            'albumCustomFields' => $albumCustomFields,
            'csrf' => $_SESSION['csrf'] ?? ''
        ]);
    }

    public function updateImageMeta(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $accept = $request->getHeaderLine('Accept');
            if (str_contains($accept, 'application/json')) {
                return $this->csrfErrorJson($response);
            }
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/albums'))->withStatus(302);
        }

        $albumId = (int)($args['id'] ?? 0);
        $imageId = (int)($args['imageId'] ?? 0);
        $d = (array)$request->getParsedBody();
        $pdo = $this->db->pdo();

        $fields = [
            'alt_text' => $d['alt_text'] ?? null,
            'caption' => $d['caption'] ?? null,
            'camera_id' => ($d['camera_id'] ?? '') !== '' ? (int)$d['camera_id'] : null,
            'lens_id' => ($d['lens_id'] ?? '') !== '' ? (int)$d['lens_id'] : null,
            'film_id' => ($d['film_id'] ?? '') !== '' ? (int)$d['film_id'] : null,
            'developer_id' => ($d['developer_id'] ?? '') !== '' ? (int)$d['developer_id'] : null,
            'lab_id' => ($d['lab_id'] ?? '') !== '' ? (int)$d['lab_id'] : null,
            'location_id' => ($d['location_id'] ?? '') !== '' ? (int)$d['location_id'] : null,
            'custom_camera' => trim((string)($d['custom_camera'] ?? '')) ?: null,
            'custom_lens' => trim((string)($d['custom_lens'] ?? '')) ?: null,
            'custom_film' => trim((string)($d['custom_film'] ?? '')) ?: null,
            'iso' => ($d['iso'] ?? '') !== '' ? (int)$d['iso'] : null,
            'shutter_speed' => $d['shutter_speed'] ?? null,
            'aperture' => ($d['aperture'] ?? '') !== '' ? (float)$d['aperture'] : null,
        ];

        $setParts = [];
        $params = [];
        foreach ($fields as $col => $val) {
            $setParts[] = "$col = :$col";
            $params[":$col"] = $val;
        }
        $params[':id'] = $imageId;
        $params[':album'] = $albumId;
        $sql = 'UPDATE images SET ' . implode(', ', $setParts) . ' WHERE id = :id AND album_id = :album';
        $pdo->prepare($sql)->execute($params);
        $this->invalidatePageCaches($this->getAlbumSlug($albumId), $albumId);

        $accept = $request->getHeaderLine('Accept');
        if (str_contains($accept, 'application/json')) {
            $response->getBody()->write(json_encode(['ok' => true]));
            return $response->withHeader('Content-Type', 'application/json');
        }
        $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.image_updated')];
        return $response->withHeader('Location', $this->basePath . '/admin/albums/'.$albumId.'/edit')->withStatus(302);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int)($args['id'] ?? 0);

        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/albums/'.$id.'/edit'))->withStatus(302);
        }

        $d = (array)$request->getParsedBody();
        $title = trim((string)($d['title'] ?? ''));
        $slug = trim((string)($d['slug'] ?? ''));
        $categoryIds = array_values(array_filter(array_map(intval(...), (array)($d['categories'] ?? [])), static fn ($id) => $id > 0));
        $category_id = (int)($d['category_id'] ?? ($categoryIds[0] ?? 0));
        $excerpt = trim(strip_tags((string)($d['excerpt'] ?? ''))) ?: null;
        $bodyRaw = trim((string)($d['body'] ?? '')) ?: null;
        $body = $bodyRaw ? \App\Support\Sanitizer::html($bodyRaw) : null;
        $shoot_date = (string)($d['shoot_date'] ?? '') ?: null;
        $show_date = isset($d['show_date']) ? 1 : 0;
        $is_published = isset($d['is_published']) ? 1 : 0;
        $sort_order = (int)($d['sort_order'] ?? 0);
        $templateSelection = $this->normalizeTemplateSelection($d['template_id'] ?? null);
        $template_id = $templateSelection['template_id'];
        $custom_template_id = $templateSelection['custom_template_id'];
        $albumPageTemplate = $this->normalizeAlbumPageTemplate((string)($d['album_page_template'] ?? ''));
        $allow_downloads = isset($d['allow_downloads']) ? 1 : 0;
        $is_nsfw = isset($d['is_nsfw']) ? 1 : 0;
        $allow_template_switch = isset($d['allow_template_switch']) ? 1 : 0;
        $show_equipment = isset($d['show_equipment']) ? 1 : 0;
        $passwordRaw = (string)($d['password'] ?? '');
        $clearPassword = !empty($d['password_clear']);
        $tagIds = array_map(intval(...), (array)($d['tags'] ?? []));
        $cameraIds = array_map(intval(...), (array)($d['cameras'] ?? []));
        $lensIds = array_map(intval(...), (array)($d['lenses'] ?? []));
        $filmIds = array_map(intval(...), (array)($d['films'] ?? []));
        $developerIds = array_map(intval(...), (array)($d['developers'] ?? []));
        $labIds = array_map(intval(...), (array)($d['labs'] ?? []));
        $locationIds = array_map(intval(...), (array)($d['locations'] ?? []));

        // SEO fields
        $seoTitle = trim((string)($d['seo_title'] ?? '')) ?: null;
        $seoDescription = trim((string)($d['seo_description'] ?? '')) ?: null;
        $seoKeywords = trim((string)($d['seo_keywords'] ?? '')) ?: null;
        $ogTitle = trim((string)($d['og_title'] ?? '')) ?: null;
        $ogDescription = trim((string)($d['og_description'] ?? '')) ?: null;
        $ogImagePath = trim((string)($d['og_image_path'] ?? '')) ?: null;
        $schemaType = trim((string)($d['schema_type'] ?? 'ImageGallery'));
        $schemaData = trim((string)($d['schema_data'] ?? '')) ?: null;
        $canonicalUrl = trim((string)($d['canonical_url'] ?? '')) ?: null;
        // Robots directives. The create form has no technical-SEO block and API
        // callers may omit it: an ABSENT block must mean the column default
        // (index,follow), not noindex. With a bare isset() every album created
        // from the admin was persisted noindex,nofollow — de-indexed and dropped
        // from the sitemap until someone re-saved it from the edit form.
        $hasRobotsBlock = array_key_exists('robots_present', $d) || array_key_exists('seo_title', $d);
        $robotsIndex = $hasRobotsBlock ? (isset($d['robots_index']) ? 1 : 0) : 1;
        $robotsFollow = $hasRobotsBlock ? (isset($d['robots_follow']) ? 1 : 0) : 1;

        // Custom equipment fields
        $customCameras = trim((string)($d['custom_cameras'] ?? '')) ?: null;
        $customLenses = trim((string)($d['custom_lenses'] ?? '')) ?: null;
        $customFilms = trim((string)($d['custom_films'] ?? '')) ?: null;
        $customDevelopers = trim((string)($d['custom_developers'] ?? '')) ?: null;
        $customLabs = trim((string)($d['custom_labs'] ?? '')) ?: null;

        if (!\App\Services\TemplateService::usesGalleryPicker($albumPageTemplate)) {
            $allow_template_switch = 0;
        }

        if ($title === '') {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.title_category_required')];
            return $response->withHeader('Location', $this->redirect('/admin/albums/'.$id.'/edit'))->withStatus(302);
        }

        $pdo = $this->db->pdo();
        try {
            // H7: Wrap old album read + slug check + update + pivot sync in transaction
            $pdo->beginTransaction();
            if ($category_id <= 0) { $category_id = $this->fallbackCategory(); }

            // Get old album data to detect protection status changes (NSFW or password) and slug changes
            $albumStmt = $pdo->prepare('SELECT * FROM albums WHERE id = ?');
            $albumStmt->execute([$id]);
            $oldAlbumData = $albumStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
            $albumStmt->closeCursor();
            $oldNsfw = (int)($oldAlbumData['is_nsfw'] ?? 0);
            $oldHasPassword = !empty($oldAlbumData['password_hash']);
            $wasProtected = $oldNsfw === 1 || $oldHasPassword;

            [$title, $seoTitle, $ogTitle, $ogImagePath, $canonicalUrl, $schemaType] = $this->fitAlbumFields([
                'title' => $title, 'seo_title' => $seoTitle, 'og_title' => $ogTitle,
                'og_image_path' => $ogImagePath, 'canonical_url' => $canonicalUrl, 'schema_type' => $schemaType,
            ], $oldAlbumData);
            $slug = substr(\App\Support\Str::slugOr($slug !== '' ? $slug : $title, 'album'), 0, self::SLUG_MAX);
            $slug = $this->uniqueSlug($slug, $id);
            // Only the first publication stamps "now"; the date also survives a
            // period offline, like in unpublish().
            $published_at = $is_published
                ? (empty($oldAlbumData['published_at']) ? date('Y-m-d H:i:s') : (string) $oldAlbumData['published_at'])
                : ($oldAlbumData['published_at'] ?? null);

            // The shorter statements are for schemas older than these columns.
            $used = $this->executeForSchema([
                ['UPDATE albums SET title=:t, slug=:s, category_id=:c, excerpt=:e, body=:b, shoot_date=:sd, show_date=:sh, is_published=:p, published_at=:pa, sort_order=:o, template_id=:ti, custom_template_id=:cti, album_page_template=:apt, allow_template_switch=:ats, custom_cameras=:cc, custom_lenses=:cl, custom_films=:cf, custom_developers=:cd, custom_labs=:clab, seo_title=:seo_title, seo_description=:seo_desc, seo_keywords=:seo_kw, og_title=:og_title, og_description=:og_desc, og_image_path=:og_img, schema_type=:schema_type, schema_data=:schema_data, canonical_url=:canonical_url, robots_index=:robots_index, robots_follow=:robots_follow WHERE id=:id', [
                    ':t' => $title,':s' => $slug,':c' => $category_id,':e' => $excerpt,':b' => $body,':sd' => $shoot_date,':sh' => $show_date,':p' => $is_published,':pa' => $published_at,':o' => $sort_order,':ti' => $template_id, ':cti' => $custom_template_id, ':apt' => $albumPageTemplate,':ats' => $allow_template_switch,':cc' => $customCameras,':cl' => $customLenses,':cf' => $customFilms,':cd' => $customDevelopers,':clab' => $customLabs, ':id' => $id,
                    ':seo_title' => $seoTitle, ':seo_desc' => $seoDescription, ':seo_kw' => $seoKeywords,
                    ':og_title' => $ogTitle, ':og_desc' => $ogDescription, ':og_img' => $ogImagePath,
                    ':schema_type' => $schemaType, ':schema_data' => $schemaData, ':canonical_url' => $canonicalUrl,
                    ':robots_index' => $robotsIndex, ':robots_follow' => $robotsFollow
                ]],
                ['UPDATE albums SET title=:t, slug=:s, category_id=:c, excerpt=:e, body=:b, shoot_date=:sd, show_date=:sh, is_published=:p, published_at=:pa, sort_order=:o, template_id=:ti WHERE id=:id',
                    [':t' => $title,':s' => $slug,':c' => $category_id,':e' => $excerpt,':b' => $body,':sd' => $shoot_date,':sh' => $show_date,':p' => $is_published,':pa' => $published_at,':o' => $sort_order,':ti' => $template_id, ':id' => $id]],
                ['UPDATE albums SET title=:t, slug=:s, category_id=:c, excerpt=:e, body=:b, shoot_date=:sd, show_date=:sh, is_published=:p, published_at=:pa, sort_order=:o WHERE id=:id',
                    [':t' => $title,':s' => $slug,':c' => $category_id,':e' => $excerpt,':b' => $body,':sd' => $shoot_date,':sh' => $show_date,':p' => $is_published,':pa' => $published_at,':o' => $sort_order, ':id' => $id]],
            ]);
            if ($used > 0) {
                $this->executeForSchema([
                    ['UPDATE albums SET seo_title=:seo_title, seo_description=:seo_desc, seo_keywords=:seo_kw, og_title=:og_title, og_description=:og_desc, og_image_path=:og_img, schema_type=:schema_type, schema_data=:schema_data, canonical_url=:canonical_url, robots_index=:robots_index, robots_follow=:robots_follow WHERE id=:id', [
                        ':seo_title' => $seoTitle, ':seo_desc' => $seoDescription, ':seo_kw' => $seoKeywords,
                        ':og_title' => $ogTitle, ':og_desc' => $ogDescription, ':og_img' => $ogImagePath,
                        ':schema_type' => $schemaType, ':schema_data' => $schemaData, ':canonical_url' => $canonicalUrl,
                        ':robots_index' => $robotsIndex, ':robots_follow' => $robotsFollow, ':id' => $id
                    ]],
                ], true);
            }

            // Downloads, NSFW, template switch and password have their own columns history.
            $passwordSql = $clearPassword ? 'password_hash = NULL' : ($passwordRaw !== '' ? 'password_hash = :ph' : '');
            $passwordParams = !$clearPassword && $passwordRaw !== '' ? [':ph' => password_hash($passwordRaw, PASSWORD_ARGON2ID)] : [];
            $used = $this->executeForSchema([
                ['UPDATE albums SET allow_downloads = :dl, is_nsfw = :nsfw, allow_template_switch = :ats' . ($passwordSql !== '' ? ', ' . $passwordSql : '') . ' WHERE id = :id',
                    [':dl' => $allow_downloads, ':nsfw' => $is_nsfw, ':ats' => $allow_template_switch, ':id' => $id] + $passwordParams],
            ], true);
            if ($used === -1) {
                // A requested password change must never silently do nothing.
                if ($passwordSql !== '') {
                    $this->executeForSchema([['UPDATE albums SET ' . $passwordSql . ' WHERE id = :id', [':id' => $id] + $passwordParams]]);
                }
                $this->executeForSchema([['UPDATE albums SET is_nsfw = :nsfw WHERE id = :id', [':nsfw' => $is_nsfw, ':id' => $id]]], true);
            }

            // sync tags
            $pdo->prepare('DELETE FROM album_tag WHERE album_id=:a')->execute([':a' => $id]);
            if ($tagIds) {
                $tagSql = $this->db->insertIgnoreKeyword() . ' INTO album_tag(album_id, tag_id) VALUES (:a, :t)';
                $tagStmt = $pdo->prepare($tagSql);
                foreach (array_unique($tagIds) as $tid) {
                    $tagStmt->execute([':a' => $id, ':t' => $tid]);
                }
            }
            // sync categories pivot — $category_id is guaranteed > 0 by the
            // upstream "title or category required" guard.
            $pdo->prepare('DELETE FROM album_category WHERE album_id=:a')->execute([':a' => $id]);
            $cats = array_unique(array_filter(array_map(intval(...), array_merge([$category_id], $categoryIds))));
            if ($cats) {
                $sql = $this->db->insertIgnoreKeyword() . ' INTO album_category(album_id, category_id) VALUES(:a,:c)';
                $catStmt = $pdo->prepare($sql);
                foreach ($cats as $cid) {
                    $catStmt->execute([':a' => $id, ':c' => $cid]);
                }
            }

            // Sync equipment associations
            try {
                // Delete existing equipment associations
                $pdo->prepare('DELETE FROM album_camera WHERE album_id=:a')->execute([':a' => $id]);
                $pdo->prepare('DELETE FROM album_lens WHERE album_id=:a')->execute([':a' => $id]);
                $pdo->prepare('DELETE FROM album_film WHERE album_id=:a')->execute([':a' => $id]);
                $pdo->prepare('DELETE FROM album_developer WHERE album_id=:a')->execute([':a' => $id]);
                $pdo->prepare('DELETE FROM album_lab WHERE album_id=:a')->execute([':a' => $id]);

                // Insert new equipment associations
                if ($cameraIds) {
                    $cameraSql = $this->db->insertIgnoreKeyword() . ' INTO album_camera(album_id, camera_id) VALUES (:a, :c)';
                    $cameraStmt = $pdo->prepare($cameraSql);
                    foreach (array_unique($cameraIds) as $cid) {
                        $cameraStmt->execute([':a' => $id, ':c' => $cid]);
                    }
                }

                if ($lensIds) {
                    $lensSql = $this->db->insertIgnoreKeyword() . ' INTO album_lens(album_id, lens_id) VALUES (:a, :l)';
                    $lensStmt = $pdo->prepare($lensSql);
                    foreach (array_unique($lensIds) as $lid) {
                        $lensStmt->execute([':a' => $id, ':l' => $lid]);
                    }
                }

                if ($filmIds) {
                    $filmSql = $this->db->insertIgnoreKeyword() . ' INTO album_film(album_id, film_id) VALUES (:a, :f)';
                    $filmStmt = $pdo->prepare($filmSql);
                    foreach (array_unique($filmIds) as $fid) {
                        $filmStmt->execute([':a' => $id, ':f' => $fid]);
                    }
                }

                if ($developerIds) {
                    $developerSql = $this->db->insertIgnoreKeyword() . ' INTO album_developer(album_id, developer_id) VALUES (:a, :d)';
                    $developerStmt = $pdo->prepare($developerSql);
                    foreach (array_unique($developerIds) as $did) {
                        $developerStmt->execute([':a' => $id, ':d' => $did]);
                    }
                }

                if ($labIds) {
                    $labSql = $this->db->insertIgnoreKeyword() . ' INTO album_lab(album_id, lab_id) VALUES (:a, :l)';
                    $labStmt = $pdo->prepare($labSql);
                    foreach (array_unique($labIds) as $lid) {
                        $labStmt->execute([':a' => $id, ':l' => $lid]);
                    }
                }
                // Sync locations (if table exists)
                try {
                    $pdo->prepare('DELETE FROM album_location WHERE album_id=:a')->execute([':a' => $id]);
                } catch (\Throwable) {
                }
                if ($locationIds) {
                    $locSql = $this->db->insertIgnoreKeyword() . ' INTO album_location(album_id, location_id) VALUES (:a, :l)';
                    $locStmt = $pdo->prepare($locSql);
                    foreach (array_unique($locationIds) as $lid) {
                        $locStmt->execute([':a' => $id, ':l' => $lid]);
                    }
                }
            } catch (\Throwable $e) {
                // Equipment tables might not exist yet, continue without error
            }

            // Sync custom field data
            // Note: We don't call clearAlbumMetadata() because setAlbumMetadata() already
            // handles removal of non-auto-added values per field type. This preserves
            // auto_added values that were propagated from images by plugins.
            if ($this->customFieldService) {
                try {
                    $customFields = (array)($d['custom_fields'] ?? []);
                    $optionMark = $this->customFieldOptionMark($d);
                    foreach ($customFields as $typeId => $values) {
                        // Filter empty values, keep both numeric IDs and string values
                        $values = array_filter((array)$values, fn ($v) => $v !== '' && $v !== null);
                        // Always call setAlbumMetadata even with empty values to clear manual entries
                        // while preserving auto_added values from plugins
                        $this->customFieldService->setAlbumMetadata($id, (int)$typeId, array_values($values), $optionMark);
                    }
                } catch (\Throwable) {
                    // Custom fields table may not exist yet
                }
            }

            // Presentation flag only (see store()); tolerate a pre-column schema.
            try {
                $pdo->prepare('UPDATE albums SET show_equipment = :se WHERE id = :id')
                    ->execute([':se' => $show_equipment, ':id' => $id]);
            } catch (\Throwable) {
                // ignore if column not present
            }

            if (isset($d['home_visibility_present'])) {
                (new HomeAlbumVisibility($this->db))->save($id, isset($d['hide_from_home']));
            }
            // Read before the commit: later the row may hold somebody else's changes.
            $albumStmt->execute([$id]);
            $newAlbumData = $albumStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
            $albumStmt->closeCursor();
            $pdo->commit();

            // Handle blur variant generation when protection status changes (NSFW or password)
            // Logic: clearPassword takes precedence - if set, password is cleared regardless of passwordRaw
            $newHasPassword = !$clearPassword && ($passwordRaw !== '' || $oldHasPassword);
            $isProtected = $is_nsfw === 1 || $newHasPassword;

            if ($wasProtected !== $isProtected) {
                try {
                    $uploadService = new \App\Services\UploadService($this->db);
                    $protectedStorage = new \App\Services\ProtectedMediaStorage($this->db);
                    $protectedStorage->relocateAlbumVariants($id, $isProtected);
                    if ($isProtected) {
                        // Album became protected - generate blurred variants
                        $uploadService->generateBlurredVariantsForAlbum($id);
                    } else {
                        // Album is no longer protected - delete blurred variants
                        $uploadService->deleteBlurredVariantsForAlbum($id);
                    }
                } catch (\Throwable $blurError) {
                    // Log but don't fail the update
                    \App\Support\Logger::warning('Failed to process blur variants for protection change', [
                        'album_id' => $id,
                        'was_protected' => $wasProtected,
                        'is_protected' => $isProtected,
                        'error' => $blurError->getMessage()
                    ], 'admin');
                }
            }

            // Invalidate page caches (pass old slug if renamed to prevent orphaned cache)
            $this->invalidatePageCaches($slug, $id, allowStaleHome: !isset($d['home_visibility_present']) && $newHasPassword === $oldHasPassword);

            // Publish state / slug / content may have changed — refresh the sitemap.
            $this->regenerateSitemap();

            unset($oldAlbumData['password_hash'], $newAlbumData['password_hash']);
            \App\Support\Hooks::doAction('album_updated', $id, $oldAlbumData, $newAlbumData);

            $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.album_updated')];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.error_generic') . ': ' . $e->getMessage()];
        }
        return $response->withHeader('Location', $this->redirect('/admin/albums'))->withStatus(302);
    }

    private function albumListUrl(Request $request): string
    {
        $params = array_intersect_key($request->getQueryParams(), array_flip(['search', 'category', 'status', 'order', 'page']));
        return $this->redirect('/admin/albums' . ($params ? '?' . http_build_query($params) : ''));
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->albumListUrl($request))->withStatus(302);
        }

        $id = (int)($args['id'] ?? 0);
        $pdo = $this->db->pdo();

        // Get album slug BEFORE deleting (for cache invalidation)
        $slugStmt = $pdo->prepare('SELECT slug, title FROM albums WHERE id = ?');
        $slugStmt->execute([$id]);
        $deletedAlbum = $slugStmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        $albumSlug = $deletedAlbum['slug'] ?? null;
        // Release the WAL read snapshot before a concurrent worker can write.
        $slugStmt->closeCursor();

        // Collect all file paths BEFORE deleting from DB (CASCADE will delete images/variants records)
        $files = [];

        // Get all original image paths
        $stmt = $pdo->prepare('SELECT id, original_path FROM images WHERE album_id = ?');
        $stmt->execute([$id]);
        $images = $stmt->fetchAll();

        $imageIds = [];
        foreach ($images as $img) {
            $files[] = $img['original_path'];
            $imageIds[] = (int)$img['id'];
        }

        // H6: Batch variant query instead of N+1
        if ($imageIds !== []) {
            $placeholders = implode(',', array_fill(0, count($imageIds), '?'));
            $vstmt = $pdo->prepare("SELECT path FROM image_variants WHERE image_id IN ({$placeholders})");
            $vstmt->execute($imageIds);
            foreach ($vstmt->fetchAll() as $v) {
                $files[] = $v['path'];
            }
        }

        // Delete album (CASCADE will handle images and image_variants records)
        try {
            // Keep category tags before CASCADE, but rebuild only after deletion.
            $cacheTags = $this->albumInvalidationTags($id);
            // The album row and its homepage flag go together: a flag left
            // behind would be an invisible orphan in the settings table.
            $pdo->beginTransaction();
            try {
                $this->db->execute('DELETE FROM albums WHERE id=:id', [':id' => $id]);
                $removedPreferences = $this->db->execute('DELETE FROM settings WHERE `key` LIKE ? OR `key` LIKE ?', [
                    "appearance.album.$id.%", "appearance.previous.album.$id.%",
                ]);
                (new HomeAlbumVisibility($this->db))->save($id, false);
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            if ($removedPreferences > 0) {
                (new \App\Services\SettingsService($this->db))->clearCache();
            }
            $this->invalidatePageCaches($albumSlug, $id, $cacheTags);

            // Album gone — refresh the sitemap so its URLs disappear.
            $this->regenerateSitemap();

            // Clean up files (best-effort, after successful DB deletion).
            // Aggregate failures so orphaned files remain discoverable: the DB rows
            // are already gone at this point, so a silently skipped unlink would
            // leave files on disk with no record pointing at them.
            $failedDeletions = [];
            $protectedStorage = new \App\Services\ProtectedMediaStorage($this->db);
            foreach ($files as $p) {
                if (str_starts_with((string)$p, '/media/')) {
                    if (!$protectedStorage->deleteVariantCopies((string)$p)) {
                        $failedDeletions[] = $p . ' (protected/public variant copies could not be removed)';
                    }
                    continue;
                }
                // Originals can be shared with images in OTHER albums (sha1
                // dedup / attach): the helper unlinks only when no surviving
                // images row references the same file.
                if (!\App\Services\UploadService::deleteOriginalIfUnreferenced($this->db, (string)$p)) {
                    $failedDeletions[] = $p . ' (original could not be removed)';
                }
            }

            $flashMessage = trans('admin.flash.album_deleted');
            if ($failedDeletions !== []) {
                error_log(sprintf(
                    'Album %d deleted; %d file(s) could not be removed: %s',
                    $id,
                    count($failedDeletions),
                    implode('; ', $failedDeletions)
                ));
                $flashMessage .= ' — ' . count($failedDeletions)
                    . ' file(s) could not be removed from disk (orphaned files, see server error log).';
            }
            if ($deletedAlbum !== null) {
                \App\Support\Hooks::doAction('album_deleted', $id, $deletedAlbum);
            }
            $_SESSION['flash'][] = ['type' => 'success', 'message' => $flashMessage];
        } catch (\Throwable $e) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.error_generic') . ': ' . $e->getMessage()];
        }
        return $response->withHeader('Location', $this->albumListUrl($request))->withStatus(302);
    }

    public function publish(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->albumListUrl($request))->withStatus(302);
        }

        $id = (int)($args['id'] ?? 0);
        $pdo = $this->db->pdo();

        // Get album slug for cache invalidation
        $slugStmt = $pdo->prepare('SELECT slug FROM albums WHERE id = ?');
        $slugStmt->execute([$id]);
        $albumSlug = $slugStmt->fetchColumn() ?: null;
        $slugStmt->closeCursor(); // an open read would make SQLite refuse the write below

        // Use portable CURRENT_TIMESTAMP instead of MySQL-specific NOW().
        // COALESCE preserves the original publication date on re-publish
        // (unpublish keeps published_at), so date-ordered listings stay stable.
        $stmt = $pdo->prepare('UPDATE albums SET is_published=1, published_at=COALESCE(published_at, CURRENT_TIMESTAMP) WHERE id=:id');
        $stmt->execute([':id' => $id]);

        // Invalidate page caches
        $this->invalidatePageCaches($albumSlug, $id);

        // The album just became publicly listable — refresh the sitemap.
        $this->regenerateSitemap();

        $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.album_published')];
        return $response->withHeader('Location', $this->albumListUrl($request))->withStatus(302);
    }

    public function unpublish(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->albumListUrl($request))->withStatus(302);
        }

        $id = (int)($args['id'] ?? 0);
        $pdo = $this->db->pdo();

        // Get album slug for cache invalidation
        $slugStmt = $pdo->prepare('SELECT slug FROM albums WHERE id = ?');
        $slugStmt->execute([$id]);
        $albumSlug = $slugStmt->fetchColumn() ?: null;
        $slugStmt->closeCursor(); // an open read would make SQLite refuse the write below

        // Keep published_at: re-publishing preserves the original publication date
        // (update()/publish() reuse the existing stamp when present).
        $stmt = $pdo->prepare('UPDATE albums SET is_published=0 WHERE id=:id');
        $stmt->execute([':id' => $id]);

        // Invalidate page caches (no warm — album is unpublished)
        $this->invalidatePageCaches($albumSlug, $id);

        // The album is no longer public — drop it from the sitemap.
        $this->regenerateSitemap();

        $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.album_unpublished')];
        return $response->withHeader('Location', $this->albumListUrl($request))->withStatus(302);
    }

    public function setCover(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $accept = $request->getHeaderLine('Accept');
            if (str_contains($accept, 'application/json')) {
                return $this->csrfErrorJson($response);
            }
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/albums'))->withStatus(302);
        }

        $albumId = (int)($args['id'] ?? 0);
        $imageId = (int)($args['imageId'] ?? 0);
        // ensure image belongs to album
        $check = $this->db->pdo()->prepare('SELECT 1 FROM images WHERE id=:img AND album_id=:a');
        $check->execute([':img' => $imageId, ':a' => $albumId]);
        if (!$check->fetchColumn()) {
            $_SESSION['flash'][] = ['type' => 'danger','message' => trans('admin.flash.image_not_in_album')];
            return $response->withHeader('Location', $this->redirect('/admin/albums/'.$albumId.'/edit'))->withStatus(302);
        }
        $stmt = $this->db->pdo()->prepare('UPDATE albums SET cover_image_id=:img WHERE id=:id');
        $stmt->execute([':img' => $imageId, ':id' => $albumId]);
        $this->invalidatePageCaches($this->getAlbumSlug($albumId), $albumId);
        $accept = $request->getHeaderLine('Accept');
        if (str_contains($accept, 'application/json')) {
            $response->getBody()->write(json_encode(['ok' => true]));
            return $response->withHeader('Content-Type', 'application/json');
        }
        $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.cover_updated')];
        return $response->withHeader('Location', $this->redirect('/admin/albums/'.$albumId.'/edit'))->withStatus(302);
    }

    public function reorderImages(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            return $this->csrfErrorJson($response);
        }

        $albumId = (int)($args['id'] ?? 0);
        $data = (array)$request->getParsedBody();
        $ids = (array)($data['order'] ?? []);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $sort = 0;
            $stmt = $pdo->prepare('UPDATE images SET sort_order=:s WHERE id=:id AND album_id=:a');
            foreach ($ids as $imageId) {
                $stmt->execute([':s' => $sort++, ':id' => (int)$imageId, ':a' => $albumId]);
            }
            $pdo->commit();
            $this->invalidatePageCaches($this->getAlbumSlug($albumId), $albumId);
            $payload = json_encode(['ok' => true]);
            $response->getBody()->write($payload);
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $response->getBody()->write(json_encode(['ok' => false,'error' => $e->getMessage()]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
    }

    public function reorderList(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            return $this->csrfErrorJson($response);
        }

        $data = json_decode((string)$request->getBody(), true) ?: [];
        $ids = array_map(intval(...), (array)($data['order'] ?? []));
        if (!$ids) {
            $response->getBody()->write(json_encode(['ok' => false,'error' => 'No IDs']));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            // A drag only permutes the submitted slots, including on filtered or later pages.
            // Normalize tied ranks in the same stable order as index().
            $order = $this->db->orderByNullsLast('a.published_at');
            $lock = $this->db->isMySQL() ? ' FOR UPDATE' : '';
            $rows = $pdo->query("SELECT a.id, a.sort_order FROM albums a ORDER BY a.sort_order ASC, {$order} DESC, a.id ASC{$lock}")
                ->fetchAll(\PDO::FETCH_KEY_PAIR);
            $slots = array_fill_keys($ids, true);
            $original = array_values(array_intersect(array_keys($rows), $ids));
            if (count($original) !== count($ids) || (isset($data['original']) && $original !== array_map(intval(...), (array)$data['original']))) {
                $pdo->rollBack();
                $response->getBody()->write(json_encode(['ok' => false, 'error' => 'Album order changed']));
                return $response->withStatus(409)->withHeader('Content-Type', 'application/json');
            }
            $stmt = $pdo->prepare('UPDATE albums SET sort_order=:s WHERE id=:id');
            $next = 0;
            foreach (array_keys($rows) as $position => $current) {
                $id = isset($slots[$current]) ? $ids[$next++] : $current;
                if ($rows[$id] === null || (int)$rows[$id] !== $position) {
                    $stmt->execute([':s' => $position, ':id' => $id]);
                }
            }
            $pdo->commit();
            // Batch invalidate: collect all tags once, then invalidate in a single pass
            // Avoids N redundant HOME+GALLERIES invalidations
            try {
                $settings = new SettingsService($this->db);
                if (!$this->pageCacheService instanceof \App\Services\PageCacheService) {
                    $this->pageCacheService = new PageCacheService($settings, $this->db);
                }
                $allTags = [];
                $pivotStmt = $this->db->pdo()->prepare('SELECT category_id FROM album_category WHERE album_id = ?');
                $fallbackStmt = $this->db->pdo()->prepare('SELECT category_id FROM albums WHERE id = ?');
                foreach ($ids as $id) {
                    $allTags = array_merge($allTags, CacheTags::albumRelated($id));
                    $pivotStmt->execute([$id]);
                    $catIds = array_map(intval(...), $pivotStmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
                    if ($catIds === []) {
                        $fallbackStmt->execute([$id]);
                        $fbId = (int) ($fallbackStmt->fetchColumn() ?: 0);
                        if ($fbId > 0) {
                            $catIds[] = $fbId;
                        }
                    }
                    foreach ($catIds as $cid) {
                        if ($cid > 0) {
                            $allTags[] = CacheTags::category($cid);
                        }
                    }
                }
                $this->pageCacheService->invalidateByTags(array_unique($allTags));
            } catch (\Throwable $e) {
                error_log('Cache invalidation failed in reorderList: ' . $e->getMessage());
            }
            $response->getBody()->write(json_encode(['ok' => true]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $response->getBody()->write(json_encode(['ok' => false,'error' => $e->getMessage()]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
    }

    public function updateTags(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            return $this->csrfErrorJson($response);
        }

        $albumId = (int)($args['id'] ?? 0);
        $data = json_decode((string)$request->getBody(), true) ?: [];
        $tagIds = array_map(intval(...), (array)($data['tags'] ?? []));
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM album_tag WHERE album_id=:a')->execute([':a' => $albumId]);
            if ($tagIds) {
                $ins = $this->db->isMySQL()
                    ? 'INSERT IGNORE INTO album_tag(album_id, tag_id) VALUES (:a, :t)'
                    : 'INSERT OR IGNORE INTO album_tag(album_id, tag_id) VALUES (:a, :t)';
                $stmt = $pdo->prepare($ins);
                foreach (array_unique($tagIds) as $tid) {
                    $stmt->execute([':a' => $albumId, ':t' => $tid]);
                }
            }
            $pdo->commit();
            $this->invalidatePageCaches($this->getAlbumSlug($albumId), $albumId);
            $response->getBody()->write(json_encode(['ok' => true]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $response->getBody()->write(json_encode(['ok' => false,'error' => $e->getMessage()]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
    }

    public function deleteImage(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            return $this->csrfErrorJson($response);
        }

        $albumId = (int)($args['id'] ?? 0);
        $imageId = (int)($args['imageId'] ?? 0);
        $pdo = $this->db->pdo();
        // ensure image belongs to album
        $img = $pdo->prepare('SELECT id, original_path FROM images WHERE id=:img AND album_id=:a');
        $img->execute([':img' => $imageId, ':a' => $albumId]);
        $row = $img->fetch();
        if (!$row) {
            return $response->withStatus(404);
        }
        // collect variants
        $vars = $pdo->prepare('SELECT path FROM image_variants WHERE image_id=:img');
        $vars->execute([':img' => $imageId]);
        $variantPaths = array_column($vars->fetchAll() ?: [], 'path');
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM image_variants WHERE image_id=:img')->execute([':img' => $imageId]);
            $pdo->prepare('UPDATE albums SET cover_image_id=NULL WHERE id=:a AND cover_image_id=:img')->execute([':a' => $albumId, ':img' => $imageId]);
            $pdo->prepare('DELETE FROM images WHERE id=:img AND album_id=:a')->execute([':img' => $imageId, ':a' => $albumId]);
            $pdo->commit();
        } catch (\Throwable) {
            $pdo->rollBack();
            return $response->withStatus(500);
        }
        $this->invalidatePageCaches($this->getAlbumSlug($albumId), $albumId);
        // Image set changed — refresh the image sitemap.
        $this->regenerateSitemap();
        // try unlink files (best-effort). Originals can be shared (sha1 dedup /
        // attach): only unlink when no other images row references the file.
        \App\Services\UploadService::deleteOriginalIfUnreferenced($this->db, (string)$row['original_path']);
        $protectedStorage = new \App\Services\ProtectedMediaStorage($this->db);
        foreach ($variantPaths as $p) {
            $protectedStorage->deleteVariantCopies((string)$p);
        }
        \App\Support\Hooks::doAction('image_deleted', $imageId, ['filename' => basename((string)$row['original_path']), 'album_id' => $albumId]);
        $response->getBody()->write(json_encode(['ok' => true]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function bulkDeleteImages(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            return $this->csrfErrorJson($response);
        }

        $albumId = (int)($args['id'] ?? 0);
        $data = json_decode((string)$request->getBody(), true) ?: [];
        $ids = array_map(intval(...), (array)($data['ids'] ?? []));
        if (!$ids) {
            return $response->withStatus(400);
        }
        $pdo = $this->db->pdo();
        // fetch originals and variant paths
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id, original_path FROM images WHERE album_id = ? AND id IN ($in)");
        $stmt->execute(array_merge([$albumId], $ids));
        $rows = $stmt->fetchAll() ?: [];
        $variantStmt = $pdo->prepare("SELECT path FROM image_variants WHERE image_id = ?");
        $files = [];
        foreach ($rows as $r) {
            $files[] = $r['original_path'];
            $variantStmt->execute([(int)$r['id']]);
            foreach ($variantStmt->fetchAll() ?: [] as $v) {
                $files[] = $v['path'];
            }
        }
        // Only operate on IDs that actually belong to this album (the scoped SELECT above
        // already filtered them) — never delete variants of images from other albums.
        $validIds = array_map(static fn ($r): int => (int) $r['id'], $rows);
        $pdo->beginTransaction();
        try {
            if ($validIds !== []) {
                $inValid = implode(',', array_fill(0, count($validIds), '?'));
                $pdo->prepare('DELETE FROM image_variants WHERE image_id IN (' . $inValid . ')')->execute($validIds);
                $pdo->prepare('UPDATE albums SET cover_image_id=NULL WHERE id=? AND cover_image_id IN (' . $inValid . ')')
                    ->execute(array_merge([$albumId], $validIds));
            }
            $pdo->prepare('DELETE FROM images WHERE album_id=? AND id IN (' . $in . ')')->execute(array_merge([$albumId], $ids));
            $pdo->commit();
        } catch (\Throwable) {
            $pdo->rollBack();
            return $response->withStatus(500);
        }
        $this->invalidatePageCaches($this->getAlbumSlug($albumId), $albumId);
        // Image set changed — refresh the image sitemap.
        $this->regenerateSitemap();
        $protectedStorage = new \App\Services\ProtectedMediaStorage($this->db);
        foreach ($files as $p) {
            if (str_starts_with((string)$p, '/media/')) {
                $protectedStorage->deleteVariantCopies((string)$p);
            } else {
                // Originals can be shared (sha1 dedup / attach): only unlink
                // when no other images row still references the same file.
                \App\Services\UploadService::deleteOriginalIfUnreferenced($this->db, (string)$p);
            }
        }
        foreach ($rows as $r) {
            \App\Support\Hooks::doAction('image_deleted', (int)$r['id'], ['filename' => basename((string)$r['original_path']), 'album_id' => $albumId]);
        }
        $response->getBody()->write(json_encode(['ok' => true]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function attachExisting(Request $request, Response $response, array $args): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            return $this->csrfErrorJson($response);
        }

        $albumId = (int)($args['id'] ?? 0);
        $d = (array)$request->getParsedBody();
        $sourceId = (int)($d['image_id'] ?? 0);
        if ($albumId <= 0 || $sourceId <= 0) {
            return $response->withStatus(400);
        }
        $pdo = $this->db->pdo();

        // Get source image
        $rowStmt = $pdo->prepare('SELECT * FROM images WHERE id = :id');
        $rowStmt->execute([':id' => $sourceId]);
        $src = $rowStmt->fetch();
        if (!$src) {
            return $response->withStatus(404);
        }

        // Never make a protected photo easier to reach than in its own album.
        $flagsStmt = $pdo->prepare('SELECT is_nsfw, password_hash FROM albums WHERE id = :id');
        $flagsStmt->execute([':id' => (int) $src['album_id']]);
        $srcAlbum = $flagsStmt->fetch() ?: [];
        $flagsStmt->execute([':id' => $albumId]);
        $tgtAlbum = $flagsStmt->fetch();
        if (!$tgtAlbum) {
            return $response->withStatus(404);
        }
        if (!ImageAttachmentService::keepsProtection($srcAlbum, $tgtAlbum)) {
            return $this->jsonResponse($response, ['ok' => false, 'error' => trans('admin.flash.attach_less_protected')], 403);
        }

        // Check for duplicates: same file_hash already in this album
        $dupStmt = $pdo->prepare('SELECT id FROM images WHERE album_id = :album AND file_hash = :hash LIMIT 1');
        $dupStmt->execute([':album' => $albumId, ':hash' => $src['file_hash']]);
        if ($dupStmt->fetch()) {
            $response->getBody()->write(json_encode(['ok' => false, 'error' => trans('admin.flash.image_already_in_album')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
        }

        try {
            $attached = (new ImageAttachmentService($this->db))->attach($src, $albumId);
        } catch (\Throwable $e) {
            \App\Support\Logger::error('Photo not attached', ['image_id' => $sourceId, 'album_id' => $albumId, 'error' => $e->getMessage()], 'admin');
            return $this->jsonResponse($response, ['ok' => false, 'error' => trans('admin.flash.error_generic')], 500);
        }
        (new ImageJobQueue($this->db))->drainAfterResponse();

        // Invalidate page caches — new image added to album
        $this->invalidatePageCaches($this->getAlbumSlug($albumId), $albumId);
        // Image set changed — refresh the image sitemap.
        $this->regenerateSitemap();

        $payload = ['ok' => true, 'id' => $attached['id']];
        if (!$attached['complete']) {
            $payload['warning'] = trans('admin.flash.attach_incomplete');
        }
        return $this->jsonResponse($response, $payload);
    }

    /**
     * Run the first statement this database's schema supports. Only a missing
     * column moves on to the next one: any other error is a real failure and
     * must not be saved around.
     *
     * @param list<array{0: string, 1: array<string, mixed>}> $statements Most complete first.
     * @param bool $optional Return -1 instead of failing when none is supported.
     * @return int Index of the statement that ran.
     */
    private function executeForSchema(array $statements, bool $optional = false): int
    {
        foreach ($statements as $index => [$sql, $params]) {
            try {
                $this->db->pdo()->prepare($sql)->execute($params);
                return $index;
            } catch (\PDOException $e) {
                $missingColumn = $e->getCode() === '42S22'
                    || preg_match('/no such column|has no column named/i', $e->getMessage()) === 1;
                if (!$missingColumn || (!$optional && $index === count($statements) - 1)) {
                    throw $e;
                }
            }
        }
        return -1;
    }

    /**
     * Keep album fields inside their MySQL columns. A value that is too long
     * is left as it was and reported; everything else is still saved. The
     * title is mandatory, so a new one is shortened instead.
     *
     * @param array<string, string|null> $values Keyed by column.
     * @param array<string, mixed> $current Stored album row, empty for a new album.
     * @return list<string|null> In the order given.
     */
    private function fitAlbumFields(array $values, array $current): array
    {
        $fields = [
            'title' => [200, 'admin.albums.title_field'],
            'seo_title' => [255, 'admin.albums.seo_title'],
            'og_title' => [255, 'admin.albums.og_title'],
            'og_image_path' => [500, 'admin.albums.og_image_path'],
            'canonical_url' => [500, 'admin.albums.canonical_url'],
            'schema_type' => [100, 'admin.albums.schema_type'],
        ];
        foreach ($values as $column => $value) {
            [$max, $label] = $fields[$column];
            if ($value === null || mb_strlen($value, 'UTF-8') <= $max) {
                continue;
            }
            $shortened = $column === 'title' && ($current['title'] ?? '') === '';
            $values[$column] = $shortened
                ? mb_substr($value, 0, $max, 'UTF-8')
                : ($current[$column] ?? ($column === 'schema_type' ? 'ImageGallery' : null));
            $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans(
                $shortened ? 'admin.flash.field_shortened' : 'admin.flash.field_too_long',
                ['field' => trans($label), 'max' => $max]
            )];
        }
        return array_values($values);
    }

    /** Append a numeric suffix until no other album uses the slug. */
    private function uniqueSlug(string $slug, int $albumId = 0): string
    {
        $base = $slug;
        $counter = 2;
        $check = $this->db->pdo()->prepare('SELECT COUNT(*) FROM albums WHERE slug = :s AND id <> :id');
        $check->execute([':s' => $slug, ':id' => $albumId]);
        while ((int) $check->fetchColumn() > 0) {
            $suffix = '-' . $counter++;
            $slug = substr($base, 0, self::SLUG_MAX - strlen($suffix)) . $suffix;
            $check->execute([':s' => $slug, ':id' => $albumId]);
        }
        return $slug;
    }

    /**
     * What the form put before the IDs of its custom field options, or null
     * when it does not mark them.
     *
     * @param array<array-key, mixed> $form
     */
    private function customFieldOptionMark(array $form): ?string
    {
        $mark = $form['custom_fields_marked'] ?? null;
        return is_string($mark) && $mark !== '' ? $mark : null;
    }

    /** Albums saved by older versions under a title without Latin letters have no address. */
    private function repairEmptySlugs(): void
    {
        try {
            $pdo = $this->db->pdo();
            $update = $pdo->prepare("UPDATE albums SET slug = ? WHERE id = ? AND slug = ''");
            foreach ($pdo->query("SELECT id, title FROM albums WHERE slug = ''")->fetchAll(\PDO::FETCH_ASSOC) as $album) {
                $slug = $this->uniqueSlug(substr(\App\Support\Str::slugOr((string) $album['title'], 'album'), 0, self::SLUG_MAX), (int) $album['id']);
                $update->execute([$slug, $album['id']]);
                $this->invalidatePageCaches($slug, (int) $album['id']);
            }
        } catch (\Throwable $e) {
            \App\Support\Logger::warning('Empty album addresses not repaired', ['error' => $e->getMessage()], 'admin');
        }
    }

    private function normalizeTemplateSelection($rawTemplateId): array
    {
        $templateId = (int)($rawTemplateId ?? 0);

        if ($templateId >= 1000) {
            return [
                'template_id' => null,
                'custom_template_id' => $templateId - 1000
            ];
        }

        return [
            'template_id' => $templateId > 0 ? $templateId : null,
            'custom_template_id' => null
        ];
    }

    private function formatTemplateSelection($templateId, $customTemplateId): ?int
    {
        if (!empty($customTemplateId)) {
            return 1000 + (int)$customTemplateId;
        }

        $templateId = (int)($templateId ?? 0);
        return $templateId > 0 ? $templateId : null;
    }

    private function getAlbumPageTemplates(): array
    {
        try {
            $pages = Hooks::applyFilter('available_album_page_templates', []);
            foreach ($pages as &$page) {
                $page['settings']['uses_gallery_template'] = \App\Services\TemplateService::usesGalleryPicker($page['value'] ?? null);
            }
            unset($page);
            return $pages;
        } catch (\Throwable) {
            return [];
        }
    }

    private function normalizeAlbumPageTemplate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $allowed = ['classic', 'hero', 'magazine'];
        foreach ($this->getAlbumPageTemplates() as $template) {
            $opt = $template['value'] ?? null;
            if (is_string($opt) && $opt !== '') {
                $allowed[] = $opt;
            }
        }

        return in_array($value, $allowed, true) ? $value : null;
    }
}
