<?php
/**
 * Custom Templates Pro - Uninstallation Script
 *
 * Questo script viene eseguito quando il plugin viene disinstallato
 */

declare(strict_types=1);

use App\Support\Database;
use CustomTemplatesPro\Services\PluginTranslationService;

return function (Database $db): array {
    $translator = null;
    $trans = static function (string $key, string $fallback, array $params = []) use (&$translator): string {
        if ($translator instanceof PluginTranslationService) {
            return $translator->get($key, $params, $fallback);
        }
        return $fallback;
    };

    if (file_exists(__DIR__ . '/Services/PluginTranslationService.php')) {
        require_once __DIR__ . '/Services/PluginTranslationService.php';
        $translator = new PluginTranslationService();

        if (class_exists(\App\Services\SettingsService::class)) {
            try {
                $settings = new \App\Services\SettingsService($db);
                $adminLang = $settings->get('admin.language', 'en');
                $translator->setLanguage($adminLang);
            } catch (\Throwable $e) {
                // Fallback to default language
            }
        }
    }

    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                $remove($path . '/' . $entry);
            }
            @rmdir($path);
        } elseif (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    };

    try {
        require_once __DIR__ . '/Services/TemplateAssetPublisher.php';
        $assets = new \CustomTemplatesPro\Services\TemplateAssetPublisher(__DIR__);
        $delete = $db->pdo()->prepare('DELETE FROM custom_templates WHERE id = ?');

        // custom_templates is a table of the core schema: albums refer to it
        // and the admin reads it, so only its content goes. The templates
        // shipped with the plugin are switched off and kept for a reinstall.
        // A template whose files cannot be deleted keeps its record: the
        // plugin stays installed and uninstalling again completes the job.
        $left = [];
        foreach ($db->query('SELECT * FROM custom_templates')->fetchAll(\PDO::FETCH_ASSOC) as $template) {
            if (($template['plugin_slug'] ?? null) === 'custom-templates-pro') {
                continue;
            }
            $path = dirname((string) $template['twig_path']);
            if (preg_match('#^uploads/(galleries|albums|homepages)/[a-z0-9-]+$#D', $path) === 1) {
                $unpublished = $assets->unpublish($path);
                if ($unpublished) {
                    $remove(__DIR__ . '/' . $path);
                    clearstatcache();
                }
                if (!$unpublished || file_exists(__DIR__ . '/' . $path)) {
                    $left[] = (string) $template['slug'];
                    continue;
                }
            }
            $delete->execute([$template['id']]);
        }
        if ($left !== []) {
            throw new \RuntimeException('files not deleted: ' . implode(', ', $left));
        }
        $db->execute("UPDATE custom_templates SET is_active = 0 WHERE plugin_slug = 'custom-templates-pro'");

        error_log('Custom Templates Pro: Plugin uninstalled successfully');

        return [
            'success' => true,
            'message' => $trans(
                'ctp.uninstall.success',
                'Custom Templates Pro disinstallato con successo. Tutti i dati sono stati rimossi.'
            )
        ];

    } catch (\Throwable $e) {
        error_log('Custom Templates Pro uninstallation error: ' . $e->getMessage());

        return [
            'success' => false,
            'message' => $trans(
                'ctp.uninstall.error',
                'Errore durante la disinstallazione: ' . $e->getMessage(),
                ['error' => $e->getMessage()]
            )
        ];
    }
};
