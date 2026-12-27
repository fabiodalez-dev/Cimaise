<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\BaseUrlService;
use App\Services\SitemapService;
use App\Support\Logger;
use App\Services\SettingsService;
use App\Support\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

class SeoController extends BaseController
{
    public function __construct(private readonly Database $db, private readonly Twig $view)
    {
        parent::__construct();
    }

    public function index(Request $request, Response $response): Response
    {
        $svc = new SettingsService($this->db);

        // Get all SEO-related settings.
        // Booleans go through SettingsService::boolean(): the schema seeds store
        // them as JSON booleans (decoded to PHP bool) while this form saves them
        // as "true"/"false" strings. A strict `=== 'true'` showed every seeded
        // toggle as OFF on a fresh install, and the first save then persisted
        // that OFF for schema, breadcrumbs, sitemap, lazy-loading...
        $settings = [
            // Site-wide SEO
            'home_title' => $svc->get('seo.home_title', ''),
            'site_title' => $svc->get('seo.site_title', 'Photography Portfolio'),
            'site_description' => $svc->get('seo.site_description', 'Professional photography portfolio showcasing creative work and artistic vision'),
            'site_keywords' => $svc->get('seo.site_keywords', 'photography, portfolio, professional photographer, creative photography'),
            'author_name' => $svc->get('seo.author_name', ''),
            'author_url' => $svc->get('seo.author_url', ''),
            'organization_name' => $svc->get('seo.organization_name', ''),
            'organization_url' => $svc->get('seo.organization_url', ''),

            // Open Graph & Social Media
            'og_site_name' => $svc->get('seo.og_site_name', 'Photography Portfolio'),
            'og_type' => $svc->get('seo.og_type', 'website'),
            'og_locale' => $svc->get('seo.og_locale', 'en_US'),
            'twitter_card' => $svc->get('seo.twitter_card', 'summary_large_image'),
            'twitter_site' => $svc->get('seo.twitter_site', ''),
            'twitter_creator' => $svc->get('seo.twitter_creator', ''),

            // Schema.org & Structured Data
            'schema_enabled' => SettingsService::boolean($svc->get('seo.schema_enabled', true), true),
            'breadcrumbs_enabled' => SettingsService::boolean($svc->get('seo.breadcrumbs_enabled', true), true),
            'local_business_enabled' => SettingsService::boolean($svc->get('seo.local_business_enabled', false)),
            'local_business_name' => $svc->get('seo.local_business_name', ''),
            'local_business_type' => $svc->get('seo.local_business_type', 'ProfessionalService'),
            'local_business_address' => $svc->get('seo.local_business_address', ''),
            'local_business_city' => $svc->get('seo.local_business_city', ''),
            'local_business_postal_code' => $svc->get('seo.local_business_postal_code', ''),
            'local_business_country' => $svc->get('seo.local_business_country', ''),
            'local_business_phone' => $svc->get('seo.local_business_phone', ''),
            'local_business_geo_lat' => $svc->get('seo.local_business_geo_lat', ''),
            'local_business_geo_lng' => $svc->get('seo.local_business_geo_lng', ''),
            'local_business_opening_hours' => $svc->get('seo.local_business_opening_hours', ''),
            'local_business_price_range' => $svc->get('seo.local_business_price_range', '$$'),

            // Professional Photographer Schema
            'photographer_job_title' => $svc->get('seo.photographer_job_title', 'Professional Photographer'),
            'photographer_services' => $svc->get('seo.photographer_services', 'Professional Photography Services'),
            'photographer_area_served' => $svc->get('seo.photographer_area_served', ''),
            'photographer_same_as' => $svc->get('seo.photographer_same_as', ''),

            // Technical SEO
            'robots_default' => $svc->get('seo.robots_default', 'index,follow'),
            'canonical_base_url' => $svc->get('seo.canonical_base_url', ''),
            'sitemap_enabled' => SettingsService::boolean($svc->get('seo.sitemap_enabled', true), true),
            'analytics_gtag' => $svc->get('seo.analytics_gtag', ''),
            'analytics_gtm' => $svc->get('seo.analytics_gtm', ''),
            'google_verification' => $svc->get('seo.google_verification', ''),
            'bing_verification' => $svc->get('seo.bing_verification', ''),

            // Image SEO
            'image_alt_auto' => SettingsService::boolean($svc->get('seo.image_alt_auto', true), true),
            'image_copyright_notice' => $svc->get('seo.image_copyright_notice', ''),
            'image_license_url' => $svc->get('seo.image_license_url', ''),
            'image_acquire_license_page' => $svc->get('seo.image_acquire_license_page', ''),
            'expose_gps' => SettingsService::boolean($svc->get('seo.expose_gps', false)),

            // Performance & Crawling
            'preload_critical_images' => SettingsService::boolean($svc->get('seo.preload_critical_images', true), true),
            'lazy_load_images' => SettingsService::boolean($svc->get('seo.lazy_load_images', true), true),
            'structured_data_format' => $svc->get('seo.structured_data_format', 'json-ld')
        ];

        $public = dirname(__DIR__, 3) . '/public/';
        $robots = is_readable($public . 'robots.txt') ? (string)file_get_contents($public . 'robots.txt') : '';
        $base = rtrim(trim((string)$settings['canonical_base_url']) ?: BaseUrlService::getCurrentBaseUrl(), '/');
        $sitemaps = [];
        foreach (['sitemap.xml', 'sitemap-images.xml'] as $name) {
            $sitemaps[$name] = [
                'exists' => is_file($public . $name),
                'listed' => (bool)preg_match('~^Sitemap:[ \t]*' . preg_quote($base . '/' . $name, '~') . '[ \t]*\r?$~mi', $robots),
            ];
        }

        return $this->view->render($response, 'admin/seo/index.twig', [
            'settings' => $settings,
            'sitemaps' => $sitemaps,
            'fallback_description' => (string)$svc->get('site.description', ''),
            'csrf' => $_SESSION['csrf'] ?? '',
        ]);
    }

