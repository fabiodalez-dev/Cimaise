<?php

declare(strict_types=1);

namespace App\Controllers\Frontend;

use App\Controllers\BaseController;
use App\Services\AnalyticsService;
use App\Services\BaseUrlService;
use App\Services\CacheTags;
use App\Services\ImagesService;
use App\Services\NavigationService;
use App\Services\PageCacheService;
use App\Support\Database;
use App\Support\Hooks;
use App\Support\Logger;
use App\Support\HomeTemplates;
use App\Support\PagePermalinks;
use App\Support\QueryParam;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

class PageController extends BaseController
{
    /**
     * Max number of images that get an INLINE base64 LQIP data-URI.
     * Inlining every LQIP (~1-2KB each) bloats the HTML and the page_cache
     * payload linearly with library size; beyond this many images the
     * file-path variant is used instead (templates already support both —
     * same shape as the >5KB fallback in generateLQIPDataUri()).
     */
    private const MAX_INLINE_LQIP = 30;

    /** Bundled album pages whose gallery visitors can switch. */
    private const SWITCHABLE_ALBUM_PAGES = [
        'atlas-editorial', 'cover-rail', 'minimal-album-page', 'panel-notes', 'quiet-stack', 'split-story',
    ];

    /** Albums per page of a category or tag listing. */
    private const TAXONOMY_PAGE_SIZE = 60;

    private const MAX_EXCLUDED_IDS = 5000;

    private ?NavigationService $navigationService = null;
    private ?PageCacheService $pageCacheService = null;

    public function __construct(private readonly Database $db, private readonly Twig $view)
    {
        parent::__construct();
    }

    /**
     * Get or create PageCacheService instance (lazy loading).
     */
    private function getPageCacheService(): PageCacheService
    {
        if (!$this->pageCacheService instanceof \App\Services\PageCacheService) {
            $settings = new \App\Services\SettingsService($this->db);
            $this->pageCacheService = new PageCacheService($settings, $this->db);
        }
        return $this->pageCacheService;
    }

    /** @see PageCacheService::claimRegeneration() */
    private function claimPageRegeneration(string $cacheKey): bool
    {
        return $this->getPageCacheService()->claimRegeneration($cacheKey);
    }

    /**
     * Get valid template IDs from database (cached for performance).
     * SECURITY: Prevents cache poisoning via arbitrary template IDs in URL.
     *
     * @return array<int> Array of valid template IDs
     */
    private function getValidTemplateIds(): array
    {
        static $cache = null;
        if ($cache === null) {
            try {
                // Core templates (always active) + active custom templates.
                // Custom templates are addressed everywhere (URLs, switcher,
                // getGalleryTemplateById) in the 1000+id namespace — validate
                // the namespaced id, not the raw row id, or ?template=100X is
                // always rejected and silently falls back to the album default.
                $stmt = $this->db->pdo()->query('
                    SELECT id FROM templates
                    UNION
                    SELECT id + 1000 FROM custom_templates WHERE type = \'gallery\' AND is_active = 1
                ');
                $cache = array_map(intval(...), $stmt->fetchAll(\PDO::FETCH_COLUMN));
            } catch (\Throwable $e) {
                Logger::warning('Failed to load valid template IDs: ' . $e->getMessage(), [], 'security');
                $cache = [];
            }
        }
        return $cache;
    }

    /**
     * Generate inline base64 data URI for LQIP placeholder
     * PERFORMANCE: Small LQIP images (~1-2KB) are faster inline than HTTP request
     * SECURITY: Validates path to prevent directory traversal attacks
     *
     * @param string $lqipPath Filesystem path to LQIP file (must start with /)
     * @return string|null Base64 data URI or null on error
     */
    private function generateLQIPDataUri(string $lqipPath): ?string
    {
        // Security: Validate path format (must start with /)
        if (!str_starts_with($lqipPath, '/')) {
            return null;
        }

        // Security: Validate path matches expected LQIP format /media/{imageId}_lqip.(jpg|webp|png)
        // This prevents path traversal attempts disguised as valid paths
        if (!preg_match('#^/media/\d+_lqip\.(jpg|webp|png)$#', $lqipPath)) {
            Logger::warning('LQIP path format validation failed', [
                'lqip_path' => $lqipPath
            ], 'security');
            return null;
        }

        $root = dirname(__DIR__, 3);
        $publicDir = $root . '/public';
        $absolutePath = $publicDir . $lqipPath;

        // Security: Canonicalize path and verify it's within public directory
        $realPath = realpath($absolutePath);
        $realPublicDir = realpath($publicDir);

        if ($realPath === false || $realPublicDir === false) {
            return null;
        }

        // Security: Prevent directory traversal
        if (!str_starts_with($realPath, $realPublicDir . DIRECTORY_SEPARATOR)) {
            Logger::warning('LQIP path traversal attempt blocked', [
                'lqip_path' => $lqipPath,
                'real_path' => $realPath,
                'public_dir' => $realPublicDir
            ], 'security');
            return null;
        }

        // Only inline if file is small enough (max 5KB to avoid HTML bloat)
        $size = filesize($realPath);
        if ($size === false || $size > 5120) {
            return $lqipPath; // Return path for <img src> instead
        }

        $content = @file_get_contents($realPath);
        if ($content === false) {
            return null;
        }

        // Determine MIME type
        $mimeType = 'image/jpeg';
        if (str_ends_with($lqipPath, '.webp')) {
            $mimeType = 'image/webp';
        } elseif (str_ends_with($lqipPath, '.png')) {
            $mimeType = 'image/png';
        }

        return 'data:' . $mimeType . ';base64,' . base64_encode($content);
    }

    /**
     * Schedule home page cache regeneration after response is sent.
     * Uses register_shutdown_function for deferred execution.
     */
    private function scheduleHomeRegeneration(): void
    {
        static $scheduled = false;
        if ($scheduled) {
            return; // Prevent multiple regenerations per request
        }
        $scheduled = true;

        $db = $this->db;
        register_shutdown_function(function () use ($db) {
            $fh = null;
            try {
                // File lock to prevent thundering herd on concurrent requests
                $lockFile = dirname(__DIR__, 3) . '/storage/tmp/home_cache_warm.lock';
                $lockDir = dirname($lockFile);
                if (!is_dir($lockDir)) {
                    @mkdir($lockDir, 0775, true);
                }
                $fh = @fopen($lockFile, 'c');
                if ($fh === false || !@flock($fh, LOCK_EX | LOCK_NB)) {
                    // Another process already warming cache
                    if ($fh !== false) {
                        @fclose($fh);
                        $fh = null;
                    }
                    return;
                }

                // Flush output to client first (if possible)
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }

                $cacheService = new \App\Services\CacheWarmService($db);
                $cacheService->warmHome();
                Logger::info('Home cache regenerated via lazy regeneration');
            } catch (\Throwable $e) {
                Logger::warning('Home cache lazy regeneration failed: ' . $e->getMessage());
            } finally {
                if (isset($fh) && is_resource($fh)) {
                    @flock($fh, LOCK_UN);
                    @fclose($fh);
                }
            }
        });
    }

    private function buildSeo(Request $request, string $title, string $description = '', ?string $imagePath = null, ?string $overrideTitle = null): array
    {
        $svc = new \App\Services\SettingsService($this->db);
        $siteName = (string) ($svc->get('seo.site_title', 'Portfolio') ?? 'Portfolio');
        $ogSite = (string) ($svc->get('seo.og_site_name', $siteName) ?? $siteName);
        $robots = (string) ($svc->get('seo.robots_default', 'index,follow') ?? 'index,follow');
        $canonicalBaseSetting = (string) ($svc->get('seo.canonical_base_url', '') ?? '');
        $logo = (string) ($svc->get('site.logo', '') ?? '');

        // Complete structured-data shape (single source of truth). See
        // TwigGlobalsCache::buildSchemaArray — the per-page `schema` here shadows
        // the Twig global but carries the exact same keys.
        $schema = \App\Services\TwigGlobalsCache::buildSchemaArray($svc);

        // The request URI is already reverse-proxy corrected by
        // TrustedProxyMiddleware, so scheme + authority (host:port) are the
        // public ones. getPath() already includes the app base path, so the
        // canonical base must NOT append basePath again (that produced the
        // historical /sub/sub/... doubling), and the authority must keep the
        // port for non-standard-port installs.
        $uri = $request->getUri();
        $path = $uri->getPath();
        $roots = BaseUrlService::canonicalRoots($request, $this->basePath, $canonicalBaseSetting);
        $root = $roots['root'];
        $canonicalUrl = $root . $path;
        // Absolute site base INCLUDING the subdirectory, for JSON-LD/breadcrumbs
        // that build full URLs from root-relative paths (e.g. /album/{slug}).
        $canonicalBase = $roots['base'];
        $schema['canonical_base'] = $canonicalBase;

        // A caller can supply the final <title> verbatim (no site-name suffix) —
        // used by the home page, whose title is "{Site title} — {tagline}".
        if ($overrideTitle !== null && trim($overrideTitle) !== '') {
            $pageTitle = trim($overrideTitle);
        } else {
            $pageTitle = trim($title) !== '' ? ($title . ' — ' . $siteName) : $siteName;
        }
        $desc = $this->truncateMeta(trim(strip_tags($description)));

        $metaImg = $imagePath ?: $logo;
        if ($metaImg) {
            if (!str_starts_with($metaImg, 'http')) {
                $metaImg = str_starts_with($metaImg, '/') ? $canonicalBase . $metaImg : $canonicalBase . '/' . ltrim($metaImg, '/');
            }
        } else {
            $metaImg = '';
        }

        return [
            'page_title' => $pageTitle,
            'meta_description' => $desc,
            'meta_image' => $metaImg,
            'canonical_url' => $canonicalUrl,
            'canonical_base' => $canonicalBase,
            'og_site_name' => $ogSite,
            'robots' => $robots,
            'current_url' => $uri->__toString(),
            'schema' => $schema,
        ];
    }

    /**
     * Rebuild request-derived album SEO on every cache hit. Cached presentation
     * data is portable; scheme, authority, canonical base and schema are not.
     *
     * @param array<string, mixed> $album
     * @param array<string, mixed> $cachedData
     * @return array<string, mixed>
     */
    private function albumRequestSeo(Request $request, array $album, array $cachedData): array
    {
        $title = trim((string) ($album['seo_title'] ?? '')) ?: (string) ($album['title'] ?? '');
        $description = trim((string) ($album['seo_description'] ?? ''))
            ?: (string) ($album['excerpt'] ?? '');

        $image = trim((string) ($album['og_image_path'] ?? ''));
        if ($image === '') {
            $image = trim((string) ($cachedData['seo_image_path'] ?? ''));
        }
        if ($image === '') {
            $cachedImage = (string) ($cachedData['meta_image'] ?? '');
            if ($cachedImage !== '') {
                $parsedPath = parse_url($cachedImage, PHP_URL_PATH);
                if (is_string($parsedPath) && $parsedPath !== '') {
                    $image = $parsedPath;
                    if ($this->basePath !== '' && str_starts_with($image, $this->basePath . '/')) {
                        $image = substr($image, strlen($this->basePath));
                    }
                }
            }
        }

        $seo = $this->buildSeo($request, $title, $description, $image !== '' ? $image : null);
        $canonicalOverride = trim((string) ($album['canonical_url'] ?? ''));
        if ($canonicalOverride !== '') {
            $seo['canonical_url'] = $canonicalOverride;
        }

        $isNsfw = !empty($album['is_nsfw']);
        $seo['robots'] = ($isNsfw ? 'noindex' : (($album['robots_index'] ?? 1) ? 'index' : 'noindex'))
            . ','
            . ($isNsfw ? 'nofollow' : (($album['robots_follow'] ?? 1) ? 'follow' : 'nofollow'));

        $schemaType = trim((string) ($album['schema_type'] ?? ''));
        if ($schemaType !== '') {
            $seo['og_type'] = $schemaType;
        } else {
            // Do not retain a now-removed per-album override from an older cache.
            $seo['og_type'] = null;
        }

        return $seo;
    }

    /**
     * Request-derived SEO for cached category/tag listings.
     *
     * @param array<string, mixed> $entity
     * @return array<string, mixed>
     */
    private function taxonomyRequestSeo(Request $request, array $entity, string $type, int $page = 1): array
    {
        $name = (string) ($entity['name'] ?? '');
        $slug = (string) ($entity['slug'] ?? '');
        if ($type === 'tag') {
            $description = trans(
                'seo.tag_description',
                ['name' => $name],
                'Photography albums tagged with: ' . $name
            );
            $title = '#' . $name;
            $url = '/tag/' . $slug;
        } else {
            $description = trans(
                'seo.category_description',
                ['name' => $name],
                'Photography albums in category: ' . $name
            );
            $title = $name;
            $url = '/category/' . $slug;
        }

        $seo = $this->buildSeo($request, $title, $description);
        $seo['canonical_url'] .= self::pageQuery($page);
        $seo['breadcrumbs'] = [
            ['name' => trans('nav.home', [], 'Home'), 'url' => '/'],
            ['name' => $title, 'url' => $url],
        ];

        return $seo;
    }

    /**
     * The chosen cover as the album templates need it: only formats every
     * browser decodes, no placeholders, no private paths (the template picks the
     * widest variant, the first one on a tie). Protected albums use the
     * session-checked media URLs, like the photos of the grid.
     *
     * @param array<string, mixed> $cover Image row with its `variants`
     * @return array<string, mixed>
     */
    private function heroCover(array $cover, bool $protectedMedia): array
    {
        $byFormat = ['webp' => [], 'jpg' => [], 'avif' => []];
        foreach ((array) ($cover['variants'] ?? []) as $variant) {
            $name = (string) ($variant['variant'] ?? '');
            $format = (string) ($variant['format'] ?? '');
            $path = (string) ($variant['path'] ?? '');
            if (!isset($byFormat[$format]) || in_array($name, ['blur', 'lqip'], true)
                || $path === '' || str_starts_with($path, '/storage/')) {
                continue;
            }
            $byFormat[$format][] = [
                'variant' => $name,
                'format' => $format,
                'path' => $protectedMedia
                    ? '/media/protected/' . (int) $cover['id'] . '/' . $name . '.' . $format
                    : $path,
                'width' => (int) ($variant['width'] ?? 0),
                'height' => (int) ($variant['height'] ?? 0),
            ];
        }

        return [
            'id' => (int) $cover['id'],
            'alt_text' => (string) ($cover['alt_text'] ?? ''),
            'variants' => array_merge(...array_values($byFormat)),
        ];
    }

    private function homeDescription(\App\Services\SettingsService $svc): string
    {
        $description = trim(strip_tags((string)$svc->get('seo.site_description', '')));
        return $description !== '' ? $description : trim(strip_tags((string)$svc->get('site.description', '')));
    }

    /**
     * Default home page <title>: "{Site title} — {tagline}" (falls back to just the site
     * title when no tagline is configured). Replaces the old literal "Home".
     */
    private function homePageTitle(\App\Services\SettingsService $svc): string
    {
        $custom = trim(strip_tags((string)$svc->get('seo.home_title', '')));
        if ($custom !== '') {
            return $custom;
        }
        $siteName = (string) ($svc->get('seo.site_title', 'Portfolio') ?? 'Portfolio');
        $tagline = $this->truncateMeta($this->homeDescription($svc), 80);
        return $tagline !== '' ? ($siteName . ' — ' . $tagline) : $siteName;
    }

