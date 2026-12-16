<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\SettingsService;
use App\Support\Database;
use App\Support\Hooks;
use App\Support\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

class SettingsController extends BaseController
{
    public function __construct(private readonly Database $db, private readonly Twig $view)
    {
        parent::__construct();
    }

    public function show(Request $request, Response $response): Response
    {
        $svc = new SettingsService($this->db);
        $settings = $svc->all();

        // Load templates for dropdown (core + custom)
        $templates = [];
        try {
            $templates = (new \App\Services\TemplateService($this->db))->getGalleryTemplatesForDropdown();
        } catch (\Throwable $e) {
            // Templates table doesn't exist yet
        }

        // Custom album page templates (from plugins)
        $albumPageTemplates = $this->getPluginAlbumPageTemplates();

        // Check if maintenance-mode plugin is active
        $maintenancePluginActive = false;
        try {
            $stmt = $this->db->pdo()->prepare('SELECT is_active FROM plugin_status WHERE slug = ? AND is_installed = 1');
            $stmt->execute(['maintenance-mode']);
            $pluginStatus = $stmt->fetch(\PDO::FETCH_ASSOC);
            $maintenancePluginActive = $pluginStatus && $pluginStatus['is_active'];
        } catch (\Throwable) {
            // Plugin table doesn't exist yet
        }

        // Check compression availability. Apache's own modules count too:
        // CompressionMiddleware defers to them when they are loaded.
        $apacheModules = function_exists('apache_get_modules') ? apache_get_modules() : [];
        $compressionAvailability = [
            'brotli' => function_exists('brotli_compress') || in_array('mod_brotli', $apacheModules, true),
            'gzip' => function_exists('gzencode') || in_array('mod_deflate', $apacheModules, true),
            'server' => in_array('mod_brotli', $apacheModules, true) || in_array('mod_deflate', $apacheModules, true),
            'deflate' => function_exists('gzdeflate'),
            'zlib' => extension_loaded('zlib')
        ];

        return $this->view->render($response, 'admin/settings.twig', [
            'settings' => $settings,
            'templates' => $templates,
            'album_page_templates' => $albumPageTemplates,
            'maintenancePluginActive' => $maintenancePluginActive,
            'compressionAvailability' => $compressionAvailability,
            'csrf' => $_SESSION['csrf'] ?? '',
        ]);
    }