    public function save(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/seo'))->withStatus(302);
        }

        $data = (array)$request->getParsedBody();
        $svc = new SettingsService($this->db);

        try {
            $canonical = trim((string)($data['canonical_base_url'] ?? ''));
            if ($canonical !== '' && !self::isCanonicalBase($canonical)) {
                // Keep the stored address and save everything else on the page.
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.seo.canonical_kept')];
                $canonical = trim((string)$svc->get('seo.canonical_base_url', ''));
            }

            // Site-wide SEO settings
            if (isset($data['home_title'])) {
                $values['seo.home_title'] = trim(strip_tags((string)$data['home_title']));
            }
            $values['seo.site_title'] = trim((string)($data['site_title'] ?? ''));
            $values['seo.site_description'] = trim((string)($data['site_description'] ?? ''));
            $values['seo.site_keywords'] = trim((string)($data['site_keywords'] ?? ''));
            $values['seo.author_name'] = trim((string)($data['author_name'] ?? ''));
            $values['seo.author_url'] = trim((string)($data['author_url'] ?? ''));
            $values['seo.organization_name'] = trim((string)($data['organization_name'] ?? ''));
            if (isset($data['organization_url'])) {
                $values['seo.organization_url'] = trim((string)$data['organization_url']);
            }

            // Open Graph & Social Media
            $values['seo.og_site_name'] = trim((string)($data['og_site_name'] ?? ''));
            $values['seo.og_type'] = trim((string)($data['og_type'] ?? 'website'));
            $values['seo.og_locale'] = trim((string)($data['og_locale'] ?? 'en_US'));
            $values['seo.twitter_card'] = trim((string)($data['twitter_card'] ?? 'summary_large_image'));
            $values['seo.twitter_site'] = trim((string)($data['twitter_site'] ?? ''));
            $values['seo.twitter_creator'] = trim((string)($data['twitter_creator'] ?? ''));

            // Schema.org & Structured Data
            $values['seo.schema_enabled'] = isset($data['schema_enabled']) ? 'true' : 'false';
            $values['seo.breadcrumbs_enabled'] = isset($data['breadcrumbs_enabled']) ? 'true' : 'false';
            $values['seo.local_business_enabled'] = isset($data['local_business_enabled']) ? 'true' : 'false';

            // Local Business Schema (only save if enabled)
            if (isset($data['local_business_enabled'])) {
                $values['seo.local_business_name'] = trim((string)($data['local_business_name'] ?? ''));
                $values['seo.local_business_type'] = trim((string)($data['local_business_type'] ?? 'ProfessionalService'));
                $values['seo.local_business_address'] = trim((string)($data['local_business_address'] ?? ''));
                $values['seo.local_business_city'] = trim((string)($data['local_business_city'] ?? ''));
                $values['seo.local_business_postal_code'] = trim((string)($data['local_business_postal_code'] ?? ''));
                $values['seo.local_business_country'] = trim((string)($data['local_business_country'] ?? ''));
                $values['seo.local_business_phone'] = trim((string)($data['local_business_phone'] ?? ''));
                $values['seo.local_business_geo_lat'] = trim((string)($data['local_business_geo_lat'] ?? ''));
                $values['seo.local_business_geo_lng'] = trim((string)($data['local_business_geo_lng'] ?? ''));
                $values['seo.local_business_opening_hours'] = trim((string)($data['local_business_opening_hours'] ?? ''));
                $values['seo.local_business_price_range'] = trim((string)($data['local_business_price_range'] ?? '$$'));
            }

            // Professional Photographer Schema
            $values['seo.photographer_job_title'] = trim((string)($data['photographer_job_title'] ?? 'Professional Photographer'));
            $values['seo.photographer_services'] = trim((string)($data['photographer_services'] ?? 'Professional Photography Services'));
            $values['seo.photographer_area_served'] = trim((string)($data['photographer_area_served'] ?? ''));
            $values['seo.photographer_same_as'] = trim((string)($data['photographer_same_as'] ?? ''));

            // Technical SEO
            $values['seo.robots_default'] = trim((string)($data['robots_default'] ?? 'index,follow'));
            $values['seo.canonical_base_url'] = rtrim($canonical, '/');
            $values['seo.sitemap_enabled'] = isset($data['sitemap_enabled']) ? 'true' : 'false';
            $values['seo.analytics_gtag'] = trim((string)($data['analytics_gtag'] ?? ''));
            $values['seo.analytics_gtm'] = trim((string)($data['analytics_gtm'] ?? ''));
            $values['seo.google_verification'] = trim((string)($data['google_verification'] ?? ''));
            $values['seo.bing_verification'] = trim((string)($data['bing_verification'] ?? ''));

            // Image SEO
            $values['seo.image_alt_auto'] = isset($data['image_alt_auto']) ? 'true' : 'false';
            $values['seo.image_copyright_notice'] = trim((string)($data['image_copyright_notice'] ?? ''));
            $values['seo.image_license_url'] = trim((string)($data['image_license_url'] ?? ''));
            $values['seo.image_acquire_license_page'] = trim((string)($data['image_acquire_license_page'] ?? ''));
            $values['seo.expose_gps'] = isset($data['expose_gps']) ? 'true' : 'false';

            // Performance & Crawling
            $values['seo.preload_critical_images'] = isset($data['preload_critical_images']) ? 'true' : 'false';
            $values['seo.lazy_load_images'] = isset($data['lazy_load_images']) ? 'true' : 'false';
            $svc->setMany($values);
            // Cached pages may include social metadata, location information and robots directives.
            (new \App\Services\PageCacheService($svc, $this->db))->clearAll();

            $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.settings_saved')];

        } catch (\Throwable $e) {
            Logger::error('SeoController::save error', ['error' => $e->getMessage()], 'admin');
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.error_saving') . ': ' . $e->getMessage()];
        }