    /**
     * Truncate a meta description to ~160 chars on a WORD boundary, appending an
     * ellipsis when trimmed — never a mid-word cut like mb_substr(0, 160).
     */
    private function truncateMeta(string $text, int $limit = 160): string
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) <= $limit) {
            return $text;
        }
        // Reserve one char for the ellipsis.
        $cut = mb_substr($text, 0, $limit - 1);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > 0) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }
        return rtrim($cut) . '…';
    }

    /**
     * Deterministic Open Graph image path from a variant list.
     *
     * Social scrapers commonly fail on AVIF/WebP, so pick an explicit JPG,
     * preferring a mid/large size (lg → xl → …); never a blur/lqip placeholder.
     *
     * @param array<int, array<string, mixed>> $variants
     */
    private function pickOgImagePath(array $variants): ?string
    {
        $jpgByName = [];
        foreach ($variants as $v) {
            if (($v['format'] ?? '') !== 'jpg' || empty($v['path'])) {
                continue;
            }
            $name = (string) ($v['variant'] ?? '');
            if ($name === 'blur' || $name === 'lqip') {
                continue;
            }
            $jpgByName[$name] = (string) $v['path'];
        }
        foreach (['lg', 'xl', 'xxl', 'md', 'sm'] as $pref) {
            if (!empty($jpgByName[$pref])) {
                return $jpgByName[$pref];
            }
        }
        return $jpgByName !== [] ? reset($jpgByName) : null;
    }

    /**
     * Whether full-precision GPS may be emitted to templates (settings-gated).
     * Cached per request.
     */
    private function exposeGps(): bool
    {
        static $flag = null;
        if ($flag === null) {
            $flag = \App\Support\GpsPrivacy::exposeEnabled($this->db);
        }
        return $flag;
    }

    /**
     * Coordinate value to expose to templates: full precision only when
     * seo.expose_gps is on, otherwise rounded to 2 decimals (~1 km) so exact
     * shooting locations are not leaked. Non-numeric/empty becomes null.
     */
    private function maskGpsCoord(mixed $value): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        return $this->exposeGps() ? (float) $value : round((float) $value, 2);
    }

    private function normalizeTemplateSettings(array $templateSettings): array
    {
        // Normalize possibly nested columns structure to flat integers
        if (isset($templateSettings['columns']) && is_array($templateSettings['columns'])) {
            $columnsCfg = [
                'desktop' => ['max' => 6, 'fallback' => 3],
                'tablet'  => ['max' => 4, 'fallback' => 2],
                'mobile'  => ['max' => 2, 'fallback' => 1],
            ];
            $normalizedColumns = [];
            foreach ($columnsCfg as $device => $cfg) {
                if (isset($templateSettings['columns'][$device])) {
                    $value = $templateSettings['columns'][$device];
                    while (is_array($value) && isset($value[$device])) {
                        $value = $value[$device];
                    }
                    $intValue = (int) $value;
                    $isValid = $intValue >= 1 && $intValue <= $cfg['max'];
                    $normalizedColumns[$device] = $isValid ? $intValue : $cfg['fallback'];
                }
            }
            $templateSettings['columns'] = $normalizedColumns;
        }
        if (isset($templateSettings['creative_layout']) && is_array($templateSettings['creative_layout'])) {
            $creative = $templateSettings['creative_layout'];
            $gap = isset($creative['gap']) ? (int) $creative['gap'] : 15;
            $gap = max(0, min(40, $gap));
            $templateSettings['creative_layout'] = [
                'gap' => $gap,
                'hover_tooltip' => array_key_exists('hover_tooltip', $creative) ? (bool) $creative['hover_tooltip'] : true
            ];
        }
        if (isset($templateSettings['gallery_wall']) && is_array($templateSettings['gallery_wall'])) {
            $wall = $templateSettings['gallery_wall'];
            $desktop = $wall['desktop'] ?? [];
            $tablet = $wall['tablet'] ?? [];
            $mobile = $wall['mobile'] ?? [];

            $templateSettings['gallery_wall'] = [
                'desktop' => [
                    'horizontal_ratio' => max(0.8, min(3.0, (float) ($desktop['horizontal_ratio'] ?? 1.5))),
                    'vertical_ratio' => max(0.4, min(1.5, (float) ($desktop['vertical_ratio'] ?? 0.67))),
                ],
                'tablet' => [
                    'horizontal_ratio' => max(0.8, min(3.0, (float) ($tablet['horizontal_ratio'] ?? 1.3))),
                    'vertical_ratio' => max(0.4, min(1.5, (float) ($tablet['vertical_ratio'] ?? 0.6))),
                ],
                'divider' => max(0, min(10, (int) ($wall['divider'] ?? 2))),
                'mobile' => [
                    'columns' => max(1, min(4, (int) ($mobile['columns'] ?? 2))),
                    'gap' => max(0, min(40, (int) ($mobile['gap'] ?? 8))),
                    'wide_every' => max(0, min(10, (int) ($mobile['wide_every'] ?? 5))),
                ],
            ];
        }
        return $templateSettings;
    }

    public function home(Request $request, Response $response): Response
    {
        $pdo = $this->db->pdo();
        $isAdmin = $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();

        // Allow template override via query parameter (for demo/preview)
        $queryParams = $request->getQueryParams();
        $validTemplates = HomeTemplates::BUILT_IN;
        if ($isAdmin && isset($queryParams['template'])) {
            $validTemplates = array_merge($validTemplates, array_keys(HomeTemplates::custom()));
        }
        $templateOverride = isset($queryParams['template']) && in_array($queryParams['template'], $validTemplates, true)
            ? $queryParams['template']
            : null;

        // Cache is only used for public view (no admin, no NSFW consent, no
        // template override, no unlocked-album session — N1). This ensures cached
        // data matches what an anonymous, no-access visitor sees.
        $canUseCache = !$isAdmin && !$nsfwConsent && $templateOverride === null
            && empty($_SESSION['album_access']);

        // Try cache first for public view
        if ($canUseCache) {
            $cacheService = $this->getPageCacheService();
            $cached = $cacheService->get('home');

            if ($cached !== null && isset($cached['template_file'], $cached['data']) && is_array($cached['data'])
                && $this->view->getLoader()->exists((string) $cached['template_file'])) {
                // Fresh cache hit - render with cached data + session-specific vars
                $svc = new \App\Services\SettingsService($this->db);
                $siteDescription = $this->homeDescription($svc);
                $seo = $this->buildSeo($request, 'Home', $siteDescription, null, $this->homePageTitle($svc));
                return $this->view->render($response, $cached['template_file'], array_merge($cached['data'], [
                    'page_title' => $seo['page_title'],
                    'meta_description' => $seo['meta_description'],
                    'meta_image' => $seo['meta_image'],
                    'current_url' => $seo['current_url'],
                    'canonical_url' => $seo['canonical_url'],
                    'og_site_name' => $seo['og_site_name'],
                    'robots' => $seo['robots'],
                    'schema' => $seo['schema'],
                    'canonical_base' => $seo['canonical_base'],
                    'nsfw_consent' => $nsfwConsent,
                    'is_admin' => $isAdmin,
                ]));
            }

            // Lazy regeneration: try stale cache while regenerating
            $staleCached = $cacheService->get('home', allowStale: true);
            if ($staleCached !== null && isset($staleCached['template_file'], $staleCached['data']) && is_array($staleCached['data'])
                && $this->view->getLoader()->exists((string) $staleCached['template_file'])) {
                // Serve stale data immediately for fast response
                $svc = new \App\Services\SettingsService($this->db);
                $siteDescription = $this->homeDescription($svc);
                $seo = $this->buildSeo($request, 'Home', $siteDescription, null, $this->homePageTitle($svc));

                // Schedule regeneration after response is sent
                $this->scheduleHomeRegeneration();

                // A stale body must not receive the validator of a concurrent
                // rebuild or remain fresh in the browser for another hour.
                $response = $response->withHeader('Cache-Control', 'no-store');
                return $this->view->render($response, $staleCached['template_file'], array_merge($staleCached['data'], [
                    'page_title' => $seo['page_title'],
                    'meta_description' => $seo['meta_description'],
                    'meta_image' => $seo['meta_image'],
                    'current_url' => $seo['current_url'],
                    'canonical_url' => $seo['canonical_url'],
                    'og_site_name' => $seo['og_site_name'],
                    'robots' => $seo['robots'],
                    'schema' => $seo['schema'],
                    'canonical_base' => $seo['canonical_base'],
                    'nsfw_consent' => $nsfwConsent,
                    'is_admin' => $isAdmin,
                ]));
            }
        }

        // Fetch home page settings
        $svc = new \App\Services\SettingsService($this->db);

        $homeTemplate = $templateOverride ?? (string) ($svc->get('home.template', 'classic') ?? 'classic');
        $homeSettings = [
            'template' => $homeTemplate,
            'hero_enabled' => \App\Services\SettingsService::boolean($svc->get('home.hero_enabled', true), true),
            'hero_show_title' => \App\Services\SettingsService::boolean($svc->get('home.hero_show_title', true), true),
            'hero_show_text' => \App\Services\SettingsService::boolean($svc->get('home.hero_show_text', true), true),
            'hero_title' => (string) ($svc->get('home.hero_title', 'Portfolio') ?? 'Portfolio'),
            'hero_subtitle' => (string) ($svc->get('home.hero_subtitle', 'A collection of analog and digital photography exploring light, form, and the beauty of everyday moments.') ?? 'A collection of analog and digital photography exploring light, form, and the beauty of everyday moments.'),
            'albums_title' => (string) ($svc->get('home.albums_title', 'Latest Albums') ?? 'Latest Albums'),
            'albums_subtitle' => (string) ($svc->get('home.albums_subtitle', 'Discover my recent photographic work, from analog experiments to digital explorations.') ?? 'Discover my recent photographic work, from analog experiments to digital explorations.'),
            'empty_title' => (string) ($svc->get('home.empty_title', 'No albums yet') ?? 'No albums yet'),
            'empty_text' => (string) ($svc->get('home.empty_text', 'Check back soon for new work.') ?? 'Check back soon for new work.'),
            'gallery_scroll_direction' => (string) ($svc->get('home.gallery_scroll_direction', 'vertical') ?? 'vertical'),
            'gallery_text_title' => (string) ($svc->get('home.gallery_text_title', '') ?? ''),
            'gallery_text_content' => (string) ($svc->get('home.gallery_text_content', '') ?? ''),
            // Masonry settings (with defensive clamping)
            'masonry_gap_h' => max(0, min(40, (int) ($svc->get('home.masonry_gap_h', 0) ?? 0))),
            'masonry_gap_v' => max(0, min(40, (int) ($svc->get('home.masonry_gap_v', 0) ?? 0))),
            'masonry_col_desktop' => max(2, min(8, (int) ($svc->get('home.masonry_col_desktop', 5) ?? 5))),
            'masonry_col_tablet' => max(2, min(6, (int) ($svc->get('home.masonry_col_tablet', 3) ?? 3))),
            'masonry_col_mobile' => max(1, min(4, (int) ($svc->get('home.masonry_col_mobile', 1) ?? 1))),
            'masonry_layout_mode' => in_array((string) ($svc->get('home.masonry_layout_mode', 'fullwidth') ?? 'fullwidth'), ['fullwidth', 'boxed'], true) ? (string) $svc->get('home.masonry_layout_mode', 'fullwidth') : 'fullwidth',
            // NOTE: 0 no longer means "unlimited" — HomeImageService::getAllImages()
            // treats 0/unset as "use the default cap" (150). The admin UI text may
            // still describe 0 as unlimited; explicit values are honoured up to 5000.
            'masonry_max_images' => max(0, min(5000, (int) ($svc->get('home.masonry_max_images', 0) ?? 0))),
        ];

        // Pagination parameters (from settings)
        $perPage = (int) $svc->get('pagination.limit', 12);

        $includeNsfw = $isAdmin || $nsfwConsent;
        // Home access scoping (mirrors HomeImageService): for visitors,
        // password-protected albums are never previewed and NSFW albums appear
        // only with consent; admins also see protected albums. Albums hidden
        // from the homepage stay out for everyone. Filtering in SQL keeps the
        // LIMIT page full and the count free of hidden albums.
        $accessSql = (new \App\Services\HomeAlbumVisibility($this->db))->eligibleSql($isAdmin);
        if (!$includeNsfw) {
            $accessSql .= ' AND a.is_nsfw = 0';
        }

        // Total count of eligible published albums.
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM albums a WHERE a.is_published = 1' . $accessSql);
        $countStmt->execute();
        $totalAlbums = (int) $countStmt->fetchColumn();

        // Latest eligible published albums.
        $stmt = $pdo->prepare('
            SELECT a.*, c.name as category_name, c.slug as category_slug
            FROM albums a
            JOIN categories c ON c.id = a.category_id
            WHERE a.is_published = 1' . $accessSql . '
            ORDER BY ' . \App\Services\HomeImageService::albumOrderSql($homeTemplate) . '
            LIMIT :limit
        ');
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->execute();
        $albums = $stmt->fetchAll();

        // Enrich with cover images and tags + flag locked/NSFW for rendering.
        $albums = $this->filterAlbumsByAccess($albums, $isAdmin, $nsfwConsent);

        // Calculate pagination info
        $hasMore = $totalAlbums > $perPage;

        // Get categories for navigation with hierarchy
        // Include NSFW albums in count if user has admin access or global NSFW consent
        $includeNsfw = $isAdmin || $nsfwConsent;
        $parentCategories = $this->getNavigationService()->getParentCategoriesForNavigation($includeNsfw);

        // Keep flat list for backward compatibility
        $categories = [];
        foreach ($parentCategories as $parent) {
            if ($parent['albums_count'] > 0) {
                $categories[] = $parent;
            }
            foreach ($parent['children'] as $child) {
                if ($child['albums_count'] > 0) {
                    $categories[] = $child;
                }
            }
        }

        // Tags are already available globally via nav_tags (see index.php)
        // Only fetch here if not in global scope (fallback)
        $tags = [];

        // Progressive image loading: load initial batch
        // Use HomeImageService for reusable fetch logic
        $homeImageService = new \App\Services\HomeImageService($this->db);

        // Full-grid templates load ALL unique images (no album-diversity looping, which
        // repeats photos). The new editorial/justified/slideshow/split/bento/filmstrip
        // templates are grid layouts like masonry, so they share this unique-image path
        // to avoid duplicate photos. Classic/modern/parallax/snap/gallery keep diversity.
        $gridTemplates = ['masonry', 'editorial', 'justified', 'slideshow', 'split', 'bento', 'filmstrip'];
        if (in_array($homeTemplate, $gridTemplates, true)) {
            // Masonry: load ALL unique images at once (no progressive loading, no looping/duplicates)
            // CSS columns reflow ALL items when appending, causing jarring visual shifts.
            // Loading everything upfront provides stable, predictable layout.
            // Use limit=0 to get all unique images without the infinite loop duplication.
            // masonry_max_images is a masonry-only cap (its admin control lives in the
            // masonry panel), so apply it ONLY to masonry — otherwise a value set while
            // masonry was active would silently truncate the other grid templates.
            $masonryMaxImages = $homeTemplate === 'masonry' ? ($homeSettings['masonry_max_images'] ?? 0) : 0;
            $imageResult = $homeImageService->getAllImages($masonryMaxImages, $includeNsfw);
            // Preserve the interleaved order, but only enrich photos Twig actually renders.
            $visibleLimit = ['slideshow' => 15, 'split' => 24][$homeTemplate] ?? null;
            if ($visibleLimit !== null) {
                $imageResult['images'] = array_slice($imageResult['images'], 0, $visibleLimit);
            }
            $shownImageIds = array_column($imageResult['images'], 'id');
            $shownAlbumIds = array_values(array_unique(array_column($imageResult['images'], 'album_id')));
            $totalImagesCount = $imageResult['totalImages'];
            // Disable progressive loading for masonry - CSS columns can't handle it
            $hasMoreImages = false;
        } else {
            // Other templates: album diversity (1 image per album)
            // The classic desktop wall divides its opening set across three tracks.
            $initialLimit = $homeTemplate === 'classic' ? 18 : 12;
            $imageResult = $homeImageService->getInitialImages($initialLimit, $includeNsfw);
            $shownImageIds = $imageResult['shownImageIds'];
            $shownAlbumIds = $imageResult['shownAlbumIds'];
            $totalImagesCount = $imageResult['totalImages'];
            $hasMoreImages = $totalImagesCount > count($imageResult['images']);
        }

        // Process images with responsive sources (batch to avoid N+1 queries)
        $allImages = $this->processImageSourcesBatch($imageResult['images']);

        // Build categories dynamically from loaded images (not from NavigationService)
        // This ensures categories only appear in filter if they have visible images
        // (respects NSFW filtering, progressive loading limits, etc.)
        $loadedCategorySlugs = [];
        foreach ($allImages as $image) {
            if (!empty($image['category_slugs'])) {
                foreach (explode(',', (string) $image['category_slugs']) as $slug) {
                    $slug = trim($slug);
                    if ($slug !== '') {
                        $loadedCategorySlugs[$slug] = true;
                    }
                }
            }
        }

        // Filter categories to only include those with loaded images
        $categories = array_filter($categories, fn ($cat) => isset($loadedCategorySlugs[$cat['slug']]));
        $categories = array_values($categories); // Re-index array

        // Also filter parent_categories for mega menu consistency
        $parentCategories = array_filter($parentCategories, function ($parent) use ($loadedCategorySlugs) {
            // Check if parent has loaded images
            if (isset($loadedCategorySlugs[$parent['slug']])) {
                return true;
            }
            // Check if any child has loaded images
            foreach ($parent['children'] as $child) {
                if (isset($loadedCategorySlugs[$child['slug']])) {
                    return true;
                }
            }
            return false;
        });
        // Filter children within each parent category
        foreach ($parentCategories as &$parent) {
            $parent['children'] = array_filter($parent['children'], fn ($child) => isset($loadedCategorySlugs[$child['slug']]));
            $parent['children'] = array_values($parent['children']);
        }
        unset($parent); // Break reference
        $parentCategories = array_values($parentCategories); // Re-index array

        $siteDescription = $this->homeDescription($svc);
        $seo = $this->buildSeo($request, 'Home', $siteDescription, null, $this->homePageTitle($svc));

        // Select template based on home.template setting
        $templateMap = [
            'modern' => 'frontend/home_modern.twig',
            'parallax' => 'frontend/home_parallax.twig',
            'masonry' => 'frontend/home_masonry.twig',
            'snap' => 'frontend/home_snap.twig',
            'gallery' => 'frontend/home_gallery.twig',
            'editorial' => 'frontend/home_editorial.twig',
            'justified' => 'frontend/home_justified.twig',
            'slideshow' => 'frontend/home_slideshow.twig',
            'split' => 'frontend/home_split.twig',
            'bento' => 'frontend/home_bento.twig',
            'filmstrip' => 'frontend/home_filmstrip.twig',
        ];
        // Templates added by plugins; a missing one falls back to the classic home.
        $customTemplate = HomeTemplates::find($homeTemplate);
        $templateFile = $templateMap[$homeTemplate] ?? $customTemplate['template_file'] ?? 'frontend/home.twig';

        // Get galleries slug for JSON-LD SearchAction
        $galleriesSlug = PagePermalinks::slug($svc, 'galleries');

        // Build cacheable data (excludes session-specific vars like nsfw_consent, is_admin)
        $cacheableData = [
            'albums' => $albums,
            'categories' => $categories,
            'parent_categories' => $parentCategories,
            'tags' => $tags,
            'all_images' => $allImages,
            'has_more' => $hasMore,
            'total_albums' => $totalAlbums,
            'home_settings' => $homeSettings,
            'galleries_slug' => $galleriesSlug,
            // Progressive loading tracking data
            'shown_image_ids' => $shownImageIds,
            'shown_album_ids' => $shownAlbumIds,
            'total_images' => $totalImagesCount,
            'has_more_images' => $hasMoreImages,
        ] + (array) ($customTemplate['view_data'] ?? []);

        // Save to cache for future public requests (excludes admin/NSFW users)
        if ($canUseCache) {
            $this->getPageCacheService()->set('home', [
                'template_file' => $templateFile,
                'data' => $cacheableData,
            ]);
        }

        return $this->view->render($response, $templateFile, array_merge($cacheableData, [
            'page_title' => $seo['page_title'],
            'meta_description' => $seo['meta_description'],
            'meta_image' => $seo['meta_image'],
            'current_url' => $seo['current_url'],
            'canonical_url' => $seo['canonical_url'],
            'og_site_name' => $seo['og_site_name'],
            'robots' => $seo['robots'],
            'schema' => $seo['schema'],
            'canonical_base' => $seo['canonical_base'],
            'nsfw_consent' => $nsfwConsent,
            'is_admin' => $isAdmin,
        ]));
    }

    /**
     * API endpoint for progressive image loading.
     *
     * Query params:
     * - exclude: comma-separated image IDs already shown
     * - excludeAlbums: comma-separated album IDs already represented (not used in masonry mode)
     * - limit: max images to return (default 20, max 100)
     * - mode: 'masonry' for all images without album diversity (default: album diversity)
     *
     * Algorithm: prioritizes images from albums not yet shown, then fills with others.
     * Masonry mode: loads any unique images without album diversity priority.
     */
    public function homeGalleryApi(Request $request, Response $response): Response
    {
        $isAdmin = $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();
        $includeNsfw = $isAdmin || $nsfwConsent;

        $params = $request->getQueryParams();
        // High enough for every id a request line can carry: dropping some would
        // send photos the visitor already has.
        $excludeImageIds = QueryParam::ids($params['exclude'] ?? null, self::MAX_EXCLUDED_IDS);
        $excludeAlbumIds = QueryParam::ids($params['excludeAlbums'] ?? null, self::MAX_EXCLUDED_IDS);
        $limit = max(1, min(100, QueryParam::int($params['limit'] ?? null, 20)));
        $mode = ($params['mode'] ?? '') === 'masonry' ? 'masonry' : 'default';

        // Use HomeImageService for progressive loading
        $homeImageService = new \App\Services\HomeImageService($this->db);

        if ($mode === 'masonry') {
            // Masonry mode: load unique images without album diversity
            $result = $homeImageService->getMoreMasonryImages($excludeImageIds, $limit, $includeNsfw);
            $newAlbumIds = []; // Not tracked in masonry mode
        } else {
            // Default mode: album-diverse progressive loading
            $result = $homeImageService->getMoreImages($excludeImageIds, $excludeAlbumIds, $limit, $includeNsfw);
            $newAlbumIds = $result['newAlbumIds'];
        }

        // Process images (sources etc)
        $images = $this->processImageSourcesBatch($result['images']);

        // Prepare JSON response
        $basePath = $this->basePath;
        $data = array_map(function ($img) use ($basePath) {
            // Security: never expose non-public storage paths (/storage/originals/)
            $fallbackSrc = $img['fallback_src'] ?? '';
            if ($fallbackSrc === '' || str_starts_with((string) $fallbackSrc, '/storage/')) {
                $fallbackSrc = '';
            }

            // Get best public URL from variants (never use original_path for web display)
            // original_path points to /storage/originals/ which is not web-accessible
            $publicUrl = $fallbackSrc;
            if ($publicUrl === '') {
                // Try to get any public variant path from sources
                foreach (['jpg', 'webp', 'avif'] as $format) {
                    $sources = $img['sources'][$format] ?? [];
                    if (!empty($sources)) {
                        // Sources are in format "path widthw" - extract path
                        $parts = explode(' ', (string) $sources[0]);
                        $path = $parts[0] ?? '';
                        if ($path !== '' && !str_starts_with($path, '/storage/')) {
                            $publicUrl = $path;
                            break;
                        }
                    }
                }
            }

            return [
                'id' => (int) $img['id'],
                'album_id' => (int) $img['album_id'],
                'url' => $publicUrl !== '' && str_starts_with($publicUrl, '/') ? $basePath . $publicUrl : $publicUrl,
                'fallback_src' => $fallbackSrc !== '' && str_starts_with($fallbackSrc, '/') ? $basePath . $fallbackSrc : $fallbackSrc,
                'width' => (int) $img['width'],
                'height' => (int) $img['height'],
                'alt' => $img['alt_text'] ?: $img['album_title'],
                'album_slug' => $img['album_slug'],
                'album_title' => $img['album_title'],
                'sources' => $this->formatSourcesForJson($img['sources'] ?? [], $basePath)
            ];
        }, $images);

        $response->getBody()->write(json_encode([
            'images' => $data,
            'newAlbumIds' => $newAlbumIds,
            'hasMore' => $result['hasMore'],
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function formatSourcesForJson(array $sources, string $basePath): array
    {
        $formatted = [];
        foreach ($sources as $fmt => $srcs) {
            $formatted[$fmt] = [];
            foreach ($srcs as $src) {
                $parts = explode(' ', (string) $src);
                $url = $parts[0];
                if (str_starts_with($url, '/')) {
                    $url = $basePath . $url;
                }
                $formatted[$fmt][] = $url . (isset($parts[1]) ? ' ' . $parts[1] : '');
            }
        }
        return $formatted;
    }

    /**
     * Resolve the cached layout spec against this request's (already
     * privacy-masked) image rows. Empty when the album has no published layout.
     *
     * @param array<string, mixed> $data cacheable album page data
     * @return array<string, mixed>
     */
    private function albumLayoutData(array $data): array
    {
        if (!isset($data['album_layout_spec']) || !is_array($data['album_layout_spec'])) {
            return [];
        }
        $images = is_array($data['images'] ?? null) ? array_values($data['images']) : [];

        $layout = (new \App\Services\AlbumLayoutService($this->db))->resolve(
            $data['album_layout_spec'], $images
        );
        $displayed = [];
        foreach ($layout['blocks'] as $block) {
            foreach ($block['photos'] ?? [] as $photo) {
                $displayed[] = $photo;
            }
        }

        return [
            'album_layout' => $layout,
            'album_layout_images' => array_merge($displayed, $layout['remaining']),
        ];
    }

    public function album(Request $request, Response $response, array $args): Response
    {
        return $this->renderAlbum($request, $response, (string) ($args['slug'] ?? ''));
    }

    public function previewAlbumLayout(Request $request, Response $response, int $albumId): Response
    {
        // Not isAdmin(): it is false while the admin browses the site "as a
        // visitor", and the editor preview must keep working in that mode.
        $this->ensureSession();
        if (empty($_SESSION['admin_id']) || !\App\Support\AdminSession::isCurrent()) {
            return $response->withStatus(403)->withHeader('Cache-Control', 'private, no-store');
        }

        $preview = $this->renderAlbum($request, $response, '', $albumId)
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow, noimageindex');
        return $preview->getStatusCode() === 200
            ? $preview->withHeader('X-Cimaise-Layout-Preview', '1')
            : $preview;
    }

    private function renderAlbum(Request $request, Response $response, string $slug, ?int $previewAlbumId = null): Response
    {
        $layoutPreview = $previewAlbumId !== null;
        $params = $request->getQueryParams();
        $templateId = isset($params['template']) ? QueryParam::int($params['template']) : null;
        $pdo = $this->db->pdo();
        $templateService = new \App\Services\TemplateService($this->db);

        $albumCondition = $layoutPreview ? 'a.id = :album' : 'a.slug = :album AND a.is_published = 1';
        $stmt = $pdo->prepare('
            SELECT a.*, c.name as category_name, c.slug as category_slug,
                   t.name as template_name, t.slug as template_slug, t.settings as template_settings, t.libs as template_libs
            FROM albums a 
            JOIN categories c ON c.id = a.category_id 
            LEFT JOIN templates t ON t.id = a.template_id
            WHERE ' . $albumCondition);
        $stmt->execute([':album' => $previewAlbumId ?? $slug]);
        $album = $stmt->fetch();

        if (!$album) {
            return $this->view->render($response->withStatus(404), 'frontend/404.twig', [
                'page_title' => '404 — Album not found',
                'meta_description' => 'Album not found or unpublished'
            ]);
        }

        // Check if user is admin (admins bypass password/NSFW protection)
        $isAdmin = $layoutPreview || $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();

        // Password protection with session timeout - skip for admins
        if (!empty($album['password_hash']) && !$isAdmin) {
            $allowed = $this->hasAlbumPasswordAccess((int) $album['id'], (string) $album['password_hash']);

            if (!$allowed) {
                // Categories for header menu
                $navCategories = $this->getNavigationService()->getNavigationCategories();
                $query = $request->getQueryParams();
                // Pass error type: '1' for wrong password, 'nsfw' for NSFW confirmation required
                $error = QueryParam::text($query['error'] ?? '');
                $gate = $this->view->render($response, 'frontend/album_password.twig', [
                    'album' => $album,
                    'categories' => $navCategories,
                    'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation(),
                    'page_title' => $album['title'] . ' — Protected',
                    'error' => $error,
                    // The lock screen is a thin gate, not the album — keep it out
                    // of the index (mirrors the NSFW gate below).
                    'robots' => 'noindex,nofollow',
                    'csrf' => $_SESSION['csrf'] ?? ''
                ]);
                // PW2: never let a shared cache store this lock screen — it embeds
                // a session-bound CSRF token and is served to first-time visitors
                // whose session isn't yet flagged session-dependent.
                return $gate->withHeader('Cache-Control', 'private, no-store, must-revalidate');
            }
        }

        // NSFW server-side enforcement for albums WITHOUT password protection
        // Albums with password already handle NSFW through the unlock flow
        $isNsfw = !empty($album['is_nsfw']);
        $nsfwConfirmed = $this->hasNsfwAlbumConsent((int) $album['id']);

        if ($isNsfw && !$isAdmin && empty($album['password_hash']) && !$nsfwConfirmed) {
            // Show NSFW gate page - user must confirm they're 18+ to view
            $navCategories = $this->getNavigationService()->getNavigationCategories();
            $gate = $this->view->render($response, 'frontend/nsfw_gate.twig', [
                'album' => $album,
                'categories' => $navCategories,
                'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation(),
                'page_title' => $album['title'] . ' — Age Verification Required',
                'csrf' => $_SESSION['csrf'] ?? '',
                'robots' => 'noindex,nofollow'
            ]);
            // PW2: same reasoning as the password gate — session-bound CSRF token,
            // served to not-yet-flagged first-time visitors. Keep it out of shared caches.
            return $gate->withHeader('Cache-Control', 'private, no-store, must-revalidate');
        }

        // Determine if album is cacheable (public, no password, no NSFW)
        // Template overrides are cached with separate keys (album_123 vs album_123_t5)
        $templateIdFromUrl = isset($params['template']) ? (int) $params['template'] : 0;

        // SECURITY: Validate template ID against database to prevent cache poisoning
        // Only accept template IDs that actually exist in the database
        if ($templateIdFromUrl > 0) {
            $validTemplateIds = $this->getValidTemplateIds();
            if (!in_array($templateIdFromUrl, $validTemplateIds, true)) {
                // Invalid template ID - reset to default and log attempt
                Logger::warning('Invalid template ID in URL', [
                    'template_id' => $templateIdFromUrl,
                    'album_id' => $album['id'],
                    'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
                ], 'security');
                $templateIdFromUrl = 0;
            }
        }

        // The album page design and the numeric photo layout are independent.
        // A preview must never consume or replace the published page cache.
        $pagePreview = $layoutPreview ? '' : $this->pageTemplatePreview($request, $isAdmin);
        $canUseCache = $pagePreview === '' && empty($album['password_hash']) && empty($album['is_nsfw']) && !$isAdmin;

        // Try cache first for public albums
        if ($canUseCache) {
            $cacheKey = PageCacheService::albumPageKey((int) $album['id'], $templateIdFromUrl);
            $cacheService = $this->getPageCacheService();
            $cached = $cacheService->get($cacheKey);

            if ($cached !== null && isset($cached['template_file'], $cached['data']) && is_array($cached['data'])) {
                // Pages cached while seo.expose_gps was on follow the CURRENT policy.
                if (isset($cached['data']['images']) && is_array($cached['data']['images'])) {
                    $cached['data']['images'] = \App\Support\GpsPrivacy::maskRows($cached['data']['images'], $this->exposeGps());
                }
                // Fresh cache hit - render with cached data + session-specific vars
                return $this->view->render($response, $cached['template_file'], array_merge(
                    $cached['data'],
                    $this->albumRequestSeo($request, (array) $album, $cached['data']),
                    $this->albumLayoutData($cached['data']),
                    [
                    'is_admin' => $isAdmin,
                    'nsfw_consent' => $nsfwConsent,
                    'csrf' => $_SESSION['csrf'] ?? ''
                    ]
                ));
            }

            // Stale-while-revalidate: serve the stale copy only while another
            // request holds the regeneration lock; otherwise fall through and
            // rebuild the page now.
            $staleCached = $cacheService->get($cacheKey, allowStale: true);
            if ($staleCached !== null && isset($staleCached['template_file'], $staleCached['data']) && is_array($staleCached['data'])
                && !$this->claimPageRegeneration($cacheKey)) {
                if (isset($staleCached['data']['images']) && is_array($staleCached['data']['images'])) {
                    $staleCached['data']['images'] = \App\Support\GpsPrivacy::maskRows($staleCached['data']['images'], $this->exposeGps());
                }
                $response = $response->withHeader('Cache-Control', 'no-store');
                return $this->view->render($response, $staleCached['template_file'], array_merge(
                    $staleCached['data'],
                    $this->albumRequestSeo($request, (array) $album, $staleCached['data']),
                    $this->albumLayoutData($staleCached['data']),
                    [
                    'is_admin' => $isAdmin,
                    'nsfw_consent' => $nsfwConsent,
                    'csrf' => $_SESSION['csrf'] ?? ''
                    ]
                ));
            }
        }

        $albumRef = $album['slug'] ?? (string) $album['id'];

        // Note: $templateIdFromUrl already defined above for cache check
        $finalTemplateId = null;
        $template = null;
        $templateSettings = [];

        // 1. Check for a valid template ID from the URL
        if ($templateIdFromUrl > 0) {
            $templateFromUrl = $templateService->getGalleryTemplateById($templateIdFromUrl);
            if ($templateFromUrl) {
                $template = $templateFromUrl;
                $finalTemplateId = $templateIdFromUrl;
            }
        }

        // 2. If no valid URL template, use the one assigned to the album
        if ($finalTemplateId === null) {
            if (!empty($album['custom_template_id'])) {
                $finalTemplateId = 1000 + (int) $album['custom_template_id'];
            } elseif (!empty($album['template_id'])) {
                $finalTemplateId = (int) $album['template_id'];
            }
        }

        // 3. If still no template, use the site-wide default
        if ($finalTemplateId === null) {
            $settingsService = new \App\Services\SettingsService($this->db);
            $defaultTemplateId = $settingsService->get('gallery.default_template_id');
            if ($defaultTemplateId) {
                $finalTemplateId = (int) $defaultTemplateId;
            }
        }

        // 4. Fetch the template data if we have an ID but no data yet
        if ($finalTemplateId > 0 && $template === null) {
            $template = $templateService->getGalleryTemplateById($finalTemplateId);
        }

        // 5. Decode settings or use a fallback
        if ($template && !empty($template['settings'])) {
            $templateSettings = is_array($template['settings'])
                ? $template['settings']
                : (json_decode((string) $template['settings'], true) ?: []);
        } else {
            // Final fallback to a basic grid if no template could be resolved at all
            $template = [
                'id' => 0,
                'name' => 'Simple Grid',
                'settings' => json_encode(['layout' => 'grid', 'columns' => ['desktop' => 3, 'tablet' => 2, 'mobile' => 1]])
            ];
            $templateSettings = ['layout' => 'grid', 'columns' => ['desktop' => 3, 'tablet' => 2, 'mobile' => 1]];
        }
        $templateSettings = $this->normalizeTemplateSettings($templateSettings);
        $templateSettings['template_slug'] = $template['slug'] ?? '';
        if (!empty($template['is_custom'])) {
            $layout = $templateSettings['layout'] ?? '';
            if ($layout !== 'masonry') {
                $templateSettings['layout'] = 'custom';
            }
        }

        // Normalize settings
        $templateSettings = $this->normalizeTemplateSettings($templateSettings);
        $templateId = $finalTemplateId;

        // Tags
        $tagsStmt = $pdo->prepare('SELECT t.* FROM tags t JOIN album_tag at ON at.tag_id = t.id WHERE at.album_id = :id ORDER BY t.name ASC');
        $tagsStmt->execute([':id' => $album['id']]);
        $tags = $tagsStmt->fetchAll();

        // Categories (multiple)
        $cats = [];
        try {
            $cstmt = $pdo->prepare('SELECT c.id, c.name, c.slug FROM categories c JOIN album_category ac ON ac.category_id = c.id WHERE ac.album_id = :id ORDER BY c.sort_order, c.name');
            $cstmt->execute([':id' => $album['id']]);
            $cats = $cstmt->fetchAll() ?: [];
        } catch (\Throwable) {
        }

        // Equipment (album-level pivot lists)
        // PERFORMANCE: Use batch loading (1 query) instead of 6 separate queries
        $equipment = ['cameras' => [], 'lenses' => [], 'film' => [], 'developers' => [], 'labs' => [], 'locations' => []];

        // 1. Check custom fields first (they take priority over DB relationships)
        if (!empty($album['custom_cameras'])) {
            $equipment['cameras'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_cameras'])));
        }
        if (!empty($album['custom_lenses'])) {
            $equipment['lenses'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_lenses'])));
        }
        if (!empty($album['custom_films'])) {
            $equipment['film'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_films'])));
        }
        if (!empty($album['custom_developers'])) {
            $equipment['developers'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_developers'])));
        }
        if (!empty($album['custom_labs'])) {
            $equipment['labs'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_labs'])));
        }

        // 2. For any equipment types not set via custom fields, load from DB in ONE query.
        // `locations` has no `custom_locations` column in the albums schema so it
        // is always sourced from the album_location pivot — we eager-load it
        // unconditionally on the same DB roundtrip below.
        try {
            $dbEquipment = \App\Services\ImageVariantsService::eagerLoadEquipment($pdo, [(int) $album['id']]);
            $albumEquip = $dbEquipment[(int) $album['id']] ?? [];

            // Merge only empty equipment types (preserve custom field priority)
            if (empty($equipment['cameras'])) {
                $equipment['cameras'] = $albumEquip['cameras'] ?? [];
            }
            if (empty($equipment['lenses'])) {
                $equipment['lenses'] = $albumEquip['lenses'] ?? [];
            }
            if (empty($equipment['film'])) {
                $equipment['film'] = $albumEquip['film'] ?? [];
            }
            if (empty($equipment['developers'])) {
                $equipment['developers'] = $albumEquip['developers'] ?? [];
            }
            if (empty($equipment['labs'])) {
                $equipment['labs'] = $albumEquip['labs'] ?? [];
            }
            $equipment['locations'] = $albumEquip['locations'] ?? [];
        } catch (\Throwable) {
            // Equipment tables might not exist yet
        }

        // Get album images
        $stmt = $pdo->prepare('
            SELECT i.*
            FROM images i
            WHERE i.album_id = :id
            ORDER BY i.sort_order ASC, i.id ASC
        ');
        $stmt->execute([':id' => $album['id']]);
        // Location privacy: rows go to public templates (captions, data-gps-*).
        $images = \App\Support\GpsPrivacy::maskRows($stmt->fetchAll(), $this->exposeGps());

        // PERFORMANCE: Eager load ALL variants in one query instead of N+1 queries
        // Before: 50 images = 50 queries. After: 50 images = 1 query
        $imageIds = array_column($images, 'id');
        $variantsByImage = \App\Services\ImageVariantsService::eagerLoadVariants($pdo, $imageIds);

        // Attach variants to images and format EXIF
        foreach ($images as &$image) {
            $image['variants'] = $variantsByImage[(int) $image['id']] ?? [];

            // Format EXIF for display
            if (!empty($image['exif'])) {
                $exif = is_array($image['exif'])
                    ? $image['exif']
                    : (json_decode((string) $image['exif'], true) ?: []);
                $image['exif_display'] = $this->formatExifForDisplay($exif, $image);
            }

            // PERFORMANCE: drop the raw EXIF JSON blobs once exif_display is
            // computed. Templates/JS only consume exif_display and the discrete
            // exif_make/exif_model/exif_lens_* columns — keeping the raw blobs
            // inflated the template payload and every page_cache entry.
            unset($image['exif'], $image['exif_extended']);
        }
        unset($image); // Break reference

        // Batch fetch metadata (camera, lens, film, developer, lab, location names)
        ImagesService::enrichWithMetadata($pdo, $images, 'album');

        // Fallback: if album has no equipment, extract unique values from images
        if (empty($equipment['cameras']) || empty($equipment['lenses']) || empty($equipment['film'])) {
            $imgCameras = [];
            $imgLenses = [];
            $imgFilms = [];
            foreach ($images as $img) {
                // Camera from image metadata
                $cam = $img['camera_name'] ?? ($img['custom_camera'] ?? null);
                if ($cam && !in_array($cam, $imgCameras, true)) {
                    $imgCameras[] = $cam;
                }
                // Lens from image metadata
                $lens = $img['lens_name'] ?? ($img['custom_lens'] ?? null);
                if ($lens && !in_array($lens, $imgLenses, true)) {
                    $imgLenses[] = $lens;
                }
                // Film from image metadata
                $film = $img['film_name'] ?? ($img['custom_film'] ?? null);
                if ($film && !in_array($film, $imgFilms, true)) {
                    $imgFilms[] = $film;
                }
            }
            // Use image data as fallback if album equipment is empty
            if (empty($equipment['cameras']) && $imgCameras !== []) {
                $equipment['cameras'] = $imgCameras;
            }
            if (empty($equipment['lenses']) && $imgLenses !== []) {
                $equipment['lenses'] = $imgLenses;
            }
            if (empty($equipment['film']) && $imgFilms !== []) {
                $equipment['film'] = $imgFilms;
            }
        }

        // Enrich images with custom fields
        try {
            $customFieldService = new \App\Services\CustomFieldService($pdo);
            $images = $customFieldService->enrichImagesWithCustomFields($images, (int) $album['id']);
            $albumCustomFields = $customFieldService->getAlbumMetadata((int) $album['id']);
        } catch (\Throwable) {
            // Custom fields tables may not exist yet
            $albumCustomFields = [];
        }

        // Compute unique filter options for Twig (avoid unsupported Twig filters like |unique)
        $processes = [];
        $cameras = [];
        foreach ($images as $img) {
            if (!empty($img['process']) && !in_array($img['process'], $processes, true)) {
                $processes[] = $img['process'];
            }
            $cam = $img['custom_camera'] ?? ($img['exif_display']['camera'] ?? null);
            if ($cam && !in_array($cam, $cameras, true)) {
                $cameras[] = $cam;
            }
        }

        // Get related albums (same category, excluding current)
        $stmt = $pdo->prepare('
            SELECT a.*, c.name as category_name, c.slug as category_slug
            FROM albums a 
            JOIN categories c ON c.id = a.category_id 
            WHERE a.category_id = :category_id AND a.id != :album_id AND a.is_published = 1
            ORDER BY a.published_at DESC 
            LIMIT 4
        ');
        $stmt->execute([':category_id' => $album['category_id'], ':album_id' => $album['id']]);
        $relatedAlbums = $stmt->fetchAll();

        $relatedAlbums = $this->filterAlbumsByAccess($relatedAlbums, $isAdmin, $nsfwConsent);

        // Get template libraries from the resolved template.
        // $template is guaranteed non-null by the resolution chain above; only
        // the libs key may be absent/empty on minimal templates.
        $templateLibs = [];
        if (!empty($template['libs'])) {
            $rawLibs = $template['libs'];
            if (is_array($rawLibs)) {
                $templateLibs = $rawLibs;
            } elseif ($rawLibs instanceof \Traversable) {
                $templateLibs = iterator_to_array($rawLibs, false);
            } elseif (is_string($rawLibs)) {
                $templateLibs = json_decode($rawLibs, true) ?: [];
            }
        }

        // Categories for header menu
        $navCategories = $this->getNavigationService()->getNavigationCategories();

        // Determine if album is protected (requires session access validation)
        $isProtectedAlbum = !empty($album['password_hash']) || !empty($album['is_nsfw']);

        // Enrich images with metadata and build PhotoSwipe-compatible data
        foreach ($images as &$image) {
            // Initialize with empty string - will be replaced by variant path if available
            // Never use original_path (points to /storage/originals/ which is not web-accessible)
            $bestUrl = '';
            $lightboxUrl = '';

            // PERFORMANCE: Use pre-loaded variants instead of querying per image
            // Grid: prefer largest public variant (format priority avif > webp > jpg)
            $vgr = \App\Services\ImageVariantsService::getBestGridVariant($image['variants'] ?? []);
            if ($vgr && !empty($vgr['path'])) {
                // For protected albums, use protected media URL instead of direct path
                if ($isProtectedAlbum && !$isAdmin) {
                    $bestUrl = '/media/protected/' . $image['id'] . '/' . $vgr['variant'] . '.' . $vgr['format'];
                } else {
                    $bestUrl = $vgr['path'];
                }
            }

            // Lightbox: for protected albums, use protected original URL
            $chosen = \App\Services\ImageVariantsService::getBestLightboxVariant($image['variants'] ?? []);
            if ($chosen !== null) {
                if ($isProtectedAlbum && !$isAdmin) {
                    $lightboxUrl = '/media/protected/' . $image['id'] . '/' . $chosen['variant'] . '.' . $chosen['format'];
                } else {
                    $lightboxUrl = $chosen['path'];
                }
            } else {
                $lightboxUrl = $bestUrl;
                // Always protect /storage/ paths for protected albums, regardless of allow_downloads
                if ($isProtectedAlbum && !$isAdmin && (empty($bestUrl) || str_starts_with((string) $bestUrl, '/storage/'))) {
                    $lightboxUrl = '/media/protected/' . $image['id'] . '/original';
                }
            }

            // Final fallback: if still pointing to /storage, use grid URL
            if (str_starts_with((string) $lightboxUrl, '/storage/')) {
                $lightboxUrl = $bestUrl;
            }

            // Build enhanced caption with equipment and location info
            // Use per-image data with album-level fallback for lightbox display
            $equipBits = [];
            $cameraDisp = $image['camera_name'] ?? ($image['custom_camera'] ?? null);
            $lensDisp = $image['lens_name'] ?? ($image['custom_lens'] ?? null);
            $filmDisp = $image['film_name'] ?? ($image['custom_film'] ?? null);
            $developerDisp = $image['developer_name'] ?? null;
            $labDisp = $image['lab_name'] ?? null;
            $locationDisp = $image['location_name'] ?? null;

            // Fallback to album-level equipment if per-image is empty
            if (empty($cameraDisp) && !empty($equipment['cameras'])) {
                $cameraDisp = is_array($equipment['cameras'][0] ?? null)
                    ? ($equipment['cameras'][0]['name'] ?? $equipment['cameras'][0])
                    : ($equipment['cameras'][0] ?? null);
            }
            if (empty($lensDisp) && !empty($equipment['lenses'])) {
                $lensDisp = is_array($equipment['lenses'][0] ?? null)
                    ? ($equipment['lenses'][0]['name'] ?? $equipment['lenses'][0])
                    : ($equipment['lenses'][0] ?? null);
            }
            if (empty($filmDisp) && !empty($equipment['film'])) {
                $filmDisp = is_array($equipment['film'][0] ?? null)
                    ? ($equipment['film'][0]['name'] ?? $equipment['film'][0])
                    : ($equipment['film'][0] ?? null);
            }
            if (empty($developerDisp) && !empty($equipment['developers'])) {
                $developerDisp = is_array($equipment['developers'][0] ?? null)
                    ? ($equipment['developers'][0]['name'] ?? $equipment['developers'][0])
                    : ($equipment['developers'][0] ?? null);
            }
            if (empty($labDisp) && !empty($equipment['labs'])) {
                $labDisp = is_array($equipment['labs'][0] ?? null)
                    ? ($equipment['labs'][0]['name'] ?? $equipment['labs'][0])
                    : ($equipment['labs'][0] ?? null);
            }

            // Store fallback values in image array for template data attributes
            $image['camera_name'] = $cameraDisp;
            $image['lens_name'] = $lensDisp;
            $image['film_name'] = $filmDisp;
            $image['developer_name'] = $developerDisp;
            $image['lab_name'] = $labDisp;
            $image['location_name'] = $locationDisp;

            if (!empty($cameraDisp)) {
                $equipBits[] = '<i class="fa-solid fa-camera mr-1"></i>' . htmlspecialchars((string) $cameraDisp, ENT_QUOTES);
            }
            if (!empty($lensDisp)) {
                $equipBits[] = '<i class="fa-solid fa-dot-circle mr-1"></i>' . htmlspecialchars((string) $lensDisp, ENT_QUOTES);
            }
            if (!empty($filmDisp)) {
                $equipBits[] = '<i class="fa-solid fa-film mr-1"></i>' . htmlspecialchars((string) $filmDisp, ENT_QUOTES);
            }

            // Add location information to PhotoSwipe caption
            if (!empty($image['location_name'])) {
                $equipBits[] = '<i class="fa-solid fa-map-marker-alt mr-1"></i>' . htmlspecialchars((string) $image['location_name'], ENT_QUOTES);
            }

            if (!empty($image['developer_name'])) {
                $equipBits[] = '<i class="fa-solid fa-flask mr-1"></i>' . htmlspecialchars((string) $image['developer_name'], ENT_QUOTES);
            }
            if (!empty($image['lab_name'])) {
                $equipBits[] = '<i class="fa-solid fa-industry mr-1"></i>' . htmlspecialchars((string) $image['lab_name'], ENT_QUOTES);
            }
            if (!empty($image['iso'])) {
                $equipBits[] = '<i class="fa-solid fa-signal mr-1"></i>ISO ' . (int) $image['iso'];
            }
            if (!empty($image['shutter_speed'])) {
                $equipBits[] = '<i class="fa-regular fa-clock mr-1"></i>' . htmlspecialchars($this->formatShutterSpeed($image['shutter_speed']) ?? (string) $image['shutter_speed'], ENT_QUOTES);
            }
            if (!empty($image['aperture']) && is_numeric($image['aperture'])) {
                $equipBits[] = '<i class="fa-solid fa-circle-half-stroke mr-1"></i>f/' . number_format((float) $image['aperture'], 1);
            }

            // Add custom fields to caption (with show_in_lightbox=1)
            if (!empty($image['custom_fields'])) {
                foreach ($image['custom_fields'] as $field) {
                    if (!empty($field['show_in_lightbox']) && !empty($field['values'])) {
                        $icon = preg_replace('/[^a-zA-Z0-9\-_\s]/', '', (string) ($field['icon'] ?? 'fa-tag'));
                        $valuesStr = htmlspecialchars(implode(', ', $field['values']), ENT_QUOTES);
                        $equipBits[] = '<i class="fa-solid ' . $icon . ' mr-1"></i>' . $valuesStr;
                    }
                }
            }

            $captionHtml = '';
            if (!empty($image['caption'])) {
                $captionHtml .= '<div class="mb-2">' . htmlspecialchars((string) $image['caption'], ENT_QUOTES) . '</div>';
            }
            if ($equipBits) {
                $captionHtml .= '<div class="flex flex-wrap gap-x-3 gap-y-1 justify-center text-sm">' . implode(' ', array_map(fn ($x) => '<span class="inline-flex items-center">' . $x . '</span>', $equipBits)) . '</div>';
            }

            // Build responsive sources for <picture>
            $sources = ['avif' => [], 'jxl' => [], 'webp' => [], 'jpg' => []];
            foreach (($image['variants'] ?? []) as $v) {
                if (!isset($sources[$v['format']])) {
                    continue;
                }
                // P3: never let placeholder variants into the srcset.
                $vType = strtolower((string) ($v['variant'] ?? ''));
                if ($vType === 'blur' || $vType === 'lqip') {
                    continue;
                }
                if (!empty($v['path']) && !str_starts_with((string) $v['path'], '/storage/')) {
                    // For protected albums, use protected media URLs
                    if ($isProtectedAlbum && !$isAdmin) {
                        $protectedUrl = '/media/protected/' . $image['id'] . '/' . $v['variant'] . '.' . $v['format'];
                        $sources[$v['format']][] = $protectedUrl . ' ' . (int) $v['width'] . 'w';
                    } else {
                        $sources[$v['format']][] = $v['path'] . ' ' . (int) $v['width'] . 'w';
                    }
                }
            }

            // Update image data for PhotoSwipe compatibility
            $image['url'] = $bestUrl;
            $image['lightbox_url'] = $lightboxUrl;
            $image['caption_html'] = $captionHtml;
            $image['alt'] = $image['alt_text'] ?: $album['title'];
            $image['sources'] = $sources;
            // P10: grid <img src> fallback = small grid variant, not the lightbox one.
            $image['fallback_src'] = $bestUrl ?: $lightboxUrl;
        }

        if ($layoutPreview) {
            // Use authenticated URLs for unpublished and protected images.
            foreach ($images as &$image) {
                $adminMedia = '/admin/media/images/' . (int) $image['id'];
                foreach ($image['variants'] as &$variant) {
                    $variant['path'] = $adminMedia . '/variants/' . $variant['variant'] . '.' . $variant['format'];
                }
                unset($variant);
                // Browser-ready variants, never the original: it can be a
                // 40 MP file or a HEIC that the browser cannot decode.
                $grid = \App\Services\ImageVariantsService::getBestGridVariant($image['variants']);
                $lightbox = \App\Services\ImageVariantsService::getBestLightboxVariant($image['variants']);
                $gridUrl = $grid['path'] ?? ($lightbox['path'] ?? $adminMedia . '/original');
                $image['url'] = $image['fallback_src'] = $gridUrl;
                $image['lightbox_url'] = $lightbox['path'] ?? $gridUrl;
            }
            unset($image);
        }

        // Gallery meta mapped from album for consistency with gallery view
        $galleryMeta = [
            'id' => (int) $album['id'],
            'title' => $album['title'],
            'category' => ['name' => $album['category_name'], 'slug' => $album['category_slug']],
            'categories' => $cats,
            'excerpt' => $album['excerpt'] ?? '',
            'slug' => $album['slug'],
            'body' => $album['body'] ?? '',
            'shoot_date' => $album['shoot_date'] ?? '',
            'show_date' => (int) ($album['show_date'] ?? 1),
            'tags' => $tags,
            'equipment' => $equipment,
            // Missing on a pre-1.4.24 schema: default to visible.
            'show_equipment' => (int) ($album['show_equipment'] ?? 1) === 1,
            'allow_downloads' => !empty($album['allow_downloads']),
            'cover' => null,
        ];

        // Ensure cover is available (for hero layouts and meta image)
        try {
            if (!empty($album['cover_image_id'])) {
                $stmtC = $pdo->prepare('SELECT * FROM images WHERE id = :id');
                $stmtC->execute([':id' => $album['cover_image_id']]);
                $cover = $stmtC->fetch();
                if ($cover) {
                    $variantsStmt = $pdo->prepare('SELECT * FROM image_variants WHERE image_id = :id ORDER BY variant ASC');
                    $variantsStmt->execute([':id' => $cover['id']]);
                    $cover['variants'] = $variantsStmt->fetchAll();
                    $album['cover'] = $cover;
                    $galleryMeta['cover'] = $this->heroCover($cover, $isProtectedAlbum && !$isAdmin);
                }
            }
        } catch (\Throwable) {
        }

        // Available templates for switcher (only if allow_template_switch is enabled)
        $availableTemplates = [];
        if (!empty($album['allow_template_switch'])) {
            try {
                $availableTemplates = $templateService->getGalleryTemplatesForSwitcher();
            } catch (\Throwable) {
                $availableTemplates = [];
            }
        }

        $templateCustomCss = '';
        $templateCustomJs = '';
        $templateCustomTwig = '';
        if (
            !empty($template['is_custom'])
            && !empty($template['custom_id'])
            && class_exists(\CustomTemplatesPro\Services\TemplateIntegrationService::class)
        ) {
            try {
                $integration = new \CustomTemplatesPro\Services\TemplateIntegrationService($this->db);
                $templateCustomCss = $integration->loadTemplateCSS((int) $template['id'], $this->basePath);
                $templateCustomJs = $integration->loadTemplateJS((int) $template['id'], $this->basePath);
                $metadata = $integration->getTemplateMetadata((int) $template['custom_id']);
                if ($metadata && !empty($metadata['twig_path'])) {
                    $resolved = $integration->resolveTwigTemplatePath((string) $metadata['twig_path'], 'galleries');
                    if ($resolved) {
                        $templateCustomTwig = $resolved;
                    }
                }
            } catch (\Throwable) {
                $templateCustomCss = '';
                $templateCustomJs = '';
                $templateCustomTwig = '';
            }
        }

        // Choose page template (classic, hero, magazine, custom)
        $settingsServiceForPage = new \App\Services\SettingsService($this->db);
        $pageTemplate = (string) ($album['album_page_template'] ?? '');
        if ($pageTemplate === '') {
            $pageTemplate = (string) ($settingsServiceForPage->get('gallery.page_template', 'classic') ?? 'classic');
        }
        $allowedPageTemplates = ['classic', 'hero', 'magazine'];
        try {
            $customTemplates = Hooks::applyFilter('available_album_page_templates', []);
            foreach ($customTemplates as $customTpl) {
                $value = $customTpl['value'] ?? null;
                if (is_string($value) && $value !== '') {
                    $allowedPageTemplates[] = $value;
                }
            }
        } catch (\Throwable) {
            // Ignore plugin errors; fallback to core templates.
        }
        $previewHome = '';
        if ($pagePreview !== '' && in_array($pagePreview, $allowedPageTemplates, true)) {
            $pageTemplate = $pagePreview;
            $home = QueryParam::text($params['home_template'] ?? '');
            $previewHome = in_array($home, HomeTemplates::BUILT_IN, true) ? $home : '';
            $response = $response->withHeader('Cache-Control', 'private, no-store')
                ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        if (!in_array($pageTemplate, $allowedPageTemplates, true)) {
            $pageTemplate = 'classic';
        }

        $customPageTemplate = null;
        $customPageTemplateId = null;
        if (str_starts_with($pageTemplate, 'custom_')) {
            $slug = substr($pageTemplate, 7);
            if ($slug !== '' && class_exists(\CustomTemplatesPro\Services\TemplateIntegrationService::class)) {
                try {
                    $integration = new \CustomTemplatesPro\Services\TemplateIntegrationService($this->db);
                    foreach ($integration->getAlbumPageTemplatesForCore() as $tpl) {
                        if (($tpl['value'] ?? '') === $pageTemplate && !empty($tpl['twig_path'])) {
                            $resolved = $integration->resolveTwigTemplatePath((string) $tpl['twig_path'], 'albums');
                            if ($resolved) {
                                // Uploaded pages draw the gallery themselves, so switching it is not possible.
                                if (!in_array($slug, self::SWITCHABLE_ALBUM_PAGES, true)) {
                                    $availableTemplates = [];
                                }
                                $customPageTemplate = $resolved;
                                $customPageTemplateId = (int) ($tpl['custom_id'] ?? 0);
                                break;
                            }
                        }
                    }
                } catch (\Throwable) {
                    $customPageTemplate = null;
                    $customPageTemplateId = null;
                }
            }
        }
        // If the selected template is magazine-split, force layout settings to magazine.
        if (($template['slug'] ?? '') === 'magazine-split') {
            $templateSettings['layout'] = 'magazine';
        }
        $twigTemplate = $customPageTemplate ? 'frontend/_album_page_custom_wrapper.twig' : match ($pageTemplate) {
            'hero' => 'frontend/gallery_hero.twig',
            'magazine' => 'frontend/gallery_magazine.twig',
            default => 'frontend/gallery.twig',
        };

        $layoutService = new \App\Services\AlbumLayoutService($this->db);
        if ($layoutPreview) {
            $editorState = $layoutService->state((int) $album['id'], array_map('intval', array_column($images, 'id')));
            $albumLayoutSpec = $editorState['draft'] ?? $editorState['published']
                ?? $layoutService->normalize(['blocks' => []], null);
        } else {
            $albumLayoutSpec = $layoutService->published((int) $album['id']);
        }
        if ($albumLayoutSpec !== null) {
            $twigTemplate = 'frontend/gallery.twig';
            $availableTemplates = [];
            $templateSettings['layout'] = 'album_blocks';
            $templateCustomCss = $templateCustomJs = $templateCustomTwig = null;
            $customPageTemplate = $customPageTemplateId = null;
        }

        $pageCustomCss = '';
        $pageCustomJs = '';
        if ($customPageTemplateId && class_exists(\CustomTemplatesPro\Services\TemplateIntegrationService::class)) {
            try {
                $integration = new \CustomTemplatesPro\Services\TemplateIntegrationService($this->db);
                $pageCustomCss = $integration->loadTemplateCSS(1000 + $customPageTemplateId, $this->basePath);
                $pageCustomJs = $integration->loadTemplateJS(1000 + $customPageTemplateId, $this->basePath);
            } catch (\Throwable) {
                $pageCustomCss = '';
                $pageCustomJs = '';
            }
        }

        // Get social sharing settings
        $settingsServiceForSocial = new \App\Services\SettingsService($this->db);
        $enabledSocials = $settingsServiceForSocial->get('social.enabled', []);
        if (!is_array($enabledSocials)) {
            $enabledSocials = ['behance', 'whatsapp', 'facebook', 'x', 'deviantart', 'instagram', 'pinterest', 'telegram', 'threads', 'bluesky'];
        }

        // Get social order
        $socialOrder = $settingsServiceForSocial->get('social.order', []);
        if (!is_array($socialOrder)) {
            $socialOrder = $enabledSocials;
        }

        // Use order for enabled socials
        $orderedSocials = [];
        foreach ($socialOrder as $social) {
            if (in_array($social, $enabledSocials)) {
                $orderedSocials[] = $social;
            }
        }
        // Add any enabled socials not in the order
        foreach ($enabledSocials as $social) {
            if (!in_array($social, $orderedSocials)) {
                $orderedSocials[] = $social;
            }
        }

        $availableSocials = $this->getAvailableSocials();

        // Use selected page template
        // SEO for album page: honour the per-album SEO overrides, falling back to
        // the album's own fields. These columns exist on `albums` but were never
        // read before (seo_title/seo_description/og_image_path/canonical_url/schema_type).
        $albumSeoTitle = trim((string) ($album['seo_title'] ?? ''));
        if ($albumSeoTitle === '') {
            $albumSeoTitle = (string) $album['title'];
        }
        $albumSeoDesc = trim((string) ($album['seo_description'] ?? ''));
        if ($albumSeoDesc === '') {
            $albumSeoDesc = (string) ($album['excerpt'] ?? '');
        }

        // OG image: an explicit JPG variant (never AVIF/WebP/blur — scrapers fail
        // on those). An admin-set og_image_path wins over the derived cover.
        $coverPath = $this->pickOgImagePath((array) ($album['cover']['variants'] ?? []));
        $ogImageOverride = trim((string) ($album['og_image_path'] ?? ''));
        $seoImage = $ogImageOverride !== '' ? $ogImageOverride : $coverPath;
        // Never use original_path (points to /storage/originals/ which is not web-accessible).

        $seoMeta = $this->buildSeo($request, $albumSeoTitle, $albumSeoDesc, $seoImage);

        // Honour a non-empty per-album canonical override.
        $albumCanonical = trim((string) ($album['canonical_url'] ?? ''));
        if ($albumCanonical !== '') {
            $seoMeta['canonical_url'] = $albumCanonical;
        }

        // og:type from the album's schema_type when set (e.g. ImageGallery).
        $albumSchemaType = trim((string) ($album['schema_type'] ?? ''));

        // Breadcrumbs: Home › Category › Album (root-relative; templates/JSON-LD
        // prepend the absolute base themselves).
        $albumBreadcrumbs = [['name' => trans('nav.home', [], 'Home'), 'url' => '/']];
        if (!empty($album['category_name']) && !empty($album['category_slug'])) {
            $albumBreadcrumbs[] = [
                'name' => (string) $album['category_name'],
                'url' => '/category/' . $album['category_slug'],
            ];
        }
        $albumBreadcrumbs[] = [
            'name' => (string) $album['title'],
            'url' => '/album/' . $album['slug'],
        ];

        // Compute album-specific robots directive from album fields (default both to true if null)
        // SECURITY: Force noindex for NSFW albums to prevent search engine indexing of adult content
        $isNsfwAlbum = !empty($album['is_nsfw']);
        $robotsIndex = $isNsfwAlbum ? 'noindex' : (($album['robots_index'] ?? 1) ? 'index' : 'noindex');
        $robotsFollow = $isNsfwAlbum ? 'nofollow' : (($album['robots_follow'] ?? 1) ? 'follow' : 'nofollow');
        $albumRobots = $robotsIndex . ',' . $robotsFollow;

        $homeMasonry = [
            'gap_h' => (int) ($settingsServiceForPage->get('home.masonry_gap_h', 0) ?? 0),
            'gap_v' => (int) ($settingsServiceForPage->get('home.masonry_gap_v', 0) ?? 0),
            'cols_desktop' => (int) ($settingsServiceForPage->get('home.masonry_col_desktop', 5) ?? 5),
            'cols_tablet' => (int) ($settingsServiceForPage->get('home.masonry_col_tablet', 3) ?? 3),
            'cols_mobile' => (int) ($settingsServiceForPage->get('home.masonry_col_mobile', 1) ?? 1),
            'layout_mode' => (string) ($settingsServiceForPage->get('home.masonry_layout_mode', 'fullwidth') ?? 'fullwidth'),
        ];

        // Cacheable data (excludes session-specific vars: csrf, is_admin, nsfw_consent)
        $cacheableData = [
            'album_layout_spec' => $albumLayoutSpec,
            'album' => $galleryMeta,
            'images' => $images,
            'template_name' => $template['name'] ?? '',
            'template_slug' => $template['slug'] ?? '',
            'template_settings' => $templateSettings,
            'available_templates' => $availableTemplates,
            'current_template_id' => $templateId,
            'album_ref' => $albumRef,
            'categories' => $navCategories,
            'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation(),
            'page_title' => $seoMeta['page_title'],
            'meta_description' => $seoMeta['meta_description'],
            'meta_image' => $seoMeta['meta_image'],
            // Portable source path used to rebuild the absolute OG URL on cache
            // hits without retaining the host that originally primed the cache.
            'seo_image_path' => $seoImage,
            'current_url' => $seoMeta['current_url'],
            'canonical_url' => $seoMeta['canonical_url'],
            'og_site_name' => $seoMeta['og_site_name'],
            'robots' => $pagePreview !== '' ? 'noindex,nofollow' : $albumRobots,
            'schema' => $seoMeta['schema'],
            'canonical_base' => $seoMeta['canonical_base'],
            'breadcrumbs' => $albumBreadcrumbs,
            'enabled_socials' => $orderedSocials,
            'available_socials' => $availableSocials,
            'current_album' => ['id' => (int) $album['id']],
            'allow_downloads' => !empty($album['allow_downloads']),
            'album_custom_fields' => $albumCustomFields,
            'home_masonry_settings' => $homeMasonry,
            'template_custom_css' => $templateCustomCss,
            'template_custom_js' => $templateCustomJs,
            'template_custom_twig' => $templateCustomTwig,
            'custom_page_template' => $customPageTemplate,
            'page_custom_template_active' => (bool) $customPageTemplate,
            'page_custom_css' => $pageCustomCss,
            'page_custom_js' => $pageCustomJs,
        ];

        // og:type from the album's schema.org type when configured; otherwise the
        // site-wide og_type Twig global (default "website") applies.
        if ($albumSchemaType !== '') {
            $cacheableData['og_type'] = $albumSchemaType;
        }

        // Save to cache for future public requests
        if ($canUseCache) {
            $cacheKey = PageCacheService::albumPageKey((int) $album['id'], $templateIdFromUrl);
            $this->getPageCacheService()->setWithTags($cacheKey, [
                'template_file' => $twigTemplate,
                'data' => $cacheableData,
            ], CacheTags::albumRelated((int) $album['id'], (int) $album['category_id']));
            // Write, then verify: a layout published while this page was being
            // built may have invalidated the key BEFORE this write, which would
            // bring the old layout back for the whole TTL. Re-read after the
            // write and drop the entry if it changed; a publish landing after
            // this read invalidates the entry itself.
            if ((new \App\Services\AlbumLayoutService($this->db))->published((int) $album['id']) !== $albumLayoutSpec) {
                $this->getPageCacheService()->invalidate($cacheKey);
            }
        }

        $rendered = $this->view->render($response, $twigTemplate, array_merge($cacheableData, $this->albumLayoutData($cacheableData), [
            'is_admin' => $isAdmin,
            'nsfw_consent' => $this->hasNsfwConsent(),
            'csrf' => $_SESSION['csrf'] ?? '',
            'layout_preview' => $layoutPreview,
            'preview_home' => $previewHome,
        ]));

        // A password/NSFW album is only ever rendered for a visitor whose SESSION
        // currently grants access. The generic HTML policy (`private, max-age=N`)
        // let the browser keep serving this unlocked page from its own cache for
        // up to N seconds after the password was changed/removed or the consent
        // expired — the server-side revocation (PW1) never got asked. Force
        // revalidation; CacheMiddleware honours an existing private/no-cache.
        if (!empty($album['password_hash']) || !empty($album['is_nsfw'])) {
            $rendered = $rendered->withHeader('Cache-Control', 'private, no-store, must-revalidate');
        }

        return $rendered;
    }

    public function unlockAlbum(Request $request, Response $response, array $args): Response
    {
        $slug = (string) ($args['slug'] ?? '');
        if (!$this->validateCsrf($request)) {
            return $response
                ->withHeader('Location', $this->redirect('/album/' . $slug . '?error=1'))
                ->withStatus(302);
        }

        $pdo = $this->db->pdo();
        // PW3: only unpublished-safe albums. Granting album_access for an
        // unpublished album is inert today (every view/media path independently
        // requires is_published = 1) but it is a latent gap and a minor timing
        // oracle (only password-protected slugs run the slow Argon2id verify).
        $stmt = $pdo->prepare('SELECT id, password_hash, is_nsfw FROM albums WHERE slug = :slug AND is_published = 1');
        $stmt->execute([':slug' => $slug]);
        $album = $stmt->fetch();
        if (!$album || empty($album['password_hash'])) {
            return $response->withHeader('Location', $this->redirect('/album/' . $slug))->withStatus(302);
        }
        $data = (array) ($request->getParsedBody() ?? []);
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';

        // Verify password FIRST to avoid information disclosure about NSFW status
        if ($password !== '' && password_verify($password, (string) $album['password_hash'])) {
            // Password is correct - now check NSFW confirmation if needed
            $isNsfw = !empty($album['is_nsfw']);
            $nsfwConfirmed = !empty($data['nsfw_confirmed']);

            if ($isNsfw && !$nsfwConfirmed) {
                // NSFW confirmation required but not provided (only after valid password)
                return $response->withHeader('Location', $this->redirect('/album/' . $slug . '?error=nsfw'))->withStatus(302);
            }

            // SECURITY: Regenerate session ID to prevent session fixation
            session_regenerate_id(true);

            $this->grantAlbumPasswordAccess((int) $album['id'], (string) $album['password_hash']);

            // Store NSFW confirmation in session + cookie for server-side validation
            if ($isNsfw) {
                $this->grantNsfwConsent((int) $album['id']);
            }

            $sessionId = trim((string) ($data['analytics_session_id'] ?? ''));
            if ($sessionId !== '') {
                $isValidSessionId = preg_match('/^sess_\d{10,20}_[a-z0-9]+$/', $sessionId) === 1;
                if (!$isValidSessionId || strlen($sessionId) > 128) {
                    $sessionId = '';
                }
            }
            if ($sessionId !== '') {
                $analytics = new AnalyticsService($pdo);
                $analytics->trackEvent([
                    'session_id' => $sessionId,
                    'event_type' => 'album_password_unlock',
                    'event_category' => 'album',
                    'event_action' => 'password_unlock',
                    'event_label' => $slug,
                    'page_url' => '/album/' . $slug,
                    'album_id' => (int) $album['id'],
                ]);
            }

            return $response->withHeader('Location', $this->redirect('/album/' . $slug))->withStatus(302);
        }
        return $response->withHeader('Location', $this->redirect('/album/' . $slug . '?error=1'))->withStatus(302);
    }

    /**
     * Confirm NSFW age verification for a (published, non-password) NSFW album.
     * Age verification is treated as a SITE-WIDE assertion: a successful
     * confirmation grants consent for every NSFW album via grantNsfwConsent()
     * (session flag + 30-day signed cookie), matching confirmNsfwGlobal().
     */
    public function confirmNsfw(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'] ?? '';
        $pdo = $this->db->pdo();

        // Validate CSRF token
        if (!$this->validateCsrf($request)) {
            return $response->withHeader('Location', $this->redirect('/album/' . $slug))->withStatus(302);
        }

        // Get album — must be a published NSFW album. Requiring is_nsfw here (M2)
        // stops a POST against a normal album's slug from granting site-wide NSFW
        // consent through this endpoint.
        $stmt = $pdo->prepare('SELECT id, is_nsfw, password_hash FROM albums WHERE slug = :slug AND is_published = 1 AND is_nsfw = 1');
        $stmt->execute([':slug' => $slug]);
        $album = $stmt->fetch();

        if (!$album) {
            return $response->withHeader('Location', $this->redirect('/galleries'))->withStatus(302);
        }

        // Only allow NSFW confirmation for albums without password
        // (password-protected albums handle NSFW through unlock flow)
        if (!empty($album['password_hash'])) {
            return $response->withHeader('Location', $this->redirect('/album/' . $slug))->withStatus(302);
        }

        // Check if NSFW confirmation checkbox was checked
        $data = (array) $request->getParsedBody();
        $nsfwConfirmed = !empty($data['nsfw_confirmed']);

        if (!$nsfwConfirmed) {
            // Redirect back to album (will show gate again)
            return $response->withHeader('Location', $this->redirect('/album/' . $slug))->withStatus(302);
        }

        // Regenerate session ID to prevent session fixation attacks
        session_regenerate_id(true);

        // Store NSFW confirmation (site-wide age assertion — see grantNsfwConsent)
        $this->grantNsfwConsent((int) $album['id']);

        return $response->withHeader('Location', $this->redirect('/album/' . $slug))->withStatus(302);
    }

    /**
     * Confirm global NSFW age verification (no album context).
     */
    public function confirmNsfwGlobal(Request $request, Response $response): Response
    {
        if (!$this->validateCsrf($request)) {
            return $response->withStatus(403);
        }

        $data = (array) $request->getParsedBody();
        $nsfwConfirmed = !empty($data['nsfw_confirmed']);
        if (!$nsfwConfirmed) {
            return $response->withStatus(400);
        }

        session_regenerate_id(true);
        $this->grantNsfwConsent();

        return $response->withStatus(204);
    }

    public function albumTemplate(Request $request, Response $response, array $args): Response
    {
        try {
            // Ensure session is started for album access checks
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }

            $slug = $args['slug'] ?? '';
            $params = $request->getQueryParams();
            $templateId = isset($params['template']) ? QueryParam::int($params['template']) : null;
            $templateService = new \App\Services\TemplateService($this->db);

            if (!$templateId || !$slug) {
                $response->getBody()->write('Template or album parameter missing');
                return $response->withStatus(400);
            }

            $pdo = $this->db->pdo();

            // Resolve album (published only)
            $stmt = $pdo->prepare('SELECT a.*, a.template_id, c.name as category_name, c.slug as category_slug, t.settings as template_settings, t.name as template_name FROM albums a JOIN categories c ON c.id = a.category_id LEFT JOIN templates t ON t.id = a.template_id WHERE a.slug = :slug AND a.is_published = 1');
            $stmt->execute([':slug' => $slug]);

            $album = $stmt->fetch();
            if (!$album) {
                $response->getBody()->write('Album not found');
                return $response->withStatus(404);
            }

            // Check if user is admin (admins bypass password protection)
            $isAdmin = $this->isAdmin();

            if (!empty($album['password_hash']) && !$isAdmin) {
                $allowed = $this->hasAlbumPasswordAccess((int) $album['id'], (string) $album['password_hash']);
                if (!$allowed) {
                    $response->getBody()->write('Album locked');
                    return $response->withStatus(403);
                }
            }

            // NSFW server-side enforcement: block API access for unconfirmed NSFW albums
            $isNsfw = !empty($album['is_nsfw']);
            if ($isNsfw && !$isAdmin) {
                $nsfwConfirmed = $this->hasNsfwAlbumConsent((int) $album['id']);
                if (!$nsfwConfirmed) {
                    $response->getBody()->write('Age verification required');
                    return $response->withStatus(403);
                }
            }

            // Load template (core or custom)
            $template = $templateService->getGalleryTemplateById($templateId);
            if (!$template) {
                $response->getBody()->write('Template not found');
                return $response->withStatus(404);
            }

            $rawSettings = $template['settings'] ?? [];
            if (is_array($rawSettings)) {
                $templateSettings = $rawSettings;
            } else {
                $templateSettings = json_decode((string) $rawSettings, true) ?: [];
            }
            if (($template['slug'] ?? '') === 'magazine-split') {
                $templateSettings['layout'] = 'magazine';
            }
            $templateSettings['template_slug'] = $template['slug'] ?? '';
            if (!empty($template['is_custom'])) {
                $layout = $templateSettings['layout'] ?? '';
                if ($layout !== 'masonry') {
                    $templateSettings['layout'] = 'custom';
                }
            }
            $templateSettings = $this->normalizeTemplateSettings($templateSettings);

            $equipment = ['cameras' => [], 'lenses' => [], 'film' => [], 'developers' => [], 'labs' => [], 'locations' => []];
            try {
                if (!empty($album['custom_cameras'])) {
                    $equipment['cameras'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_cameras'])));
                } else {
                    $cameraStmt = $pdo->prepare('SELECT c.make, c.model FROM cameras c JOIN album_camera ac ON c.id = ac.camera_id WHERE ac.album_id = :a');
                    $cameraStmt->execute([':a' => $album['id']]);
                    $cameras = $cameraStmt->fetchAll();
                    $equipment['cameras'] = array_map(fn ($c) => trim(($c['make'] ?? '') . ' ' . ($c['model'] ?? '')), $cameras);
                }

                if (!empty($album['custom_lenses'])) {
                    $equipment['lenses'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_lenses'])));
                } else {
                    $lensStmt = $pdo->prepare('SELECT l.brand, l.model FROM lenses l JOIN album_lens al ON l.id = al.lens_id WHERE al.album_id = :a');
                    $lensStmt->execute([':a' => $album['id']]);
                    $lenses = $lensStmt->fetchAll();
                    $equipment['lenses'] = array_map(fn ($l) => trim(($l['brand'] ?? '') . ' ' . ($l['model'] ?? '')), $lenses);
                }

                if (!empty($album['custom_films'])) {
                    $equipment['film'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_films'])));
                } else {
                    $filmStmt = $pdo->prepare('SELECT f.brand, f.name FROM films f JOIN album_film af ON f.id = af.film_id WHERE af.album_id = :a');
                    $filmStmt->execute([':a' => $album['id']]);
                    $films = $filmStmt->fetchAll();
                    $equipment['film'] = array_map(fn ($f) => trim(($f['brand'] ?? '') . ' ' . ($f['name'] ?? '')), $films);
                }

                if (!empty($album['custom_developers'])) {
                    $equipment['developers'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_developers'])));
                } else {
                    $devStmt = $pdo->prepare('SELECT d.name FROM developers d JOIN album_developer ad ON d.id = ad.developer_id WHERE ad.album_id = :a');
                    $devStmt->execute([':a' => $album['id']]);
                    $developers = $devStmt->fetchAll();
                    $equipment['developers'] = array_map(fn ($d) => $d['name'], $developers);
                }

                if (!empty($album['custom_labs'])) {
                    $equipment['labs'] = array_filter(array_map(trim(...), explode("\n", (string) $album['custom_labs'])));
                } else {
                    $labStmt = $pdo->prepare('SELECT l.name FROM labs l JOIN album_lab al ON l.id = al.lab_id WHERE al.album_id = :a');
                    $labStmt->execute([':a' => $album['id']]);
                    $labs = $labStmt->fetchAll();
                    $equipment['labs'] = array_map(fn ($l) => $l['name'], $labs);
                }

                $locStmt = $pdo->prepare('SELECT l.name FROM locations l JOIN album_location al ON l.id = al.location_id WHERE al.album_id = :a ORDER BY l.name');
                $locStmt->execute([':a' => $album['id']]);
                $locations = $locStmt->fetchAll();
                $equipment['locations'] = array_map(fn ($l) => $l['name'], $locations);
            } catch (\Throwable) {
                // Optional tables may be missing in early setups.
            }

            // Images with per-photo metadata
            $imgStmt = $pdo->prepare('SELECT * FROM images WHERE album_id = :id ORDER BY sort_order ASC, id ASC');
            $imgStmt->execute([':id' => $album['id']]);
            $imagesRows = $imgStmt->fetchAll() ?: [];

            // Enrich images with metadata from related tables
            \App\Services\ImagesService::enrichWithMetadata($pdo, $imagesRows, 'frontend');

            try {
                $customFieldService = new \App\Services\CustomFieldService($pdo);
                $imagesRows = $customFieldService->enrichImagesWithCustomFields($imagesRows, (int) $album['id']);
            } catch (\Throwable) {
                // Custom fields tables may not exist yet
            }

            // Determine if album is protected (password or NSFW)
            $isProtectedAlbum = !empty($album['password_hash']) || $isNsfw;

            // Build gallery items for the template
            $images = [];
            $variantsByImage = [];
            if ($imagesRows !== []) {
                $imageIds = array_column($imagesRows, 'id');
                $placeholders = implode(',', array_fill(0, count($imageIds), '?'));
                $variantsStmt = $pdo->prepare("
                    SELECT image_id, variant, format, path, width, height
                    FROM image_variants
                    WHERE image_id IN ($placeholders) AND path NOT LIKE '/storage/%'
                    ORDER BY image_id, variant ASC
                ");
                $variantsStmt->execute($imageIds);
                foreach ($variantsStmt->fetchAll() as $variant) {
                    $imageId = (int) $variant['image_id'];
                    if (!isset($variantsByImage[$imageId])) {
                        $variantsByImage[$imageId] = [];
                    }
                    $variantsByImage[$imageId][] = $variant;
                }
            }

            $variantOrder = ['lg' => 1, 'md' => 2, 'sm' => 3];
            foreach ($imagesRows as $img) {
                // Initialize with empty string - will be replaced by variant path if available
                // Never use original_path (points to /storage/originals/ which is not web-accessible)
                $bestUrl = '';
                $lightboxUrl = '';
                $sources = ['avif' => [], 'jxl' => [], 'webp' => [], 'jpg' => []];

                try {
                    $variants = $variantsByImage[(int) $img['id']] ?? [];
                    $bestVariant = null;
                    foreach ($variants as $variant) {
                        $rank = $variantOrder[strtolower((string) ($variant['variant'] ?? ''))] ?? 9;
                        if ($bestVariant === null || $rank < $bestVariant['rank']) {
                            $bestVariant = ['rank' => $rank, 'variant' => $variant];
                        }
                    }
                    if ($bestVariant && !empty($bestVariant['variant']['path'])) {
                        // For protected albums, use protected media URL
                        if ($isProtectedAlbum && !$isAdmin) {
                            $bestUrl = '/media/protected/' . $img['id'] . '/' . $bestVariant['variant']['variant'] . '.' . $bestVariant['variant']['format'];
                        } else {
                            $bestUrl = $bestVariant['variant']['path'];
                        }
                    }

                    $chosen = $this->selectBestLightboxVariant($variants);
                    if ($chosen !== null) {
                        if ($isProtectedAlbum && !$isAdmin) {
                            $lightboxUrl = '/media/protected/' . $img['id'] . '/' . $chosen['variant'] . '.' . $chosen['format'];
                        } else {
                            $lightboxUrl = $chosen['path'];
                        }
                    } else {
                        $lightboxUrl = $bestUrl;
                        // Always protect /storage/ paths for protected albums, regardless of allow_downloads
                        if ($isProtectedAlbum && !$isAdmin && (empty($bestUrl) || str_starts_with((string) $bestUrl, '/storage/'))) {
                            $lightboxUrl = '/media/protected/' . $img['id'] . '/original';
                        }
                    }

                    foreach ($variants as $variant) {
                        $fmt = $variant['format'] ?? null;
                        if (!isset($sources[$fmt])) {
                            continue;
                        }
                        // P3: keep placeholder variants out of the srcset.
                        $vType = strtolower((string) ($variant['variant'] ?? ''));
                        if ($vType === 'blur' || $vType === 'lqip') {
                            continue;
                        }
                        $srcPath = $variant['path'] ?? '';
                        if ($srcPath === '') {
                            continue;
                        }
                        if ($isProtectedAlbum && !$isAdmin) {
                            $srcPath = '/media/protected/' . $img['id'] . '/' . $variant['variant'] . '.' . $variant['format'];
                        }
                        $sources[$fmt][] = $srcPath . ' ' . (int) ($variant['width'] ?? 0) . 'w';
                    }
                } catch (\Throwable $e) {
                    Logger::warning('PageController: Error fetching image variants', ['image_id' => $img['id'] ?? null, 'error' => $e->getMessage()], 'frontend');
                }

                // Security: never expose /storage/ paths (not web-accessible)
                if (str_starts_with((string) $bestUrl, '/storage/')) {
                    $bestUrl = '';
                }
                if (str_starts_with((string) $lightboxUrl, '/storage/')) {
                    $lightboxUrl = $bestUrl;
                }

                $cameraDisp = $img['camera_name'] ?? ($img['custom_camera'] ?? null);
                $lensDisp = $img['lens_name'] ?? ($img['custom_lens'] ?? null);
                $filmDisp = $img['film_name'] ?? ($img['custom_film'] ?? null);
                $developerDisp = $img['developer_name'] ?? null;
                $labDisp = $img['lab_name'] ?? null;
                $locationDisp = $img['location_name'] ?? null;

                if (empty($cameraDisp) && !empty($equipment['cameras'])) {
                    $cameraDisp = $equipment['cameras'][0] ?? null;
                }
                if (empty($lensDisp) && !empty($equipment['lenses'])) {
                    $lensDisp = $equipment['lenses'][0] ?? null;
                }
                if (empty($filmDisp) && !empty($equipment['film'])) {
                    $filmDisp = $equipment['film'][0] ?? null;
                }
                if (empty($developerDisp) && !empty($equipment['developers'])) {
                    $developerDisp = $equipment['developers'][0] ?? null;
                }
                if (empty($labDisp) && !empty($equipment['labs'])) {
                    $labDisp = $equipment['labs'][0] ?? null;
                }
                if (empty($locationDisp) && !empty($equipment['locations'])) {
                    $locationDisp = $equipment['locations'][0] ?? null;
                }

                $images[] = [
                    'id' => (int) $img['id'],
                    'url' => $bestUrl,
                    'lightbox_url' => $lightboxUrl, // P10: fallback_src below uses $bestUrl
                    'alt' => $img['alt_text'] ?: $album['title'],
                    'alt_text' => $img['alt_text'] ?? '',
                    'width' => (int) ($img['width'] ?? 1200),
                    'height' => (int) ($img['height'] ?? 800),
                    'caption' => $img['caption'] ?? '',
                    'original_path' => $img['original_path'] ?? '',
                    'custom_camera' => $img['custom_camera'] ?? '',
                    'camera_name' => $cameraDisp ?? '',
                    'custom_lens' => $img['custom_lens'] ?? '',
                    'lens_name' => $lensDisp ?? '',
                    'custom_film' => $img['custom_film'] ?? '',
                    'film_name' => $filmDisp ?? '',
                    'film_display' => $img['film_display'] ?? ($img['film_name'] ?? ''),
                    'developer_name' => $developerDisp ?? '',
                    'lab_name' => $labDisp ?? '',
                    'location_name' => $locationDisp ?? '',
                    'iso' => isset($img['iso']) ? (int) $img['iso'] : null,
                    'shutter_speed' => $this->formatShutterSpeed($img['shutter_speed'] ?? null),
                    'aperture' => isset($img['aperture']) && is_numeric($img['aperture']) ? (float) $img['aperture'] : null,
                    'process' => $img['process'] ?? null,
                    'custom_fields' => $img['custom_fields'] ?? [],
                    // Extended EXIF fields
                    'focal_length' => $img['focal_length'] ?? null,
                    'exif_make' => $img['exif_make'] ?? null,
                    'exif_model' => $img['exif_model'] ?? null,
                    'exif_lens_model' => $img['exif_lens_model'] ?? null,
                    // GPS privacy: full precision only when seo.expose_gps is on.
                    'gps_lat' => $this->maskGpsCoord($img['gps_lat'] ?? null),
                    'gps_lng' => $this->maskGpsCoord($img['gps_lng'] ?? null),
                    'date_original' => $img['date_original'] ?? null,
                    'artist' => $img['artist'] ?? null,
                    'copyright' => $img['copyright'] ?? null,
                    'sources' => $sources,
                    'fallback_src' => $bestUrl ?: $lightboxUrl,
                    'variants' => []
                ];
            }

            $templateAssets = ['css' => [], 'js' => []];
            $templateCustomTwig = '';
            if (
                !empty($template['is_custom'])
                && !empty($template['custom_id'])
                && class_exists(\CustomTemplatesPro\Services\TemplateIntegrationService::class)
            ) {
                try {
                    $integration = new \CustomTemplatesPro\Services\TemplateIntegrationService($this->db);
                    $metadata = $integration->getTemplateMetadata((int) $template['custom_id']);
                    if ($metadata) {
                        foreach ($metadata['css_paths'] ?? [] as $path) {
                            $templateAssets['css'][] = rtrim($this->basePath, '/') . '/plugins/custom-templates-pro/' . ltrim((string) $path, '/');
                        }
                        foreach ($metadata['js_paths'] ?? [] as $path) {
                            $templateAssets['js'][] = rtrim($this->basePath, '/') . '/plugins/custom-templates-pro/' . ltrim((string) $path, '/');
                        }
                        if (!empty($metadata['twig_path'])) {
                            $resolved = $integration->resolveTwigTemplatePath((string) $metadata['twig_path'], 'galleries');
                            if ($resolved) {
                                $templateCustomTwig = $resolved;
                            }
                        }
                    }
                } catch (\Throwable) {
                    $templateAssets = ['css' => [], 'js' => []];
                    $templateCustomTwig = '';
                }
            }

            // Render only the gallery part (not the full page)
            $partial = 'frontend/_gallery_content.twig';
            if ($templateCustomTwig) {
                $partial = 'frontend/_gallery_custom_content.twig';
            } elseif (($template['slug'] ?? '') === 'magazine-split') {
                $partial = 'frontend/_gallery_magazine_content.twig';
            }
            return $this->view->render($response, $partial, [
                'images' => $images,
                'template_settings' => $templateSettings,
                'template_custom_twig' => $templateCustomTwig,
                'template_assets' => $templateAssets,
                'album' => [
                    'title' => $album['title'] ?? '',
                    'excerpt' => $album['excerpt'] ?? '',
                    'allow_downloads' => !empty($album['allow_downloads'])
                ],
                'base_path' => $this->basePath
            ]);

        } catch (\Throwable $e) {
            Logger::critical('PageController::albumTemplate error', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ], 'frontend');

            $response->getBody()->write('Internal server error');
            return $response->withStatus(500);
        }
    }

    private static function pageQuery(int $page): string
    {
        return $page > 1 ? '?page=' . $page : '';
    }

    /**
     * Page state of a category/tag listing. URLs are root-relative, without the
     * base path, like every other address handed to the templates.
     *
     * @return array{page:int,per_page:int,total:int,pages:int,has_prev:bool,has_next:bool,prev_url:string,next_url:string}
     */
    private function taxonomyPagination(string $path, int $page, int $total): array
    {
        $pages = max(1, (int) ceil($total / self::TAXONOMY_PAGE_SIZE));

        return [
            'page' => $page,
            'per_page' => self::TAXONOMY_PAGE_SIZE,
            'total' => $total,
            'pages' => $pages,
            'has_prev' => $page > 1,
            'has_next' => $page < $pages,
            'prev_url' => $page > 1 ? $path . self::pageQuery($page - 1) : '',
            'next_url' => $page < $pages ? $path . self::pageQuery($page + 1) : '',
        ];
    }

    public function category(Request $request, Response $response, array $args): Response
    {
        $slug = QueryParam::text($args['slug'] ?? '');
        $page = QueryParam::page($request->getQueryParams()['page'] ?? 1);
        $pdo = $this->db->pdo();
        $isAdmin = $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();

        // Get category first to validate
        $stmt = $pdo->prepare('SELECT * FROM categories WHERE slug = :slug');
        $stmt->execute([':slug' => $slug]);
        $category = $stmt->fetch();

        if (!$category) {
            return $this->view->render($response->withStatus(404), 'frontend/404.twig', [
                'page_title' => '404 — Category not found',
                'meta_description' => 'Category not found'
            ]);
        }

        // Cache is only used for public view (no admin, no NSFW consent, and no
        // unlocked-album session — see N1 in GalleriesController::index).
        $canUseCache = !$isAdmin && !$nsfwConsent && empty($_SESSION['album_access']);
        $cacheKey = 'category_' . $slug . ($page > 1 ? '_p' . $page : '');

        // Try cache first for public view
        if ($canUseCache) {
            $cacheService = $this->getPageCacheService();
            $cached = $cacheService->get($cacheKey);

            if ($cached !== null && isset($cached['data']) && is_array($cached['data'])) {
                // Fresh cache hit - render with cached data + session-specific vars
                return $this->view->render($response, 'frontend/category.twig', array_merge(
                    $cached['data'],
                    $this->taxonomyRequestSeo($request, (array) $category, 'category', $page),
                    [
                    'nsfw_consent' => $nsfwConsent,
                    'is_admin' => $isAdmin,
                    'csrf' => $_SESSION['csrf'] ?? ''
                    ]
                ));
            }

            // Stale-while-revalidate: serve the stale copy only while another
            // request holds the regeneration lock; otherwise rebuild below.
            $staleCached = $cacheService->get($cacheKey, allowStale: true);
            if ($staleCached !== null && isset($staleCached['data']) && is_array($staleCached['data'])
                && !$this->claimPageRegeneration($cacheKey)) {
                $response = $response->withHeader('Cache-Control', 'no-store');
                return $this->view->render($response, 'frontend/category.twig', array_merge(
                    $staleCached['data'],
                    $this->taxonomyRequestSeo($request, (array) $category, 'category', $page),
                    [
                    'nsfw_consent' => $nsfwConsent,
                    'is_admin' => $isAdmin,
                    'csrf' => $_SESSION['csrf'] ?? ''
                    ]
                ));
            }
        }

        // Generate fresh data
        // Get albums in category (supports both legacy category_id and junction table)
        $from = '
            FROM albums a
            JOIN categories c ON c.slug = :slug
            WHERE a.is_published = 1
              AND (
                a.category_id = c.id
                OR EXISTS (
                  SELECT 1
                  FROM album_category ac
                  WHERE ac.album_id = a.id AND ac.category_id = c.id
                )
              )';
        $stmt = $pdo->prepare('SELECT COUNT(*)' . $from);
        $stmt->execute([':slug' => $slug]);
        $pagination = $this->taxonomyPagination('/category/' . $category['slug'], $page, (int) $stmt->fetchColumn());
        if ($page > $pagination['pages']) {
            return $this->view->render($response->withStatus(404), 'frontend/404.twig', [
                'page_title' => '404 — Page not found',
                'meta_description' => 'Page not found'
            ]);
        }

        $stmt = $pdo->prepare('SELECT a.*, c.name as category_name, c.slug as category_slug' . $from . '
            ORDER BY a.published_at DESC, a.id DESC
            LIMIT ' . $pagination['per_page'] . ' OFFSET ' . ($page - 1) * $pagination['per_page']);
        $stmt->execute([':slug' => $slug]);
        $albums = $stmt->fetchAll();

        $albums = $this->filterAlbumsByAccess($albums, $isAdmin, $nsfwConsent);

        // "Other categories" list: only categories that actually have albums
        // (mirror the home page's albums_count > 0 filter) so empty/placeholder
        // categories don't show up. Count NSFW albums only for admins or viewers
        // with global NSFW consent.
        $includeNsfw = $isAdmin || $nsfwConsent;
        $categories = [];
        foreach ($this->getNavigationService()->getParentCategoriesForNavigation($includeNsfw) as $parent) {
            if (($parent['albums_count'] ?? 0) > 0) {
                $categories[] = $parent;
            }
            foreach (($parent['children'] ?? []) as $child) {
                if (($child['albums_count'] ?? 0) > 0) {
                    $categories[] = $child;
                }
            }
        }

        // Translatable description (was hardcoded English); {name} is interpolated.
        $categoryDesc = trans(
            'seo.category_description',
            ['name' => (string) $category['name']],
            'Photography albums in category: ' . $category['name']
        );
        $seo = $this->buildSeo($request, (string) $category['name'], $categoryDesc);
        $seo['canonical_url'] .= self::pageQuery($page);

        $categoryBreadcrumbs = [
            ['name' => trans('nav.home', [], 'Home'), 'url' => '/'],
            ['name' => (string) $category['name'], 'url' => '/category/' . $category['slug']],
        ];

        $data = [
            'category' => $category,
            'albums' => $albums,
            'pagination' => $pagination,
            'categories' => $categories,
            // Match the $categories list above: admins / consented users get the
            // NSFW-inclusive hierarchy, anonymous visitors the filtered one.
            'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation($includeNsfw),
            'page_title' => $seo['page_title'],
            'meta_description' => $seo['meta_description'],
            'meta_image' => $seo['meta_image'],
            'current_url' => $seo['current_url'],
            'canonical_url' => $seo['canonical_url'],
            'canonical_base' => $seo['canonical_base'],
            'og_site_name' => $seo['og_site_name'],
            'robots' => $seo['robots'],
            'schema' => $seo['schema'],
            'breadcrumbs' => $categoryBreadcrumbs,
            'nsfw_consent' => $nsfwConsent,
            'is_admin' => $isAdmin
        ];

        // Save to cache if eligible
        if ($canUseCache) {
            $cacheService->setWithTags($cacheKey, [
                'template_file' => 'frontend/category.twig',
                'data' => $data,
            ], CacheTags::categoryRelated((int) $category['id']));
        }

        return $this->view->render($response, 'frontend/category.twig', $data);
    }

    public function tag(Request $request, Response $response, array $args): Response
    {
        $slug = QueryParam::text($args['slug'] ?? '');
        $page = QueryParam::page($request->getQueryParams()['page'] ?? 1);
        $pdo = $this->db->pdo();
        $isAdmin = $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();

        // Get tag first to validate
        $stmt = $pdo->prepare('SELECT * FROM tags WHERE slug = :slug');
        $stmt->execute([':slug' => $slug]);
        $tag = $stmt->fetch();

        if (!$tag) {
            return $this->view->render($response->withStatus(404), 'frontend/404.twig', [
                'page_title' => '404 — Tag not found',
                'meta_description' => 'Tag not found'
            ]);
        }

        // Cache is only used for public view (no admin, no NSFW consent, and no
        // unlocked-album session — see N1 in GalleriesController::index).
        $canUseCache = !$isAdmin && !$nsfwConsent && empty($_SESSION['album_access']);
        $cacheKey = 'tag_' . $slug . ($page > 1 ? '_p' . $page : '');

        // Try cache first for public view
        if ($canUseCache) {
            $cacheService = $this->getPageCacheService();
            $cached = $cacheService->get($cacheKey);

            if ($cached !== null && isset($cached['data']) && is_array($cached['data'])) {
                // Fresh cache hit - render with cached data + session-specific vars
                return $this->view->render($response, 'frontend/tag.twig', array_merge(
                    $cached['data'],
                    $this->taxonomyRequestSeo($request, (array) $tag, 'tag', $page),
                    [
                    'nsfw_consent' => $nsfwConsent,
                    'is_admin' => $isAdmin,
                    'csrf' => $_SESSION['csrf'] ?? ''
                    ]
                ));
            }

            // Stale-while-revalidate: serve the stale copy only while another
            // request holds the regeneration lock; otherwise rebuild below.
            $staleCached = $cacheService->get($cacheKey, allowStale: true);
            if ($staleCached !== null && isset($staleCached['data']) && is_array($staleCached['data'])
                && !$this->claimPageRegeneration($cacheKey)) {
                $response = $response->withHeader('Cache-Control', 'no-store');
                return $this->view->render($response, 'frontend/tag.twig', array_merge(
                    $staleCached['data'],
                    $this->taxonomyRequestSeo($request, (array) $tag, 'tag', $page),
                    [
                    'nsfw_consent' => $nsfwConsent,
                    'is_admin' => $isAdmin,
                    'csrf' => $_SESSION['csrf'] ?? ''
                    ]
                ));
            }
        }

        // Generate fresh data
        $stmt = $pdo->prepare('
            SELECT COUNT(*)
            FROM albums a
            JOIN album_tag at ON at.album_id = a.id
            WHERE at.tag_id = :tag_id AND a.is_published = 1
        ');
        $stmt->execute([':tag_id' => (int) $tag['id']]);
        $pagination = $this->taxonomyPagination('/tag/' . $tag['slug'], $page, (int) $stmt->fetchColumn());
        if ($page > $pagination['pages']) {
            return $this->view->render($response->withStatus(404), 'frontend/404.twig', [
                'page_title' => '404 — Page not found',
                'meta_description' => 'Page not found'
            ]);
        }

        // Get albums with this tag (supports both legacy category_id and junction table)
        $stmt = $pdo->prepare('
            SELECT a.*,
                   COALESCE(c1.name, c2.name) as category_name,
                   COALESCE(c1.slug, c2.slug) as category_slug
            FROM albums a
            JOIN album_tag at ON at.album_id = a.id
            JOIN tags t ON t.id = at.tag_id
            LEFT JOIN categories c1 ON c1.id = a.category_id
            LEFT JOIN categories c2 ON c2.id = (
                SELECT ac.category_id
                FROM album_category ac
                WHERE ac.album_id = a.id
                -- Seleziona una singola categoria per album (la prima per ID) per garantire
                -- risultati deterministici e prevenire righe duplicate quando un album
                -- ha categorie multiple nella junction table.
                ORDER BY ac.category_id ASC
                LIMIT 1
            )
            WHERE t.slug = :slug AND a.is_published = 1
            ORDER BY a.published_at DESC, a.id DESC
            LIMIT ' . $pagination['per_page'] . ' OFFSET ' . ($page - 1) * $pagination['per_page']);
        $stmt->execute([':slug' => $slug]);
        $albums = $stmt->fetchAll();

        $albums = $this->filterAlbumsByAccess($albums, $isAdmin, $nsfwConsent);

        // Get popular tags for navigation
        $stmt = $pdo->prepare('
            SELECT t.*, COUNT(at.album_id) as albums_count
            FROM tags t
            JOIN album_tag at ON at.tag_id = t.id
            JOIN albums a ON a.id = at.album_id AND a.is_published = 1
            GROUP BY t.id
            ORDER BY albums_count DESC, t.name ASC
            LIMIT 30
        ');
        $stmt->execute();
        $tags = $stmt->fetchAll();

        // Categories for header menu
        $navCategories = $this->getNavigationService()->getNavigationCategories();

        // Translatable description (was hardcoded English); {name} is interpolated.
        $tagDesc = trans(
            'seo.tag_description',
            ['name' => (string) $tag['name']],
            'Photography albums tagged with: ' . $tag['name']
        );
        $seo = $this->buildSeo($request, '#' . $tag['name'], $tagDesc);
        $seo['canonical_url'] .= self::pageQuery($page);

        $tagBreadcrumbs = [
            ['name' => trans('nav.home', [], 'Home'), 'url' => '/'],
            ['name' => '#' . $tag['name'], 'url' => '/tag/' . $tag['slug']],
        ];

        $data = [
            'tag' => $tag,
            'albums' => $albums,
            'pagination' => $pagination,
            'tags' => $tags,
            'categories' => $navCategories,
            'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation(),
            'page_title' => $seo['page_title'],
            'meta_description' => $seo['meta_description'],
            'meta_image' => $seo['meta_image'],
            'current_url' => $seo['current_url'],
            'canonical_url' => $seo['canonical_url'],
            'canonical_base' => $seo['canonical_base'],
            'og_site_name' => $seo['og_site_name'],
            'robots' => $seo['robots'],
            'schema' => $seo['schema'],
            'breadcrumbs' => $tagBreadcrumbs,
            'nsfw_consent' => $nsfwConsent,
            'is_admin' => $isAdmin
        ];

        // Save to cache if eligible
        if ($canUseCache) {
            $cacheService->setWithTags($cacheKey, [
                'template_file' => 'frontend/tag.twig',
                'data' => $data,
            ], [CacheTags::contentTag((int) $tag['id']), CacheTags::GALLERIES]);
        }

        return $this->view->render($response, 'frontend/tag.twig', $data);
    }

    public function about(Request $request, Response $response): Response
    {
        // categories for header
        $navCategories = $this->getNavigationService()->getNavigationCategories();
        $isAdmin = $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();

        // settings
        $settings = new \App\Services\SettingsService($this->db);
        $aboutText = (string) ($settings->get('about.text', '') ?? '');
        $aboutPhoto = (string) ($settings->get('about.photo_url', '') ?? '');
        $aboutFooter = (string) ($settings->get('about.footer_text', '') ?? '');
        $aboutSocials = (array) ($settings->get('about.socials', []) ?? []);
        $aboutTitle = (string) ($settings->get('about.title', 'About') ?? 'About');
        $aboutSubtitle = (string) ($settings->get('about.subtitle', '') ?? '');
        $contactTitle = (string) ($settings->get('about.contact_title', 'Contatti') ?? 'Contatti');
        $contactIntro = (string) ($settings->get('about.contact_intro', '') ?? '');

        // reCAPTCHA settings
        $recaptchaEnabled = (bool) ($settings->get('recaptcha.enabled', false) ?? false);
        $recaptchaSiteKey = (string) ($settings->get('recaptcha.site_key', '') ?? '');

        $q = $request->getQueryParams();
        $contactSent = isset($q['sent']);
        $contactError = isset($q['error']);

        // About SEO: use about text trimmed, and about photo as OG; fallback to logo handled in builder.
        // buildSeo truncates on a word boundary, so pass the full text here.
        $shortAbout = trim(strip_tags($aboutText));
        $seo = $this->buildSeo($request, $aboutTitle, $shortAbout, $aboutPhoto ?: null);
        $seo['canonical_url'] = $seo['canonical_base'] . '/' . PagePermalinks::slug($settings, 'about');
        return $this->view->render($response, 'frontend/about.twig', [
            'categories' => $navCategories,
            'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation(),
            'page_title' => $seo['page_title'],
            'meta_description' => $seo['meta_description'],
            'meta_image' => $seo['meta_image'],
            'current_url' => $seo['current_url'],
            'canonical_url' => $seo['canonical_url'],
            'og_site_name' => $seo['og_site_name'],
            'robots' => $seo['robots'],
            'about_text' => $aboutText,
            'about_photo_url' => $aboutPhoto,
            'about_footer_text' => $aboutFooter,
            'about_socials' => $aboutSocials,
            'about_title' => $aboutTitle,
            'about_subtitle' => $aboutSubtitle,
            'contact_title' => $contactTitle,
            'contact_intro' => $contactIntro,
            'contact_sent' => $contactSent,
            'contact_error' => $contactError,
            'recaptcha_enabled' => $recaptchaEnabled,
            'recaptcha_site_key' => $recaptchaSiteKey,
            'csrf' => $_SESSION['csrf'] ?? '',
            'is_admin' => $isAdmin,
            'nsfw_consent' => $nsfwConsent
        ]);
    }

    public function aboutContact(Request $request, Response $response): Response
    {
        $settings = new \App\Services\SettingsService($this->db);
        $aboutPath = '/' . PagePermalinks::slug($settings, 'about');
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            return $response->withHeader('Location', $this->redirect($aboutPath . '?error=1'))->withStatus(302);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $name = QueryParam::text($data['name'] ?? '');
        $email = QueryParam::text($data['email'] ?? '', 320);
        $message = QueryParam::text($data['message'] ?? '', 100000);

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $message === '') {
            return $response->withHeader('Location', $this->redirect($aboutPath . '?error=1'))->withStatus(302);
        }

        // reCAPTCHA validation
        $recaptchaEnabled = (bool) ($settings->get('recaptcha.enabled', false) ?? false);
        $recaptchaSecretKey = (string) ($settings->get('recaptcha.secret_key', '') ?? '');

        if ($recaptchaEnabled && $recaptchaSecretKey !== '') {
            $recaptchaToken = QueryParam::text($data['recaptcha_token'] ?? '', 8192);

            if ($recaptchaToken === '') {
                return $response->withHeader('Location', $this->redirect($aboutPath . '?error=1'))->withStatus(302);
            }

            // Verify token with Google reCAPTCHA API
            try {
                $recaptcha = new \ReCaptcha\ReCaptcha($recaptchaSecretKey);
                $resp = $recaptcha->setExpectedAction('contact')
                    ->setScoreThreshold(0.5)
                    ->verify($recaptchaToken, $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

                if (!$resp->isSuccess()) {
                    \App\Support\Logger::warning('reCAPTCHA verification failed', [
                        'errors' => $resp->getErrorCodes(),
                        'score' => $resp->getScore()
                    ], 'security');
                    return $response->withHeader('Location', $this->redirect($aboutPath . '?error=1'))->withStatus(302);
                }

                // Check score (v3 returns score 0.0-1.0, higher is more likely human)
                if ($resp->getScore() < 0.5) {
                    \App\Support\Logger::warning('reCAPTCHA score too low', [
                        'score' => $resp->getScore()
                    ], 'security');
                    return $response->withHeader('Location', $this->redirect($aboutPath . '?error=1'))->withStatus(302);
                }
            } catch (\Throwable $e) {
                \App\Support\Logger::error('reCAPTCHA verification error', [
                    'error' => $e->getMessage()
                ], 'security');
                return $response->withHeader('Location', $this->redirect($aboutPath . '?error=1'))->withStatus(302);
            }
        }

        $to = (string) ($settings->get('about.contact_email', '') ?? '');
        if ($to === '') {
            $to = (string) (\envv('CONTACT_EMAIL', \envv('MAIL_TO', 'webmaster@localhost')));
        }
        $subjectPrefix = (string) ($settings->get('about.contact_subject', 'Portfolio') ?? 'Portfolio');

        // Strict header injection prevention
        // Remove ALL control characters (including tabs) from name and subject
        $safeName = preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        $safeName = mb_substr((string) $safeName, 0, 100); // Limit length

        // Additional email validation - must match the validated email exactly
        // FILTER_VALIDATE_EMAIL already passed, but double-check for header chars
        if (preg_match('/[\x00-\x1F\x7F]/', $email)) {
            return $response->withHeader('Location', $this->redirect($aboutPath . '?error=1'))->withStatus(302);
        }

        // Encode subject with =?UTF-8?B? to prevent header injection
        $subjectText = '[' . $subjectPrefix . '] Nuovo messaggio da ' . $safeName;
        $subject = '=?UTF-8?B?' . base64_encode($subjectText) . '?=';

        $body = "Nome: {$safeName}\nEmail: {$email}\n\nMessaggio:\n{$message}\n";

        // SECURITY: Use system email as From, user email only in Reply-To
        // This prevents email spoofing and header injection via From header
        // SECURITY: When MAIL_FROM is unset, never derive the fallback domain
        // from the client-controlled Host header. Use the configured canonical
        // URL instead (seo.canonical_base_url setting, then APP_URL env) and
        // only fall back to 'localhost' if nothing is configured.
        $systemFrom = trim((string) (\envv('MAIL_FROM', '') ?? ''));
        if ($systemFrom === '') {
            $configuredUrl = trim((string) ($settings->get('seo.canonical_base_url', '') ?? ''));
            if ($configuredUrl === '') {
                $configuredUrl = trim((string) (\envv('APP_URL', '') ?? ''));
            }
            $fromHost = parse_url($configuredUrl, PHP_URL_HOST);
            $systemFrom = 'noreply@' . (is_string($fromHost) && $fromHost !== '' ? $fromHost : 'localhost');
        }
        $headers = 'From: ' . $systemFrom . "\r\n" .
            'Reply-To: ' . $email . "\r\n" .
            'Content-Type: text/plain; charset=UTF-8';

        @mail($to, $subject, $body, $headers);
        return $response->withHeader('Location', $this->redirect($aboutPath . '?sent=1'))->withStatus(302);
    }

    public function license(Request $request, Response $response): Response
    {
        // categories for header
        $navCategories = $this->getNavigationService()->getNavigationCategories();
        $isAdmin = $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();

        // settings
        $settings = new \App\Services\SettingsService($this->db);
        $licenseTitle = (string) ($settings->get('license.title', 'License') ?? 'License');
        $licenseContent = (string) ($settings->get('license.content', '') ?? '');

        // License SEO
        // buildSeo truncates on a word boundary, so pass the full text.
        $shortContent = trim(strip_tags($licenseContent));
        $seo = $this->buildSeo($request, $licenseTitle, $shortContent ?: trans('frontend.license.default_description'));
        $seo['canonical_url'] = $seo['canonical_base'] . '/' . PagePermalinks::slug($settings, 'license');

        return $this->view->render($response, 'frontend/license.twig', [
            'categories' => $navCategories,
            'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation(),
            'page_title' => $seo['page_title'],
            'meta_description' => $seo['meta_description'],
            'meta_image' => $seo['meta_image'],
            'current_url' => $seo['current_url'],
            'canonical_url' => $seo['canonical_url'],
            'og_site_name' => $seo['og_site_name'],
            'robots' => $seo['robots'],
            'license_title' => $licenseTitle,
            'license_content' => $licenseContent,
            'is_admin' => $isAdmin,
            'nsfw_consent' => $nsfwConsent
        ]);
    }

    public function privacy(Request $request, Response $response): Response
    {
        // categories for header
        $navCategories = $this->getNavigationService()->getNavigationCategories();
        $isAdmin = $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();

        // settings
        $settings = new \App\Services\SettingsService($this->db);
        $privacyTitle = (string) ($settings->get('privacy.title', 'Privacy Policy') ?? 'Privacy Policy');
        $privacyContent = (string) ($settings->get('privacy.content', '') ?? '');

        // Privacy SEO
        // buildSeo truncates on a word boundary, so pass the full text.
        $shortContent = trim(strip_tags($privacyContent));
        $seo = $this->buildSeo($request, $privacyTitle, $shortContent ?: trans('frontend.privacy.default_description'));
        $seo['canonical_url'] = $seo['canonical_base'] . '/' . PagePermalinks::slug($settings, 'privacy');

        return $this->view->render($response, 'frontend/privacy.twig', [
            'categories' => $navCategories,
            'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation(),
            'page_title' => $seo['page_title'],
            'meta_description' => $seo['meta_description'],
            'meta_image' => $seo['meta_image'],
            'current_url' => $seo['current_url'],
            'canonical_url' => $seo['canonical_url'],
            'og_site_name' => $seo['og_site_name'],
            'robots' => $seo['robots'],
            'privacy_title' => $privacyTitle,
            'privacy_content' => $privacyContent,
            'is_admin' => $isAdmin,
            'nsfw_consent' => $nsfwConsent
        ]);
    }

    public function cookie(Request $request, Response $response): Response
    {
        // categories for header
        $navCategories = $this->getNavigationService()->getNavigationCategories();
        $isAdmin = $this->isAdmin();
        $nsfwConsent = $this->hasNsfwConsent();

        // settings
        $settings = new \App\Services\SettingsService($this->db);
        $cookieTitle = (string) ($settings->get('cookie.title', 'Cookie Policy') ?? 'Cookie Policy');
        $cookieContent = (string) ($settings->get('cookie.content', '') ?? '');

        // Cookie SEO
        // buildSeo truncates on a word boundary, so pass the full text.
        $shortContent = trim(strip_tags($cookieContent));
        $seo = $this->buildSeo($request, $cookieTitle, $shortContent ?: trans('frontend.cookie.default_description'));
        $seo['canonical_url'] = $seo['canonical_base'] . '/' . PagePermalinks::slug($settings, 'cookie');

        return $this->view->render($response, 'frontend/cookie.twig', [
            'categories' => $navCategories,
            'parent_categories' => $this->getNavigationService()->getParentCategoriesForNavigation(),
            'page_title' => $seo['page_title'],
            'meta_description' => $seo['meta_description'],
            'meta_image' => $seo['meta_image'],
            'current_url' => $seo['current_url'],
            'canonical_url' => $seo['canonical_url'],
            'og_site_name' => $seo['og_site_name'],
            'robots' => $seo['robots'],
            'cookie_title' => $cookieTitle,
            'cookie_content' => $cookieContent,
            'is_admin' => $isAdmin,
            'nsfw_consent' => $nsfwConsent
        ]);
    }

    /**
     * Batch enrich multiple albums with cover images, tags, locations, and counts.
     * Reduces N+1 queries from ~5 per album to 5 total queries.
     *
     * @param array $albums Albums to enrich
     * @return array Enriched albums
     */
    private function enrichAlbumsBatch(array $albums): array
    {
        if ($albums === []) {
            return [];
        }

        // Delegate batch fetching to the shared AlbumEnrichmentService.
        // This controller is responsible only for the "page" shape:
        // cover (with variants array) + tags + locations + images_count.
        $enrich = new \App\Services\AlbumEnrichmentService($this->db->pdo());
        $albumIds = array_column($albums, 'id');
        $coverImageIds = array_values(array_filter(array_column($albums, 'cover_image_id')));

        $coverData = $enrich->loadPageCoverImagesWithVariants($coverImageIds);
        $coverImages = $coverData['images'];
        $variantsByImage = $coverData['variants'];

        $tagsByAlbum = $enrich->loadTags($albumIds);
        $locationsByAlbum = $enrich->loadLocations($albumIds);
        $countsByAlbum = $enrich->loadImageCounts($albumIds);

        foreach ($albums as &$album) {
            $albumId = (int) $album['id'];
            $coverImageId = $album['cover_image_id'] ? (int) $album['cover_image_id'] : null;

            if ($coverImageId && isset($coverImages[$coverImageId])) {
                $cover = $coverImages[$coverImageId];
                $cover['variants'] = $variantsByImage[$coverImageId] ?? [];
                $album['cover'] = $cover;
            }

            $album['tags'] = $tagsByAlbum[$albumId] ?? [];
            $album['locations'] = $locationsByAlbum[$albumId] ?? [];
            $album['images_count'] = $countsByAlbum[$albumId] ?? 0;
        }
        unset($album);

        return $albums;
    }


    private function filterAlbumsByAccess(array $albums, bool $isAdmin, bool $nsfwConsent): array
    {
        if ($albums === []) {
            return [];
        }

        // Batch enrich all albums at once (5 queries instead of 5*N)
        $albums = $this->enrichAlbumsBatch($albums);

        $visibleAlbums = [];
        foreach ($albums as $album) {
            $passwordHash = (string) ($album['password_hash'] ?? '');
            $album['is_password_protected'] = $passwordHash !== '';
            unset($album['password_hash']);

            // Mark password-protected albums as locked (still show in listings with lock icon)
            $album['is_locked'] = !$isAdmin
                && !empty($album['is_password_protected'])
                && !$this->hasAlbumPasswordAccess((int)$album['id'], $passwordHash);

            // NSFW albums are shown with blurred cover + overlay (not hidden)
            // The template handles blur via should_blur_cover and nsfw-overlay
            $album = $this->sanitizeAlbumCoverForNsfw($album, $isAdmin, $nsfwConsent);
            $album = $this->ensureAlbumCoverImage($album);

            $visibleAlbums[] = $album;
        }
        return $visibleAlbums;
    }

    private function selectBestLightboxVariant(array $variants): ?array
    {
        if ($variants === []) {
            return null;
        }

        $orderVariant = ['xxl' => 1, 'xl' => 2, 'lg' => 3, 'md' => 4, 'sm' => 5];
        $orderFormat = ['avif' => 1, 'webp' => 2, 'jpg' => 3, 'jpeg' => 3, 'png' => 4];
        $chosen = null;

        foreach ($variants as $variant) {
            if (!isset($variant['path'])) {
                continue;
            }
            if (str_starts_with((string) $variant['path'], '/storage/')) {
                continue;
            }
            $vVar = strtolower((string) ($variant['variant'] ?? ''));
            $vFmt = strtolower((string) ($variant['format'] ?? ''));
            $width = (int) ($variant['width'] ?? 0);
            $formatRank = $orderFormat[$vFmt] ?? 9;
            $variantRank = $orderVariant[$vVar] ?? 9;

            if ($chosen === null) {
                $chosen = [
                    'width' => $width,
                    'format_rank' => $formatRank,
                    'variant_rank' => $variantRank,
                    'variant' => $vVar,
                    'format' => $vFmt,
                    'path' => $variant['path']
                ];
                continue;
            }

            if ($width > $chosen['width']) {
                $chosen = [
                    'width' => $width,
                    'format_rank' => $formatRank,
                    'variant_rank' => $variantRank,
                    'variant' => $vVar,
                    'format' => $vFmt,
                    'path' => $variant['path']
                ];
                continue;
            }

            if ($width === $chosen['width'] && ($formatRank < $chosen['format_rank'] || $formatRank === $chosen['format_rank'] && $variantRank < $chosen['variant_rank'])) {
                $chosen = [
                    'width' => $width,
                    'format_rank' => $formatRank,
                    'variant_rank' => $variantRank,
                    'variant' => $vVar,
                    'format' => $vFmt,
                    'path' => $variant['path']
                ];
            }
        }

        return $chosen;
    }

    private function formatExifForDisplay(array $exif, array $image): array
    {
        $display = [];

        // Camera
        if (!empty($exif['Make']) && !empty($exif['Model'])) {
            $display['camera'] = trim($exif['Make'] . ' ' . $exif['Model']);
        } elseif ($image['custom_camera']) {
            $display['camera'] = $image['custom_camera'];
        }

        // Lens
        if (!empty($exif['LensModel'])) {
            $display['lens'] = $exif['LensModel'];
        } elseif ($image['custom_lens']) {
            $display['lens'] = $image['custom_lens'];
        }

        // Exposure
        if (!empty($image['aperture']) && is_numeric($image['aperture']) && (float)$image['aperture'] > 0.0) {
            $display['aperture'] = 'f/' . number_format((float)$image['aperture'], 1);
        }

        if ($image['shutter_speed']) {
            $display['shutter'] = $this->formatShutterSpeed($image['shutter_speed']);
        }

        if ($image['iso']) {
            $display['iso'] = 'ISO ' . $image['iso'];
        }

        // Film/Process
        if ($image['custom_film']) {
            $display['film'] = $image['custom_film'];
        }

        if ($image['process']) {
            $display['process'] = ucfirst((string) $image['process']);
        }

        return $display;
    }

    private function formatShutterSpeed(?string $speed): ?string
    {
        if ($speed === null || $speed === '') {
            return null;
        }

        // Already formatted (e.g., "1/100", "1/100s", "2s")
        if (preg_match('/^1\/\d{1,4}s?$/', $speed) || preg_match('/^\d+s$/', $speed)) {
            return str_ends_with($speed, 's') ? $speed : $speed . 's';
        }

        // Raw fraction from EXIF (e.g., "300000/10000000")
        if (str_contains($speed, '/')) {
            $parts = explode('/', $speed, 2);
            if (\count($parts) === 2) {
                $num = (float) $parts[0];
                $den = (float) $parts[1];
                if ($den > 0 && $num > 0) {
                    $f = $num / $den;
                    if ($f >= 1) {
                        return (int) round($f) . 's';
                    }
                    return '1/' . (int) round(1 / $f) . 's';
                }
            }
        }

        // Numeric value (decimal seconds)
        if (is_numeric($speed)) {
            $f = (float) $speed;
            if ($f >= 1) {
                return (int) round($f) . 's';
            }
            if ($f > 0) {
                return '1/' . (int) round(1 / $f) . 's';
            }
        }

        return $speed;
    }

    private function processImageSourcesBatch(array $images, bool $isProtectedAlbum = false): array
    {
        if ($images === []) {
            return [];
        }

        $pdo = $this->db->pdo();
        $imageIds = array_column($images, 'id');
        $placeholders = implode(',', array_fill(0, count($imageIds), '?'));
        $variantsByImage = [];

        try {
            $variantsStmt = $pdo->prepare("
                SELECT image_id, format, path, width, variant
                FROM image_variants
                WHERE image_id IN ($placeholders)
                ORDER BY image_id, variant ASC
            ");
            $variantsStmt->execute($imageIds);
            foreach ($variantsStmt->fetchAll() as $variant) {
                $imageId = (int) $variant['image_id'];
                if (!isset($variantsByImage[$imageId])) {
                    $variantsByImage[$imageId] = [];
                }
                $variantsByImage[$imageId][] = $variant;
            }
        } catch (\Throwable $e) {
            Logger::warning('PageController: Error processing image sources (batch)', ['error' => $e->getMessage()], 'frontend');
            foreach ($images as &$image) {
                $image['sources'] = ['avif' => [], 'jxl' => [], 'webp' => [], 'jpg' => []];
                $image['variants'] = [];
                // Security: never expose non-public storage paths
                $fallback = $image['original_path'] ?? '';
                if (str_starts_with((string) $fallback, '/storage/')) {
                    $fallback = '';
                }
                $image['fallback_src'] = $fallback;
            }
            unset($image);
            return $images;
        }

        // PERFORMANCE: Trust database records instead of checking filesystem for every variant
        // Variants are created during upload; if they exist in DB, assume files exist
        // This eliminates hundreds of is_file() calls per page load
        $imageIndex = 0;
        foreach ($images as &$image) {
            $sources = ['avif' => [], 'jxl' => [], 'webp' => [], 'jpg' => []];
            $variants = $variantsByImage[(int) $image['id']] ?? [];

            foreach ($variants as $variant) {
                $format = $variant['format'] ?? 'jpg';
                $path = $variant['path'] ?? '';
                $variantType = $variant['variant'] ?? '';
                // Skip blur variants and storage paths from srcset
                if (!isset($sources[$format])) {
                    continue;
                }
                if ($path === '') {
                    continue;
                }
                if (str_starts_with($path, '/storage/')) {
                    continue;
                }
                if ($variantType === 'blur' || $variantType === 'lqip') {
                    continue;
                }
                // Trust database - variant exists means file exists
                $sources[$format][] = $path . ' ' . (int) $variant['width'] . 'w';
            }

            // Find best fallback from variants for initial grid display.
            // Prefer the smallest public JPG so fallback_src matches the
            // image/jpeg type declared in templates and JSON-LD; only when no
            // JPG variant exists fall back to the smallest of any format.
            // IMPORTANT: keep this loop byte-identical to the one in
            // CacheWarmService::processImageSourcesBatch — warmed and
            // request-built page_cache entries must produce the same data_hash.
            // IMPORTANT: Skip blur variants - they are for NSFW/protected previews only
            $fallbackUrl = $image['original_path'] ?? '';
            $bestWidth = PHP_INT_MAX;
            $bestJpgUrl = null;
            $bestJpgWidth = PHP_INT_MAX;
            foreach ($variants as $variant) {
                $path = (string) ($variant['path'] ?? '');
                $w = (int) ($variant['width'] ?? 0);
                $variantType = $variant['variant'] ?? '';
                // Skip blur variants, storage paths, and invalid widths
                if ($path === '') {
                    continue;
                }
                if (str_starts_with($path, '/storage/')) {
                    continue;
                }
                if ($w <= 0) {
                    continue;
                }
                if ($variantType === 'blur' || $variantType === 'lqip') {
                    continue;
                }
                if ($w < $bestWidth) {
                    $bestWidth = $w;
                    $fallbackUrl = $path;
                }
                $fmt = strtolower((string) ($variant['format'] ?? ''));
                if (($fmt === 'jpg' || $fmt === 'jpeg') && $w < $bestJpgWidth) {
                    $bestJpgWidth = $w;
                    $bestJpgUrl = $path;
                }
            }
            if ($bestJpgUrl !== null) {
                $fallbackUrl = $bestJpgUrl;
            }

            // PERFORMANCE: Add LQIP placeholder for instant perceived loading
            // SECURITY: Only for public albums (no password, no NSFW)
            $lqipPlaceholder = null;
            if (!$isProtectedAlbum) {
                foreach ($variants as $variant) {
                    if (($variant['variant'] ?? '') === 'lqip' && !empty($variant['path'])) {
                        $lqipPath = $variant['path'];
                        // Only use LQIP if it's a public path
                        if (!str_starts_with((string) $lqipPath, '/storage/')) {
                            // Inline base64 data URI only for the first MAX_INLINE_LQIP
                            // images (the ones plausibly above the fold); beyond that use
                            // the file path — templates handle both forms in the same
                            // src attribute, and this keeps HTML/page_cache size bounded.
                            $lqipPlaceholder = $imageIndex < self::MAX_INLINE_LQIP
                                ? $this->generateLQIPDataUri($lqipPath)
                                : $lqipPath;
                        }
                        break;
                    }
                }
            }

            $image['sources'] = $sources;
            $image['variants'] = $variants;
            // Security: never expose non-public storage paths in fallback_src
            if ($fallbackUrl !== '' && str_starts_with((string) $fallbackUrl, '/storage/')) {
                $fallbackUrl = '';
            }
            $image['fallback_src'] = $fallbackUrl;
            $image['lqip_placeholder'] = $lqipPlaceholder; // null for protected albums
            $imageIndex++;
        }
        unset($image);

        return $images;
    }

    private function getAvailableSocials(): array
    {
        return [
            'addtofavorites' => [
                'name' => 'Add to Favorites',
                'icon' => 'fa fa-star',
                'color' => '#F9A600',
                'url' => '#'
            ],
            'behance' => [
                'name' => 'Behance',
                'icon' => 'fab fa-behance',
                'color' => '#1769ff',
                'url' => 'https://www.behance.net/gallery/share?title={title}&url={url}'
            ],
            'bitbucket' => [
                'name' => 'Bitbucket',
                'icon' => 'fab fa-bitbucket',
                'color' => '#205081',
                'url' => '#'
            ],
            'blogger' => [
                'name' => 'Blogger',
                'icon' => 'fab fa-blogger-b',
                'color' => '#FF6501',
                'url' => 'https://www.blogger.com/blog_this.pyra?t&u={url}&n={title}'
            ],
            'bluesky' => [
                'name' => 'Bluesky',
                'icon' => 'fab fa-bluesky',
                'color' => '#1083fe',
                'url' => 'https://bsky.app/intent/compose?text={title} {url}'
            ],
            'codepen' => [
                'name' => 'CodePen',
                'icon' => 'fab fa-codepen',
                'color' => '#000',
                'url' => '#'
            ],
            'comments' => [
                'name' => 'Comments',
                'icon' => 'fa fa-comments',
                'color' => '#333',
                'url' => '#'
            ],
            'delicious' => [
                'name' => 'Delicious',
                'icon' => 'fab fa-delicious',
                'color' => '#3274D1',
                'url' => 'https://delicious.com/save?url={url}&title={title}'
            ],
            'deviantart' => [
                'name' => 'DeviantArt',
                'icon' => 'fab fa-deviantart',
                'color' => '#475c4d',
                'url' => 'https://www.deviantart.com/users/outgoing?{url}'
            ],
            'digg' => [
                'name' => 'Digg',
                'icon' => 'fab fa-digg',
                'color' => '#000',
                'url' => 'https://digg.com/submit?url={url}&title={title}'
            ],
            'discord' => [
                'name' => 'Discord',
                'icon' => 'fab fa-discord',
                'color' => '#7289da',
                'url' => '#'
            ],
            'dribbble' => [
                'name' => 'Dribbble',
                'icon' => 'fab fa-dribbble',
                'color' => '#ea4c89',
                'url' => '#'
            ],
            'email' => [
                'name' => 'Email',
                'icon' => 'fa fa-envelope',
                'color' => '#000',
                'url' => 'mailto:?subject={title}&body={url}'
            ],
            'etsy' => [
                'name' => 'Etsy',
                'icon' => 'fab fa-etsy',
                'color' => '#f1641e',
                'url' => '#'
            ],
            'facebook' => [
                'name' => 'Facebook',
                'icon' => 'fab fa-facebook-f',
                'color' => '#0866ff',
                'url' => 'https://www.facebook.com/sharer/sharer.php?u={url}'
            ],
            'fbmessenger' => [
                'name' => 'Facebook Messenger',
                'icon' => 'fab fa-facebook-messenger',
                'color' => '#0866ff',
                'url' => 'https://www.facebook.com/dialog/send?link={url}'
            ],
            'flickr' => [
                'name' => 'Flickr',
                'icon' => 'fab fa-flickr',
                'color' => '#1c9be9',
                'url' => '#'
            ],
            'flipboard' => [
                'name' => 'Flipboard',
                'icon' => 'fab fa-flipboard',
                'color' => '#F52828',
                'url' => 'https://share.flipboard.com/bookmarklet/popout?v=2&url={url}&title={title}'
            ],
            'github' => [
                'name' => 'GitHub',
                'icon' => 'fab fa-github',
                'color' => '#333',
                'url' => '#'
            ],
            'google' => [
                'name' => 'Google',
                'icon' => 'fab fa-google',
                'color' => '#3A7CEC',
                'url' => '#'
            ],
            'googleplus' => [
                'name' => 'Google+',
                'icon' => 'fab fa-google-plus-g',
                'color' => '#DB483B',
                'url' => 'https://plus.google.com/share?url={url}'
            ],
            'hackernews' => [
                'name' => 'Hacker News',
                'icon' => 'fab fa-hacker-news',
                'color' => '#FF6500',
                'url' => 'https://news.ycombinator.com/submitlink?u={url}&t={title}'
            ],
            'houzz' => [
                'name' => 'Houzz',
                'icon' => 'fab fa-houzz',
                'color' => '#4dbc15',
                'url' => '#'
            ],
            'instagram' => [
                'name' => 'Instagram',
                'icon' => 'fab fa-instagram',
                'color' => '#e23367',
                'url' => 'https://www.instagram.com/'
            ],
            'line' => [
                'name' => 'Line',
                'icon' => 'fab fa-line',
                'color' => '#00C300',
                'url' => 'https://lineit.line.me/share/ui?url={url}&text={title}'
            ],
            'linkedin' => [
                'name' => 'LinkedIn',
                'icon' => 'fab fa-linkedin-in',
                'color' => '#0274B3',
                'url' => 'https://www.linkedin.com/sharing/share-offsite/?url={url}'
            ],
            'mastodon' => [
                'name' => 'Mastodon',
                'icon' => 'fab fa-mastodon',
                'color' => '#6364ff',
                'url' => '#'
            ],
            'medium' => [
                'name' => 'Medium',
                'icon' => 'fab fa-medium',
                'color' => '#02b875',
                'url' => 'https://medium.com/new-story?url={url}&title={title}'
            ],
            'mix' => [
                'name' => 'Mix',
                'icon' => 'fab fa-mix',
                'color' => '#ff8226',
                'url' => 'https://mix.com/add?url={url}&title={title}'
            ],
            'odnoklassniki' => [
                'name' => 'Odnoklassniki',
                'icon' => 'fab fa-odnoklassniki',
                'color' => '#F2720C',
                'url' => 'https://connect.ok.ru/dk?st.cmd=WidgetSharePreview&st.shareUrl={url}&st.comments={title}'
            ],
            'patreon' => [
                'name' => 'Patreon',
                'icon' => 'fab fa-patreon',
                'color' => '#e85b46',
                'url' => '#'
            ],
            'paypal' => [
                'name' => 'PayPal',
                'icon' => 'fab fa-paypal',
                'color' => '#0070ba',
                'url' => '#'
            ],
            'pdf' => [
                'name' => 'PDF',
                'icon' => 'fa fa-file-pdf',
                'color' => '#E61B2E',
                'url' => '#'
            ],
            'phone' => [
                'name' => 'Phone',
                'icon' => 'fa fa-phone',
                'color' => '#1A73E8',
                'url' => '#'
            ],
            'pinterest' => [
                'name' => 'Pinterest',
                'icon' => 'fab fa-pinterest',
                'color' => '#CB2027',
                'url' => 'https://pinterest.com/pin/create/button/?url={url}&description={title}'
            ],
            'pocket' => [
                'name' => 'Pocket',
                'icon' => 'fab fa-get-pocket',
                'color' => '#EF4056',
                'url' => 'https://getpocket.com/save?url={url}&title={title}'
            ],
            'podcast' => [
                'name' => 'Podcast',
                'icon' => 'fa fa-podcast',
                'color' => '#7224d8',
                'url' => '#'
            ],
            'print' => [
                'name' => 'Print',
                'icon' => 'fa fa-print',
                'color' => '#6D9F00',
                'url' => 'javascript:window.print()'
            ],
            'reddit' => [
                'name' => 'Reddit',
                'icon' => 'fab fa-reddit',
                'color' => '#FF5600',
                'url' => 'https://www.reddit.com/submit?url={url}&title={title}'
            ],
            'renren' => [
                'name' => 'Renren',
                'icon' => 'fab fa-renren',
                'color' => '#005EAC',
                'url' => 'https://www.connect.renren.com/share/sharer?url={url}&title={title}'
            ],
            'rss' => [
                'name' => 'RSS',
                'icon' => 'fa fa-rss',
                'color' => '#FF7B0A',
                'url' => '#'
            ],
            'shortlink' => [
                'name' => 'Short Link',
                'icon' => 'fa fa-link',
                'color' => '#333',
                'url' => '#'
            ],
            'skype' => [
                'name' => 'Skype',
                'icon' => 'fab fa-skype',
                'color' => '#00AFF0',
                'url' => 'https://web.skype.com/share?url={url}&text={title}'
            ],
            'sms' => [
                'name' => 'SMS',
                'icon' => 'fa fa-sms',
                'color' => '#35d54f',
                'url' => 'sms:?body={title} {url}'
            ],
            'snapchat' => [
                'name' => 'Snapchat',
                'icon' => 'fab fa-snapchat',
                'color' => '#FFFC00',
                'url' => '#'
            ],
            'soundcloud' => [
                'name' => 'SoundCloud',
                'icon' => 'fab fa-soundcloud',
                'color' => '#f50',
                'url' => '#'
            ],
            'stackoverflow' => [
                'name' => 'Stack Overflow',
                'icon' => 'fab fa-stack-overflow',
                'color' => '#F48024',
                'url' => '#'
            ],
            'quora' => [
                'name' => 'Quora',
                'icon' => 'fab fa-quora',
                'color' => '#b92b27',
                'url' => 'https://www.quora.com/share?url={url}&title={title}'
            ],
            'telegram' => [
                'name' => 'Telegram',
                'icon' => 'fab fa-telegram-plane',
                'color' => '#179cde',
                'url' => 'https://t.me/share/url?url={url}&text={title}'
            ],
            'threads' => [
                'name' => 'Threads',
                'icon' => 'fab fa-threads',
                'color' => '#000',
                'url' => 'https://www.threads.net/intent/post?text={title} {url}'
            ],
            'tiktok' => [
                'name' => 'TikTok',
                'icon' => 'fab fa-tiktok',
                'color' => '#010101',
                'url' => '#'
            ],
            'tumblr' => [
                'name' => 'Tumblr',
                'icon' => 'fab fa-tumblr',
                'color' => '#314358',
                'url' => 'https://www.tumblr.com/widgets/share/tool?shareSource=legacy&canonicalUrl={url}&title={title}'
            ],
            'twitch' => [
                'name' => 'Twitch',
                'icon' => 'fab fa-twitch',
                'color' => '#4b367c',
                'url' => '#'
            ],
            'twitter' => [
                'name' => 'Twitter',
                'icon' => 'fab fa-twitter',
                'color' => '#1da1f2',
                'url' => 'https://twitter.com/intent/tweet?text={title}&url={url}'
            ],
            'viber' => [
                'name' => 'Viber',
                'icon' => 'fab fa-viber',
                'color' => '#574e92',
                'url' => 'viber://forward?text={title} {url}'
            ],
            'vimeo' => [
                'name' => 'Vimeo',
                'icon' => 'fab fa-vimeo',
                'color' => '#00ADEF',
                'url' => '#'
            ],
            'vkontakte' => [
                'name' => 'VKontakte',
                'icon' => 'fab fa-vk',
                'color' => '#4C75A3',
                'url' => 'https://vk.com/share.php?url={url}&title={title}'
            ],
            'wechat' => [
                'name' => 'WeChat',
                'icon' => 'fab fa-weixin',
                'color' => '#7BB32E',
                'url' => '#'
            ],
            'weibo' => [
                'name' => 'Weibo',
                'icon' => 'fab fa-weibo',
                'color' => '#E6162D',
                'url' => 'https://service.weibo.com/share/share.php?url={url}&title={title}'
            ],
            'whatsapp' => [
                'name' => 'WhatsApp',
                'icon' => 'fab fa-whatsapp',
                'color' => '#25d366',
                'url' => 'https://wa.me/?text={title} {url}'
            ],
            'x' => [
                'name' => 'X (Twitter)',
                'icon' => 'fab fa-x-twitter',
                'color' => '#000',
                'url' => 'https://twitter.com/intent/tweet?text={title}&url={url}'
            ],
            'xing' => [
                'name' => 'Xing',
                'icon' => 'fab fa-xing',
                'color' => '#006567',
                'url' => 'https://www.xing.com/app/user?op=share;url={url};title={title}'
            ],
            'yahoomail' => [
                'name' => 'Yahoo Mail',
                'icon' => 'fab fa-yahoo',
                'color' => '#4A00A1',
                'url' => 'https://compose.mail.yahoo.com/?to=&subject={title}&body={url}'
            ],
            'youtube' => [
                'name' => 'YouTube',
                'icon' => 'fab fa-youtube',
                'color' => '#ff0000',
                'url' => '#'
            ],
            'more' => [
                'name' => 'More',
                'icon' => 'fa fa-share-nodes',
                'color' => 'green',
                'url' => 'javascript:navigator.share({title: "{title}", url: "{url}"})'
            ]
        ];
    }

    /**
     * Truncate string at word boundary for PWA short_name
     */
    private function truncateShortName(string $name, int $maxLength = 12): string
    {
        if (mb_strlen($name) <= $maxLength) {
            return $name;
        }

        // Find last space within limit
        $truncated = mb_substr($name, 0, $maxLength);
        $lastSpace = mb_strrpos($truncated, ' ');

        if ($lastSpace !== false && $lastSpace > 0) {
            return mb_substr($name, 0, $lastSpace);
        }

        // No space found, fall back to hard truncation
        return $truncated;
    }

    /**
     * Generate dynamic web manifest for PWA
     * Only includes icons that actually exist on disk
     */
    public function webManifest(Request $request, Response $response): Response
    {
        $svc = new \App\Services\SettingsService($this->db);

        $siteName = (string) ($svc->get('seo.site_title', 'Photography Portfolio') ?? 'Photography Portfolio');
        $siteDescription = (string) ($svc->get('seo.site_description', '') ?? '');
        $themeColor = (string) ($svc->get('pwa.theme_color', '#ffffff') ?? '#ffffff');
        $backgroundColor = (string) ($svc->get('pwa.background_color', '#ffffff') ?? '#ffffff');
        $basePath = $this->basePath ?: '';
        $publicPath = dirname(__DIR__, 3) . '/public';

        // All possible PWA icons (generated by FaviconService)
        $possibleIcons = [
            ['file' => 'icon-72x72.png', 'size' => '72x72'],
            ['file' => 'favicon-96x96.png', 'size' => '96x96'],
            ['file' => 'icon-128x128.png', 'size' => '128x128'],
            ['file' => 'icon-144x144.png', 'size' => '144x144'],
            ['file' => 'icon-152x152.png', 'size' => '152x152'],
            ['file' => 'android-chrome-192x192.png', 'size' => '192x192'],
            ['file' => 'icon-384x384.png', 'size' => '384x384'],
            ['file' => 'android-chrome-512x512.png', 'size' => '512x512'],
        ];

        $iconSizeMap = [];
        foreach ($possibleIcons as $icon) {
            $iconSizeMap[$icon['file']] = $icon['size'];
        }

        $cachedIconFiles = $svc->get('pwa.existing_icons', []);
        $cachedIconFiles = is_array($cachedIconFiles) ? $cachedIconFiles : [];
        $needsRebuild = $cachedIconFiles === [];

        if (!$needsRebuild) {
            foreach ($cachedIconFiles as $file) {
                if (!is_string($file) || !file_exists($publicPath . '/' . $file)) {
                    $needsRebuild = true;
                    break;
                }
            }
        }

        if ($needsRebuild) {
            $cachedIconFiles = [];
            foreach ($possibleIcons as $icon) {
                try {
                    if (@file_exists($publicPath . '/' . $icon['file'])) {
                        $cachedIconFiles[] = $icon['file'];
                    }
                } catch (\Throwable $e) {
                    \App\Support\Logger::warning('PageController: Error checking PWA icon existence', [
                        'icon' => $icon['file'],
                        'error' => $e->getMessage(),
                    ], 'frontend');
                }
            }
            try {
                $svc->set('pwa.existing_icons', $cachedIconFiles);
            } catch (\Throwable) {
                // Ignore settings write failures for manifest caching.
            }
        }

        $icons = [];
        foreach ($cachedIconFiles as $file) {
            $size = $iconSizeMap[$file] ?? null;
            if (!$size) {
                continue;
            }
            $icons[] = [
                'src' => $basePath . '/' . $file,
                'sizes' => $size,
                'type' => 'image/png',
                'purpose' => 'any maskable'
            ];
        }

        $manifest = [
            'name' => $siteName,
            'short_name' => $this->truncateShortName($siteName),
            'description' => $siteDescription,
            'icons' => $icons,
            'start_url' => $basePath . '/',
            'scope' => $basePath . '/',
            'display' => 'standalone',
            'theme_color' => $themeColor,
            'background_color' => $backgroundColor
        ];

        $response->getBody()->write(json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $response
            ->withHeader('Content-Type', 'application/manifest+json')
            ->withHeader('Cache-Control', 'public, max-age=86400');
    }

    private function getNavigationService(): NavigationService
    {
        if (!$this->navigationService instanceof \App\Services\NavigationService) {
            $this->navigationService = new NavigationService($this->db);
        }
        return $this->navigationService;
    }
}