    public function showBranding(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/branding.twig', [
            'settings' => (new SettingsService($this->db))->all(),
            'csrf' => $_SESSION['csrf'] ?? '',
        ]);
    }

    public function saveBranding(Request $request, Response $response): Response
    {
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $this->brandingSaveResponse($request, $response);
        }
        $lock = @fopen(dirname(__DIR__, 3) . '/storage/tmp/favicon-source.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) {
                fclose($lock);
            }
            $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.flash.favicon_failed')];
            return $this->brandingSaveResponse($request, $response);
        }

        $svc = new SettingsService($this->db);
        try {
            $svc->setMany($this->brandingChanges((array) $request->getParsedBody()));
            $this->refreshBrandingFavicons($svc);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->clearPageCache($svc);
        $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.settings_saved')];
        return $this->brandingSaveResponse($request, $response, true);
    }

    private function brandingSaveResponse(Request $request, Response $response, bool $saved = false): Response
    {
        $location = $this->redirect('/admin/branding') . ($saved ? '?saved=1' : '');
        if ($request->getHeaderLine('Accept') === 'application/json') {
            $response->getBody()->write(json_encode(['redirect' => $location], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json');
        }
        return $response->withHeader('Location', $location)->withStatus(302);
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private function brandingChanges(array $data): array
    {
        $changes = [];
        foreach (['site_logo' => 'site.logo', 'site_logo_dark' => 'site.logo_dark', 'favicon_source' => 'site.favicon_source', 'favicon_source_dark' => 'site.favicon_source_dark'] as $field => $key) {
            if (array_key_exists($field, $data)) {
                $changes[$key] = trim((string) $data[$field]) ?: null;
            }
        }
        if (array_key_exists('logo_type', $data)) {
            $changes['site.logo_type'] = in_array($data['logo_type'], ['text', 'image'], true) ? $data['logo_type'] : 'text';
        }
        if (array_key_exists('logo_max_width', $data)) {
            $changes['site.logo_max_width'] = max(0, min(960, (int) $data['logo_max_width']));
            // Responsive copies follow the logos being saved (or the stored
            // ones when this form did not post them).
            $svc = new SettingsService($this->db);
            $logoVariants = new \App\Services\SiteLogoVariants();
            foreach (['site.logo', 'site.logo_dark'] as $key) {
                $path = array_key_exists($key, $changes) ? $changes[$key] : $svc->get($key);
                $changes[$key . '_variants'] = $logoVariants->generate(is_string($path) ? $path : null);
            }
        }
        return $changes;
    }

    public function save(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/settings'))->withStatus(302);
        }

        $data = (array)$request->getParsedBody();
        $svc = new SettingsService($this->db);
        $changes = [];

        // formats
        $formats = [
            'avif' => isset($data['fmt_avif']),
            'webp' => isset($data['fmt_webp']),
            'jpg'  => isset($data['fmt_jpg']),
            'jxl'  => isset($data['fmt_jxl']), // #109 — emitted only when the build can write JPEG-XL
        ];
        // Invariant: never persist an all-disabled set. With every format off,
        // generateVariantsForImage() skips all encodes and NO variant can ever be
        // produced, so every missing variant (sm/md/lg/xl/xxl) 404s site-wide.
        // jpg is the universal <img> fallback, so it is the format forced back on.
        // Toggling jpg off while avif/webp stay enabled remains allowed.
        if (!$formats['avif'] && !$formats['webp'] && !$formats['jpg']) {
            $formats['jpg'] = true;
        }
        $quality = [
            'avif' => max(1, min(100, (int)($data['q_avif'] ?? 50))),
            'webp' => max(1, min(100, (int)($data['q_webp'] ?? 75))),
            'jpg'  => max(1, min(100, (int)($data['q_jpg'] ?? 85))),
            'jxl'  => max(1, min(100, (int)($data['q_jxl'] ?? 60))),
        ];
        $preview = [
            'width' => max(64, (int)($data['preview_w'] ?? 480)),
            'height' => null,
        ];
        $variantsAsync = isset($data['variants_async']);

        // breakpoints from individual fields (improved UI)
        $breakpoints = [
            'sm' => max(100, min(2000, (int)($data['bp_sm'] ?? 400))),
            'md' => max(100, min(2000, (int)($data['bp_md'] ?? 800))),
            'lg' => max(100, min(3000, (int)($data['bp_lg'] ?? 1200))),
            'xl' => max(100, min(4000, (int)($data['bp_xl'] ?? 1600))),
            'xxl' => max(100, min(5000, (int)($data['bp_xxl'] ?? 2000))),
        ];

        // Validate ascending order (sm < md < lg < xl < xxl)
        if ($breakpoints['sm'] >= $breakpoints['md'] ||
            $breakpoints['md'] >= $breakpoints['lg'] ||
            $breakpoints['lg'] >= $breakpoints['xl'] ||
            $breakpoints['xl'] >= $breakpoints['xxl']) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.breakpoints_ascending_order')];
            return $response->withHeader('Location', $this->redirect('/admin/settings'))->withStatus(302);
        }

        // default template - handle both empty string and actual values
        $defaultTemplateId = null;
        if (isset($data['default_template_id']) && $data['default_template_id'] !== '' && $data['default_template_id'] !== '0') {
            $defaultTemplateId = (int)$data['default_template_id'];
        }

        // Site settings
        $siteSettings = [
            'title' => trim((string)($data['site_title'] ?? '')),
            'description' => trim((string)($data['site_description'] ?? '')),
            'copyright' => trim((string)($data['site_copyright'] ?? '')),
            'email' => trim((string)($data['site_email'] ?? ''))
        ];

        $paginationLimit = max(1, min(100, (int)($data['pagination_limit'] ?? 12)));
        $disableRightClick = isset($data['disable_right_click']);

        // Lightbox settings
        $showExif = isset($data['show_exif_lightbox']);

        // Save all settings
        $changes['image.formats'] = $formats;
        $changes['image.quality'] = $quality;
        $changes['image.preview'] = $preview;
        $changes['image.breakpoints'] = $breakpoints;
        $changes['image.variants_async'] = $variantsAsync;
        $changes['lightbox.show_exif'] = $showExif;

        $galleryPageTemplate = (string)($data['gallery_page_template'] ?? 'classic');
        $allowedPageTemplates = array_merge(
            ['classic', 'hero', 'magazine'],
            array_values(array_filter(array_map(
                static fn (array $template) => is_string($template['value'] ?? null) ? $template['value'] : null,
                $this->getPluginAlbumPageTemplates()
            )))
        );
        if (!in_array($galleryPageTemplate, $allowedPageTemplates, true)) {
            $galleryPageTemplate = 'classic';
        }
        $changes['gallery.page_template'] = $galleryPageTemplate;

        $changes['gallery.default_template_id'] = $defaultTemplateId;
        $changes['site.title'] = $siteSettings['title'];
        // Old settings forms may still submit branding fields. Missing fields
        // must never reset the values now owned by the Appearance page.
        $changes = array_replace($changes, $this->brandingChanges($data));

        $changes['site.description'] = $siteSettings['description'];
        $changes['site.copyright'] = $siteSettings['copyright'];
        $changes['site.email'] = $siteSettings['email'];

        // Date format setting
        $dateFormat = in_array($data['date_format'] ?? 'Y-m-d', ['Y-m-d', 'd-m-Y'], true)
            ? $data['date_format']
            : 'Y-m-d';
        $changes['date.format'] = $dateFormat;

        // Site language setting
        $siteLanguage = preg_replace('/[^a-z0-9_-]/i', '', (string)($data['site_language'] ?? 'en')) ?: 'en';
        $changes['site.language'] = $siteLanguage;

        // reCAPTCHA settings
        $recaptchaSiteKey = trim((string)($data['recaptcha_site_key'] ?? ''));
        $recaptchaSecretKey = trim((string)($data['recaptcha_secret_key'] ?? ''));
        $recaptchaEnabled = isset($data['recaptcha_enabled']);

        // Validate reCAPTCHA key format (alphanumeric, underscore, hyphen only)
        $recaptchaKeyPattern = '/^[A-Za-z0-9_-]+$/';
        if ($recaptchaSiteKey !== '' && !preg_match($recaptchaKeyPattern, $recaptchaSiteKey)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.recaptcha_site_key_invalid')];
            $recaptchaSiteKey = ''; // Reject invalid key
        }
        if ($recaptchaSecretKey !== '' && !preg_match($recaptchaKeyPattern, $recaptchaSecretKey)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.recaptcha_secret_key_invalid')];
            $recaptchaSecretKey = ''; // Reject invalid key
        }

        // Get existing keys to check if they're set
        $existingSiteKey = (string)$svc->get('recaptcha.site_key', '');
        $existingSecretKey = (string)$svc->get('recaptcha.secret_key', '');

        // Determine final keys (new value or existing)
        $finalSiteKey = $recaptchaSiteKey !== '' ? $recaptchaSiteKey : $existingSiteKey;
        $finalSecretKey = $recaptchaSecretKey !== '' ? $recaptchaSecretKey : $existingSecretKey;

        // Validate: cannot enable reCAPTCHA without both keys
        if ($recaptchaEnabled && ($finalSiteKey === '' || $finalSecretKey === '')) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.recaptcha_keys_required')];
            $recaptchaEnabled = false;
        }

        $changes['recaptcha.site_key'] = $finalSiteKey;
        // Only update secret key if a new value is provided (never expose existing key to client)
        if ($recaptchaSecretKey !== '') {
            $changes['recaptcha.secret_key'] = $recaptchaSecretKey;
        }
        $changes['recaptcha.enabled'] = $recaptchaEnabled;

        $changes['pagination.limit'] = $paginationLimit;
        $changes['admin.debug_logs'] = isset($data['admin_debug_logs']);
        $changes['frontend.disable_right_click'] = $disableRightClick;
        $changes['frontend.dark_mode'] = isset($data['dark_mode']);
        // Unchecked checkboxes are not posted, so absence means "disabled" (same pattern as dark_mode).
        $changes['frontend.allow_theme_toggle'] = isset($data['allow_theme_toggle']);

        // PWA settings
        $pwaThemeColor = trim((string)($data['pwa_theme_color'] ?? '#ffffff'));
        $pwaBackgroundColor = trim((string)($data['pwa_background_color'] ?? '#ffffff'));
        // Validate color format (hex color)
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $pwaThemeColor)) {
            $pwaThemeColor = '#ffffff';
        }
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $pwaBackgroundColor)) {
            $pwaBackgroundColor = '#ffffff';
        }
        $changes['pwa.theme_color'] = $pwaThemeColor;
        $changes['pwa.background_color'] = $pwaBackgroundColor;

        // Custom CSS - sanitize with maximum security
        $customCss = '';
        if (isset($data['custom_css'])) {
            $customCss = (string)$data['custom_css'];

            // 1. Limit length to 50,000 characters
            if (strlen($customCss) > 50000) {
                $customCss = substr($customCss, 0, 50000);
            }

            // 2. Strip all HTML tags (removes <script>, <style>, etc.)
            $customCss = strip_tags($customCss);

            // 3. Remove HTML comments
            $customCss = preg_replace('/<!--.*?-->/s', '', $customCss);

            // 4. Security: Remove javascript: protocol and data: URIs in url()
            $customCss = preg_replace('/url\s*\(\s*[\'"]?\s*(?:javascript|data):/i', 'url(#blocked:', (string) $customCss);

            // 5. Remove @import rules (can be used to load external malicious CSS)
            $customCss = preg_replace('/@import\s+(?:url\s*\()?[^;]+;/i', '/* @import blocked */', (string) $customCss);

            // 6. Remove expression() (old IE CSS expressions - potential XSS)
            $customCss = preg_replace('/expression\s*\(/i', '/* expression blocked */ (', (string) $customCss);

            // 7. Remove behavior: property (IE-specific, can execute scripts)
            $customCss = preg_replace('/behavior\s*:\s*url\s*\([^)]+\)/i', '/* behavior blocked */', (string) $customCss);

            // 8. Trim whitespace
            $customCss = trim((string) $customCss);
        }

        $changes['frontend.custom_css'] = $customCss;
        $changes['navigation.show_tags_in_header'] = isset($data['show_tags_in_header']);
        $changes['privacy.nsfw_global_warning'] = isset($data['nsfw_global_warning']);

        // Performance & Cache settings
        $changes['performance.compression_enabled'] = isset($data['compression_enabled']);
        $compressionType = in_array($data['compression_type'] ?? 'auto', ['auto', 'brotli', 'gzip'], true)
            ? $data['compression_type']
            : 'auto';
        $changes['performance.compression_type'] = $compressionType;
        $compressionLevel = max(0, min(11, (int)($data['compression_level'] ?? 6)));
        $changes['performance.compression_level'] = $compressionLevel;
        $changes['performance.cache_enabled'] = isset($data['cache_enabled']);
        $staticCacheMaxAge = max(0, (int)($data['static_cache_max_age'] ?? 31536000));
        $changes['performance.static_cache_max_age'] = $staticCacheMaxAge;
        $mediaCacheMaxAge = max(0, (int)($data['media_cache_max_age'] ?? 86400));
        $changes['performance.media_cache_max_age'] = $mediaCacheMaxAge;
        $htmlCacheMaxAge = max(0, (int)($data['html_cache_max_age'] ?? 3600));
        $changes['performance.html_cache_max_age'] = $htmlCacheMaxAge;

        // Maintenance Mode settings (dot notation for consistency). The section
        // is only rendered while the plugin is active: without it the form
        // carries none of these fields, and saving anything else must not
        // blank the stored title/message or switch the options off.
        if (array_key_exists('maintenance_title', $data)) {
            $changes['maintenance.enabled'] = isset($data['maintenance_enabled']);
            $changes['maintenance.title'] = trim((string)$data['maintenance_title']);
            $changes['maintenance.message'] = trim((string)($data['maintenance_message'] ?? ''));
            $changes['maintenance.show_logo'] = isset($data['maintenance_show_logo']);
            $changes['maintenance.show_admin_login'] = isset($data['maintenance_show_admin_login']);
            $changes['maintenance.show_countdown'] = isset($data['maintenance_show_countdown']);
        }

        $svc->setMany($changes);

        // Page cache entries bake settings in: an album entry stores the resolved
        // page template file (gallery.page_template), the default gallery template
        // settings (gallery.default_template_id) and the share-button list; the
        // home entry stores the album list sized by pagination.limit. Without this
        // a saved setting only showed up after the 24h cache TTL.
        $this->clearPageCache($svc);

        $_SESSION['flash'][] = ['type' => 'success','message' => trans('admin.flash.settings_saved')];
        return $response->withHeader('Location', $this->redirect('/admin/settings') . '?saved=1')->withStatus(302);
    }

    public function generateImages(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            if ($this->isAjaxRequest($request)) {
                return $this->csrfErrorJson($response);
            }
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/settings'))->withStatus(302);
        }

        try {
            $consolePath = dirname(__DIR__, 3) . '/bin/console';
            if (!is_file($consolePath)) {
                throw new \RuntimeException('Console script not found');
            }
            if (!is_readable($consolePath)) {
                throw new \RuntimeException('Console script not readable');
            }

            // Confine the executable to the application's own bin/console: resolve
            // the real path and require it to live under the app root. Combined
            // with escapeshellarg() on every dynamic part and a fixed argument
            // list (no user input reaches the command), this rules out injection.
            $appRoot = dirname(__DIR__, 3);
            $consoleReal = realpath($consolePath);
            if ($consoleReal === false || !str_starts_with($consoleReal, $appRoot . DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException('Console script path invalid');
            }
            // Run the command in the background to prevent timeouts. All parts are
            // constant or escaped; the only variable is the validated app path.
            // Log to a single app-private, reused file under storage/logs rather
            // than a per-run tempnam(): a tempnam() in the shared temp dir
            // accumulated one file per invocation, while a fixed name in the
            // shared temp dir risked symlink/clobber. An app-owned directory
            // (not world-writable, not shared) avoids both — the file is reused
            // (no accumulation) and the path is not attacker-influenced.
            $logDir = $appRoot . '/storage/logs';
            if (!is_dir($logDir) && !@mkdir($logDir, 0775, true) && !is_dir($logDir)) {
                throw new \RuntimeException('Unable to create log directory');
            }
            $logPath = $logDir . '/image_generation.log';
            // A run is already going: tell the admin instead of starting a
            // child that would only bail out. Checked before the log is
            // touched, so the running job's log stays intact.
            if (\App\Tasks\ImagesGenerateCommand::isRunning()) {
                if ($this->isAjaxRequest($request)) {
                    $payload = json_encode([
                        'success' => false,
                        'error' => trans('admin.flash.image_generation_running'),
                    ]);
                    $response->getBody()->write($payload !== false ? $payload : '{"success":false}');
                    // 200 so the settings page shows this message rather than a bare HTTP error.
                    return $response->withHeader('Content-Type', 'application/json');
                }
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.flash.image_generation_running')];
                return $response->withHeader('Location', $this->redirect('/admin/settings'))->withStatus(302);
            }
            // Append, never truncate here: if a second run slips past the
            // check above, its refusal note is appended to the running job's
            // log. The child empties the log itself once it holds the lock.
            $replaceExisting = ((array) $request->getParsedBody())['replace_existing'] ?? '';
            $phpCli = PHP_BINDIR . '/php';
            $phpCli = is_executable($phpCli) ? $phpCli : 'php';
            $cmd = 'nohup ' . escapeshellarg($phpCli) . ' ' . escapeshellarg($consoleReal)
                . ($replaceExisting === '1' ? ' images:generate' : ' images:generate --missing')
                . ' --reset-log=' . escapeshellarg($logPath)
                . ' >> ' . escapeshellarg($logPath) . ' 2>&1 &';
            // nosemgrep: reviewed — every command part is escaped (escapeshellarg)
            // and the only variable is the app's own bin/console path, validated
            // with realpath() to live under the app root. No user input reaches
            // the command, so injection is not possible. (Same pattern as
            // CommandsController, which is likewise annotated.)
            exec($cmd); // nosemgrep

            if ($this->isAjaxRequest($request)) {
                $payload = json_encode([
                    'success' => true,
                    'message' => trans('admin.flash.image_generation_started')
                ]);
                $response->getBody()->write($payload !== false ? $payload : '{"success":true}');
                return $response->withHeader('Content-Type', 'application/json');
            }

            $_SESSION['flash'][] = [
                'type' => 'info',
                'message' => trans('admin.flash.image_generation_started')
            ];

        } catch (\Throwable $e) {
            Logger::error('Error starting image variant generation', [
                'error' => $e->getMessage(),
            ], 'images');

            if ($this->isAjaxRequest($request)) {
                $payload = json_encode([
                    'success' => false,
                    'error' => trans('admin.flash.generation_failed'),
                ]);
                $response->getBody()->write($payload !== false ? $payload : '{"success":false}');
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }

            $_SESSION['flash'][] = [
                'type' => 'danger',
                'message' => trans('admin.flash.generation_failed')
            ];
        }

        return $response->withHeader('Location', $this->redirect('/admin/settings'))->withStatus(302);
    }

    public function updateLensfun(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            if ($this->isAjaxRequest($request)) {
                return $this->csrfErrorJson($response);
            }
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/settings'))->withStatus(302);
        }

        try {
            $lensfun = new \App\Services\LensfunService();

            // Download XML files from GitHub
            $dataDir = dirname(__DIR__, 3) . '/storage/lensfun';
            if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true)) {
                throw new \RuntimeException('Failed to create lensfun directory');
            }

            $xmlFiles = [
                '6x6', 'actioncams',
                'compact-canon', 'compact-casio', 'compact-fujifilm', 'compact-kodak',
                'compact-konica-minolta', 'compact-leica', 'compact-nikon', 'compact-olympus',
                'compact-panasonic', 'compact-pentax', 'compact-ricoh', 'compact-samsung',
                'compact-sigma', 'compact-sony',
                'contax', 'generic',
                'mil-canon', 'mil-fujifilm', 'mil-leica', 'mil-nikon', 'mil-olympus',
                'mil-panasonic', 'mil-pentax', 'mil-samsung', 'mil-sigma', 'mil-sony', 'mil-yongnuo',
                'misc', 'om-system',
                'rf-canon', 'rf-contax', 'rf-fujifilm', 'rf-leica', 'rf-minolta',
                'rf-nikon', 'rf-olympus', 'rf-voigtlander',
                'slr-canon', 'slr-contax', 'slr-fujifilm', 'slr-hasselblad', 'slr-konica-minolta',
                'slr-mamiya', 'slr-minolta', 'slr-nikon', 'slr-olympus', 'slr-panasonic',
                'slr-pentax', 'slr-samsung', 'slr-sigma', 'slr-sony'
            ];

            $baseUrl = 'https://raw.githubusercontent.com/lensfun/lensfun/master/data/db/';
            $downloaded = 0;
            $errors = [];

            foreach ($xmlFiles as $file) {
                $url = $baseUrl . $file . '.xml';
                $localPath = $dataDir . '/' . $file . '.xml';

                // Try file_get_contents first, then cURL as fallback
                $content = $this->downloadUrl($url);

                if ($content !== false) {
                    if (@file_put_contents($localPath, $content)) {
                        $downloaded++;
                    } else {
                        $errors[] = "Failed to write: {$file}.xml";
                    }
                } else {
                    $errors[] = "Failed to download: {$file}.xml";
                }
            }

            // Log any errors but continue if at least some files downloaded
            if ($errors !== []) {
                Logger::warning('Lensfun download issues', ['errors' => array_slice($errors, 0, 5), 'total_errors' => count($errors)], 'app');
            }

            if ($downloaded === 0) {
                throw new \RuntimeException('No files could be downloaded. Check allow_url_fopen or cURL extension.');
            }

            // Rebuild cache
            $stats = $lensfun->rebuildCache();

            $result = [
                'success' => true,
                'message' => trans('admin.flash.lensfun_updated'),
                'files' => $downloaded,
                'cameras' => $stats['cameras'],
                'lenses' => $stats['lenses'],
            ];

            if ($this->isAjaxRequest($request)) {
                $payload = json_encode($result);
                $response->getBody()->write($payload !== false ? $payload : '{"success":true}');
                return $response->withHeader('Content-Type', 'application/json');
            }

            $_SESSION['flash'][] = [
                'type' => 'success',
                'message' => trans('admin.flash.lensfun_updated') . " ({$stats['cameras']} cameras, {$stats['lenses']} lenses)"
            ];

        } catch (\Throwable $e) {
            Logger::error('Error updating Lensfun database', ['error' => $e->getMessage()], 'app');

            if ($this->isAjaxRequest($request)) {
                $payload = json_encode(['success' => false, 'error' => $e->getMessage()]);
                $response->getBody()->write($payload !== false ? $payload : '{"success":false}');
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }

            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.lensfun_failed') . ': ' . $e->getMessage()];
        }

        return $response->withHeader('Location', $this->redirect('/admin/settings'))->withStatus(302);
    }

    /**
     * Download URL content with file_get_contents or cURL fallback.
     * Tries with SSL verification first, then without if it fails (common on shared hosting).
     */
    private function downloadUrl(string $url): string|false
    {
        // Try file_get_contents first (if allow_url_fopen is enabled)
        if (ini_get('allow_url_fopen')) {
            // First attempt with SSL verification
            $context = stream_context_create([
                'http' => [
                    'timeout' => 30,
                    'user_agent' => 'Cimaise/1.0',
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $content = @file_get_contents($url, false, $context);
            if ($content !== false) {
                return $content;
            }
            // No insecure fallback: a failed TLS verification must abort, not retry
            // with peer verification disabled (that would allow MITM of the XML).
        }

        // Fallback to cURL
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_USERAGENT => 'Cimaise/1.0',
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $content = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($content !== false && $httpCode === 200) {
                return $content;
            }

            // No insecure fallback: a TLS failure aborts rather than retrying with
            // peer verification disabled (fix the CA bundle instead).

            if ($error) {
                Logger::warning('cURL download failed', ['url' => $url, 'error' => $error, 'http_code' => $httpCode], 'app');
            }
        }

        // Log diagnostic info if all methods failed
        Logger::error('All download methods failed', [
            'url' => $url,
            'allow_url_fopen' => ini_get('allow_url_fopen') ? 'enabled' : 'disabled',
            'curl_available' => function_exists('curl_init') ? 'yes' : 'no',
        ], 'app');

        return false;
    }

    public function generateFavicons(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/branding'))->withStatus(302);
        }

        try {
            // Get logo path from settings
            $svc = new SettingsService($this->db);
            $logoPath = (string)$svc->get('site.logo', '');

            if ($logoPath === '') {
                $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.logo_required_for_favicon')];
                return $response->withHeader('Location', $this->redirect('/admin/branding'))->withStatus(302);
            }

            // Convert relative path to absolute path
            $publicPath = dirname(__DIR__, 3) . '/public';
            $absoluteLogoPath = $publicPath . $logoPath;

            if (!file_exists($absoluteLogoPath)) {
                Logger::warning('Logo file missing during favicon generation', [
                    'logoPath' => $logoPath,
                    'absoluteLogoPath' => $absoluteLogoPath,
                ], 'favicon');
                $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.logo_not_found')];
                return $response->withHeader('Location', $this->redirect('/admin/branding'))->withStatus(302);
            }

            // Validate file is readable
            if (!is_readable($absoluteLogoPath)) {
                Logger::warning('Logo file not readable during favicon generation', [
                    'logoPath' => $logoPath,
                    'absoluteLogoPath' => $absoluteLogoPath,
                ], 'favicon');
                $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.logo_not_readable')];
                return $response->withHeader('Location', $this->redirect('/admin/branding'))->withStatus(302);
            }

            // Validate MIME type
            $mimeType = mime_content_type($absoluteLogoPath);
            if (!$mimeType || !str_starts_with($mimeType, 'image/')) {
                $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.logo_must_be_image')];
                return $response->withHeader('Location', $this->redirect('/admin/branding'))->withStatus(302);
            }

            // Generate favicons
            $faviconService = new \App\Services\FaviconService($publicPath);
            $result = $faviconService->generateFavicons($absoluteLogoPath);

            if ($result['success']) {
                $svc->set('pwa.existing_icons', []);
                $svc->set('site.favicon_light_revision', '');
                $this->clearPageCache($svc);
                $generatedCount = count($result['generated']);
                $message = str_replace('{count}', (string)$generatedCount, trans('admin.flash.favicon_success'));

                if (!empty($result['errors'])) {
                    $errorSuffix = str_replace('{errors}', implode(', ', $result['errors']), trans('admin.flash.favicon_error_suffix'));
                    $message .= '. ' . $errorSuffix;
                    $_SESSION['flash'][] = ['type' => 'warning', 'message' => $message];
                } else {
                    $_SESSION['flash'][] = ['type' => 'success', 'message' => $message];
                }
            } else {
                $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.favicon_failed')];
            }

        } catch (\Throwable $e) {
            Logger::error('Error generating favicons', [
                'error' => $e->getMessage(),
            ], 'favicon');
            $_SESSION['flash'][] = [
                'type' => 'danger',
                'message' => trans('admin.flash.favicon_failed')
            ];
        }

        return $response->withHeader('Location', $this->redirect('/admin/branding'))->withStatus(302);
    }

    /**
     * Upload an image for the custom favicon
     */
    public function uploadFaviconSource(Request $request, Response $response): Response
    {
        // CSRF check via header
        $csrfHeader = $request->getHeaderLine('X-CSRF-Token');
        $sessionCsrf = $_SESSION['csrf'] ?? '';
        if (empty($csrfHeader) || !hash_equals($sessionCsrf, $csrfHeader)) {
            $response->getBody()->write(json_encode(['error' => 'CSRF validation failed']));
            return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
        }

        $files = $request->getUploadedFiles();
        $file = $files['file'] ?? null;

        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            $response->getBody()->write(json_encode(['error' => 'No file uploaded or upload error']));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Validate MIME type
        $allowedMimes = ['image/png', 'image/jpeg', 'image/webp'];
        $stream = $file->getStream();
        $stream->rewind();
        $content = $stream->read(8192);
        // Release the upload handle before moving and re-encoding the file.
        $stream->close();

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->buffer($content);

        if (!in_array($mimeType, $allowedMimes, true)) {
            $response->getBody()->write(json_encode(['error' => 'Invalid file type. Use PNG, JPG, or WebP.']));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Determine extension. The upstream in_array() guard narrowed
        // $mimeType to png/jpeg/webp, so the remaining arm reduces to a
        // default → 'webp' branch.
        $ext = match ($mimeType) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => 'webp',
        };

        $publicPath = dirname(__DIR__, 3) . '/public';
        $dark = ($request->getQueryParams()['theme'] ?? null) === 'dark';
        $filename = 'favicon-source' . ($dark ? '-dark' : '');
        $relativePath = '/media/' . $filename . '.' . $ext;
        $absolutePath = $publicPath . $relativePath;

        // Validate on a temporary file in the same directory first: strip
        // EXIF/GPS/XMP (the file is served directly from /public) and enforce
        // the pixel cap. The previous source is removed only once the new one
        // is known good, so a rejected upload never leaves the setting
        // pointing at a deleted file.
        $tmpPath = $publicPath . '/media/.favicon-source-upload-' . bin2hex(random_bytes(8)) . '.' . $ext;
        try {
            $file->moveTo($tmpPath);
        } catch (\Throwable) {
            @unlink($tmpPath);
            $response->getBody()->write(json_encode(['error' => 'Failed to store the uploaded file.']));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }
        if (!\App\Support\ImageMetadataStripper::stripInPlace($tmpPath)) {
            @unlink($tmpPath);
            $response->getBody()->write(json_encode(['error' => 'Invalid image file or resolution too high.']));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Rename, setting update and cleanup run under one global lock: two
        // concurrent uploads in different formats could otherwise delete the
        // file the other one just saved and pointed the setting at.
        $lockDir = dirname(__DIR__, 3) . '/storage/tmp';
        $lock = @fopen($lockDir . '/favicon-source.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) {
                fclose($lock);
            }
            @unlink($tmpPath);
            $response->getBody()->write(json_encode(['error' => 'Failed to store the uploaded file.']));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }
        try {
            if (!@rename($tmpPath, $absolutePath)) {
                @unlink($tmpPath);
                $response->getBody()->write(json_encode(['error' => 'Failed to store the uploaded file.']));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }

            // Save setting
            $svc = new SettingsService($this->db);
            $svc->set($dark ? 'site.favicon_source_dark' : 'site.favicon_source', $relativePath);

            // Only now that the new source is in place and the setting points at
            // it, remove the other-format sources. The names come from a fixed
            // whitelist, but we still resolve the real path and require it to stay
            // inside /public before deleting (defence in depth against traversal).
            $publicReal = realpath($publicPath);
            foreach (['png', 'jpg', 'webp'] as $oldExt) {
                if ($oldExt === $ext) {
                    continue; // this is the file the rename above just replaced
                }
                $oldFile = realpath($publicPath . '/media/' . $filename . '.' . $oldExt);
                if ($oldFile === false || $publicReal === false) {
                    continue;
                }
                if (str_starts_with($oldFile, $publicReal . DIRECTORY_SEPARATOR) && is_file($oldFile)) {
                    // nosemgrep: path is realpath()-resolved and confined to /public,
                    // built from a fixed extension whitelist; no user input.
                    @unlink($oldFile); // nosemgrep
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $response->getBody()->write(json_encode([
            'ok' => true,
            'path' => $relativePath,
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Generate favicons from the custom favicon source
     */
    public function generateFaviconsFromSource(Request $request, Response $response): Response
    {
        // CSRF validation
        if (!$this->validateCsrf($request)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/branding'))->withStatus(302);
        }

        $svc = new SettingsService($this->db);
        $theme = ($request->getQueryParams()['theme'] ?? null) === 'dark' ? 'dark' : 'light';
        $key = $theme === 'dark' ? 'site.favicon_source_dark' : 'site.favicon_source';
        $source = (string) $svc->get($key, '');
        if ($source === '') {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.favicon_source_required')];
        } else {
            $this->generateThemedFavicon($svc, $source, $theme, true);
            $this->clearPageCache($svc);
        }

        return $response->withHeader('Location', $this->redirect('/admin/branding'))->withStatus(302);
    }

    private function refreshBrandingFavicons(SettingsService $settings): void
    {
        $light = (string) $settings->get('site.favicon_source', '');
        if ($light === '' && $settings->get('site.logo_type') === 'image') {
            $light = (string) $settings->get('site.logo', '');
        }

        if ($light !== '') {
            $this->generateThemedFavicon($settings, $light, 'light');
        } elseif ($settings->get('site.favicon_light_revision')) {
            // Replace old public icon sizes when removing a custom light icon.
            if ($this->generateThemedFavicon($settings, '/favicon-source.png', 'light')) {
                $settings->set('site.favicon_light_revision', '');
            }
        }

        $dark = (string) $settings->get('site.favicon_source_dark', '');
        if ($dark !== '') {
            $this->generateThemedFavicon($settings, $dark, 'dark');
        } elseif ($settings->get('site.favicon_dark_revision')) {
            $settings->set('site.favicon_dark_revision', '');
        }
    }

    private function generateThemedFavicon(SettingsService $settings, string $source, string $theme, bool $reportSuccess = false): bool
    {
        try {
            $publicPath = dirname(__DIR__, 3) . '/public';
            $absoluteSource = realpath($publicPath . $source);
            $publicRoot = realpath($publicPath);
            if ($absoluteSource === false || $publicRoot === false
                || !str_starts_with($absoluteSource, $publicRoot . DIRECTORY_SEPARATOR)
                || !is_file($absoluteSource)) {
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.flash.favicon_source_not_found')];
                return false;
            }
            if (!is_readable($absoluteSource)) {
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.flash.favicon_source_not_readable')];
                return false;
            }
            if (!str_starts_with(mime_content_type($absoluteSource) ?: '', 'image/')) {
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.flash.favicon_source_must_be_image')];
                return false;
            }

            $result = (new \App\Services\FaviconService($publicPath))->generateFavicons($absoluteSource, $theme);
            $file = 'media/favicon-' . $theme . '.png';
            if (!in_array($file, $result['generated'] ?? [], true)) {
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.flash.favicon_failed')];
                return false;
            }

            $settings->set('site.favicon_' . $theme . '_revision', hash_file('sha256', $publicPath . '/' . $file));
            if ($theme === 'light') {
                $settings->set('pwa.existing_icons', []);
            }
            if (!empty($result['errors'])) {
                $message = str_replace('{errors}', implode(', ', $result['errors']), trans('admin.flash.favicon_error_suffix'));
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => $message];
                return false;
            }
            if ($reportSuccess) {
                $message = str_replace('{count}', (string) count($result['generated']), trans('admin.flash.favicon_success'));
                $_SESSION['flash'][] = ['type' => 'success', 'message' => $message];
            }
            return true;
        } catch (\Throwable $e) {
            Logger::error('Error generating favicons from source', ['error' => $e->getMessage()], 'favicon');
            $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.flash.favicon_failed')];
            return false;
        }
    }

    /**
     * Invalidate every page_cache entry (home, galleries, albums, taxonomies).
     * Never blocks the save: a cache failure is logged, not surfaced.
     */
    private function clearPageCache(SettingsService $svc): void
    {
        try {
            (new \App\Services\PageCacheService($svc, $this->db))->clearAll();
        } catch (\Throwable $e) {
            Logger::warning('SettingsController: page cache invalidation failed', ['error' => $e->getMessage()], 'cache');
        }
    }

    /**
     * Load album page templates from plugins.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getPluginAlbumPageTemplates(): array
    {
        try {
            $templates = Hooks::applyFilter('available_album_page_templates', []);
            return is_array($templates) ? $templates : [];
        } catch (\Throwable $e) {
            Logger::warning('Failed to load plugin album page templates', [
                'error' => $e->getMessage(),
            ], 'plugins');
            return [];
        }
    }
}