        return $response->withHeader('Location', $this->redirect('/admin/seo'))->withStatus(302);
    }

    private static function isCanonicalBase(string $url): bool
    {
        // FILTER_VALIDATE_URL knows ASCII hosts only, but https://città.it is a real address.
        $url = (string)preg_replace('~^(https?://)(?=[^/:?#@]*[^\x00-\x7F])[\p{L}\p{M}\p{N}-]+(?:\.[\p{L}\p{M}\p{N}-]+)+(?=[/:?#]|$)~iu', '$1idn.example', $url);
        $parts = parse_url($url);
        return is_array($parts) && isset($parts['host']) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts));
    }

    public function generateSitemap(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/seo'))->withStatus(302);
        }

        try {
            // Get base URL from settings or auto-detect
            $svc = new SettingsService($this->db);
            $canonicalUrl = trim((string)$svc->get('seo.canonical_base_url', ''));
            if ($canonicalUrl !== '' && !self::isCanonicalBase($canonicalUrl)) {
                $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.workspace.canonical')];
                return $response->withHeader('Location', $this->redirect('/admin/seo#preferences-technical'))->withStatus(302);
            }
            $baseUrl = $canonicalUrl !== '' ? rtrim($canonicalUrl, '/') : BaseUrlService::getCurrentBaseUrl();

            // Get public path
            $publicPath = dirname(__DIR__, 3) . '/public';

            // Use SitemapService to generate sitemap
            $sitemapService = new SitemapService($this->db, $baseUrl, $publicPath);
            $result = $sitemapService->generate();

            if ($result['success']) {
                $_SESSION['flash'][] = ['type' => 'success', 'message' => $result['message']];
            } else {
                $_SESSION['flash'][] = ['type' => 'danger', 'message' => $result['error']];
            }

        } catch (\Throwable $e) {
            Logger::error('SeoController::generateSitemap error', ['error' => $e->getMessage()], 'admin');
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.error_generic') . ': ' . $e->getMessage()];
        }

        return $response->withHeader('Location', $this->redirect('/admin/seo'))->withStatus(302);
    }
}
