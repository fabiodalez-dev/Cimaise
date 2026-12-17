<?php
declare(strict_types=1);

/**
 * Plugin Name: Maintenance Mode
 * Description: Put your site under construction with a beautiful maintenance page. Only admins can access the site.
 * Version: 1.0.0
 * Author: Cimaise Team
 * License: MIT
 */

use App\Support\Hooks;

// Prevent direct access
if (!defined('CIMAISE_VERSION')) {
    define('CIMAISE_VERSION', '1.0.0');
}

/**
 * Maintenance Mode Plugin
 *
 * Features:
 * - Block all frontend access when enabled
 * - Allow admin login page access
 * - Show beautiful maintenance page
 * - Send a noindex header on every page during maintenance
 * - Use site logo and name for branding
 */
class MaintenanceModePlugin
{
    private const PLUGIN_NAME = 'maintenance-mode';
    private const VERSION = '1.0.0';

    /**
     * Settings keys used by this plugin (dot notation for consistency)
     * Shared constant to avoid divergence between install/uninstall/config
     */
    public const SETTINGS_KEYS = [
        'maintenance.enabled',
        'maintenance.title',
        'maintenance.message',
        'maintenance.show_logo',
        'maintenance.show_admin_login',
        'maintenance.show_countdown',
    ];

    /**
     * Default values for settings
     */
    public const SETTINGS_DEFAULTS = [
        'maintenance.enabled' => false,
        'maintenance.title' => '',
        'maintenance.message' => 'We are currently working on some improvements. Please check back soon!',
        'maintenance.show_logo' => true,
        'maintenance.show_admin_login' => true,
        'maintenance.show_countdown' => true,
    ];

    public function __construct()
    {
        $this->init();
    }

    /**
     * Initialize plugin hooks
     */
    public function init(): void
    {
        // Add noindex header when maintenance mode is on
        Hooks::addAction('cimaise_init', [$this, 'addNoindexHeader'], 5, self::PLUGIN_NAME);
    }

    /**
     * Hook: cimaise_init (action)
     * Add X-Robots-Tag header when maintenance is enabled
     */
    public function addNoindexHeader($db, $pluginManager): void
    {
        if ($this->isMaintenanceEnabled()) {
            header('X-Robots-Tag: noindex, nofollow', true);
        }
    }

    /**
     * Check if maintenance mode is enabled via settings
     * Note: Uses global $container as hooks don't inject dependencies
     */
    private function isMaintenanceEnabled(): bool
    {
        global $container;
        if (!isset($container['db']) || !$container['db']) {
            return false;
        }

        try {
            $settingsService = new \App\Services\SettingsService($container['db']);
            return \App\Services\SettingsService::boolean($settingsService->get('maintenance.enabled', false));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Static method to check if current request should show maintenance page
     * Called from index.php before routing
     */
    public static function shouldShowMaintenancePage(\App\Support\Database $db): bool
    {
        try {
            $settingsService = new \App\Services\SettingsService($db);
            if (!\App\Services\SettingsService::boolean($settingsService->get('maintenance.enabled', false))) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }

        // Maintenance is on: from here any doubt keeps the site closed.
        try {
            // Check if user is logged in as admin
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }

            if (isset($_SESSION['admin_id']) && $_SESSION['admin_id'] > 0
                && (!class_exists(\App\Support\AdminSession::class) || \App\Support\AdminSession::isCurrent())) {
                return false; // Admins can access the site
            }

            return !self::isPathAllowed(\App\Support\RouterPath::fromServer($_SERVER));
        } catch (\Throwable $e) {
            error_log('Maintenance mode: request kept closed - ' . $e->getMessage());
            return true;
        }
    }

    /**
     * Paths anonymous visitors may reach during maintenance: the login pages
     * and the static assets the maintenance page itself uses.
     */
    private static function isPathAllowed(string $path): bool
    {
        return in_array($path, ['/login', '/admin/login', '/admin-login', '/admin/logout'], true)
            || preg_match('/\.(css|js|png|jpg|jpeg|gif|webp|avif|ico|svg|woff|woff2|ttf|otf|eot)$/iD', $path) === 1;
    }

    /**
     * Static method to get maintenance page configuration
     */
    public static function getMaintenanceConfig(\App\Support\Database $db): array
    {
        try {
            $settingsService = new \App\Services\SettingsService($db);

            $customTitle = trim((string)$settingsService->get('maintenance.title', self::SETTINGS_DEFAULTS['maintenance.title']));
            $siteTitle = $settingsService->get('site.title', 'Cimaise');
            $siteLanguage = $settingsService->get('site.language', 'en');

            return [
                'title' => $customTitle ?: $siteTitle,
                'has_custom_title' => $customTitle !== '',
                'message' => $settingsService->get('maintenance.message', self::SETTINGS_DEFAULTS['maintenance.message']),
                'show_logo' => \App\Services\SettingsService::boolean($settingsService->get('maintenance.show_logo', true), true),
                'show_admin_login' => \App\Services\SettingsService::boolean($settingsService->get('maintenance.show_admin_login', true), true),
                'show_countdown' => \App\Services\SettingsService::boolean($settingsService->get('maintenance.show_countdown', true), true),
                'site_title' => $siteTitle,
                'site_language' => $siteLanguage,
                'site_logo' => $settingsService->get('site.logo', null),
                'admin_login_text' => $siteLanguage === 'it' ? 'Accesso Admin' : 'Admin Login',
            ];
        } catch (\Throwable $e) {
            return [
                'title' => 'Site Under Construction',
                'has_custom_title' => false,
                'message' => self::SETTINGS_DEFAULTS['maintenance.message'],
                'show_logo' => false,
                'show_countdown' => true,
                'site_title' => 'Cimaise',
                'site_language' => 'en',
                'site_logo' => null,
                'admin_login_text' => 'Admin Login',
            ];
        }
    }
}

// Initialize plugin
new MaintenanceModePlugin();
