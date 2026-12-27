<?php
declare(strict_types=1);

namespace CustomTemplatesPro\Services;

use App\Support\Database;
use PDO;

class TemplateIntegrationService
{
    private const CUSTOM_ID_OFFSET = 1000;
    private string $pluginDir;
    private PDO $pdo;
    private TemplateAssetPublisher $assets;

    public function __construct(Database|PDO $db)
    {
        $this->pluginDir = dirname(__DIR__);
        $this->pdo = $db instanceof Database ? $db->pdo() : $db;
        $this->assets = new TemplateAssetPublisher($this->pluginDir);
    }

    /**
     * Ottiene template custom per tipo (solo attivi)
     * @return list<array<string,mixed>>
     */
    public function getActiveTemplatesByType(string $type): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM custom_templates WHERE type = :type AND is_active = 1 ORDER BY name ASC'
        );
        $stmt->execute([':type' => $type]);
        $templates = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Decodifica metadata JSON
        foreach ($templates as &$template) {
            $template['metadata'] = $this->decodeJson($template['metadata'] ?? null, []);
        }

        return $templates;
    }

    /**
     * Converte template custom in formato compatibile con core (per gallerie)
     * @return list<array<string,mixed>>
     */
    public function getGalleryTemplatesForCore(): array
    {
        $customTemplates = $this->getActiveTemplatesByType('gallery');
        $coreFormatted = [];

        foreach ($customTemplates as $template) {
            $metadata = $template['metadata'];
            $cssPaths = $this->sanitizeAssetPaths(
                $this->decodeJson($template['css_paths'] ?? '[]', [])
            );
            $jsPaths = $this->sanitizeAssetPaths(
                $this->decodeJson($template['js_paths'] ?? '[]', [])
            );

            $coreFormatted[] = [
                'id' => self::CUSTOM_ID_OFFSET + (int)$template['id'], // Offset per evitare conflitti con template core
                'name' => $template['name'],
                'slug' => $template['slug'],
                'description' => $template['description'],
                'settings' => $metadata['settings'] ?? [],
                'libs' => $metadata['libraries'] ?? [],
                'is_custom' => true,
                'custom_id' => $template['id'],
                'twig_path' => $template['twig_path'],
                'css_paths' => $cssPaths,
                'js_paths' => $jsPaths,
                'preview_path' => $template['preview_path']
            ];
        }

        return $coreFormatted;
    }

    /**
     * Ottiene template homepage custom.
     *
     * template_file is the Twig file that renders the page, view_data what it
     * needs on top of the standard homepage variables.
     * @return list<array<string,mixed>>
     */
    public function getHomepageTemplatesForCore(): array
    {
        $customTemplates = $this->getActiveTemplatesByType('homepage');
        $coreFormatted = [];

        foreach ($customTemplates as $template) {
            $twig = $this->resolveTwigTemplatePath((string)$template['twig_path'], 'homepages');
            if ($twig === null) {
                continue;
            }
            $source = (string)file_get_contents($this->pluginDir . '/uploads/homepages/' . $twig);
            $coreFormatted[] = [
                'value' => 'custom_' . $template['slug'],
                'label' => $template['name'] . ' (Custom)',
                'description' => $template['description'],
                'custom_id' => $template['id'],
                'twig_path' => $template['twig_path'],
                'template_file' => '@custom-templates-pro/frontend/home.twig',
                'view_data' => ['custom_home' => [
                    'id' => self::CUSTOM_ID_OFFSET + (int)$template['id'],
                    'twig' => $twig,
                    'standalone' => preg_match('/\{%[-~]?\s*extends\b/', (string)preg_replace('/\{#.*?#\}/s', '', $source)) === 1,
                ]],
            ];
        }

        return $coreFormatted;
    }

    /**
     * Ottiene template pagina album custom
     * @return list<array<string,mixed>>
     */
    public function getAlbumPageTemplatesForCore(): array
    {
        $customTemplates = $this->getActiveTemplatesByType('album_page');
        $coreFormatted = [];

        foreach ($customTemplates as $template) {
            $metadata = $template['metadata'];
            $coreFormatted[] = [
                'value' => 'custom_' . $template['slug'],
                'label' => $template['name'] . ' (Custom)',
                'description' => $template['description'],
                'custom_id' => $template['id'],
                'twig_path' => $template['twig_path'],
                'settings' => $metadata['settings'] ?? []
            ];
        }

        return $coreFormatted;
    }

    /**
     * Ottiene il path Twig di un template custom gallery
     */
    public function getGalleryTemplatePath(int $templateId): ?string
    {
        // Rimuovi offset se presente
        $customId = $templateId >= self::CUSTOM_ID_OFFSET
            ? $templateId - self::CUSTOM_ID_OFFSET
            : $templateId;

        $stmt = $this->pdo->prepare(
            'SELECT twig_path FROM custom_templates WHERE id = :id AND type = :type AND is_active = 1'
        );
        $stmt->execute([':id' => $customId, ':type' => 'gallery']);
        $result = $stmt->fetchColumn();

        return $result ?: null;
    }

    /** Use the same version on the album page and on a live layout change. */
    public function assetUrl(string $path, string $basePath): string
    {
        $url = rtrim($basePath, '/') . '/plugins/custom-templates-pro/' . ltrim($path, '/');
        if ((str_starts_with($path, 'uploads/galleries/') || str_starts_with($path, 'uploads/albums/')) && !str_contains($path, '..')) {
            $file = $this->pluginDir . '/' . $path;
            if (is_file($file)) {
                $url .= '?v=' . filemtime($file);
            }
        }
        return $url;
    }

    /**
     * Carica assets CSS di un template
     */
    public function loadTemplateCSS(int $templateId, string $basePath = ''): string
    {
        $customId = $templateId >= self::CUSTOM_ID_OFFSET
            ? $templateId - self::CUSTOM_ID_OFFSET
            : $templateId;

        $stmt = $this->pdo->prepare(
            'SELECT css_paths, twig_path FROM custom_templates WHERE id = :id AND is_active = 1'
        );
        $stmt->execute([':id' => $customId]);
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$template) {
            return '';
        }
        // Also without CSS and JS: the template may use images of its own.
        $this->publishTemplate((string) $template['twig_path']);
        $cssPaths = $template['css_paths'];

        if (!$cssPaths) {
            return '';
        }

        $paths = $this->decodeJson($cssPaths, []);
        $output = '';

        foreach ($paths as $path) {
            $safePath = $this->validateAssetPath((string)$path);
            if ($safePath === null) {
                continue;
            }
            $fullPath = $this->pluginDir . '/' . $safePath;
            if (file_exists($fullPath)) {
                $marker = str_starts_with($safePath, 'uploads/galleries/') ? ' data-series-asset' : '';
                $output .= '<link rel="stylesheet"' . $marker . ' href="' . htmlspecialchars($this->assetUrl($safePath, $basePath), ENT_QUOTES, 'UTF-8') . '">' . "\n";
            }
        }

        return $output;
    }

    /**
     * Carica assets JS di un template
     */
    public function loadTemplateJS(int $templateId, string $basePath = '', string $nonce = ''): string
    {
        $customId = $templateId >= self::CUSTOM_ID_OFFSET
            ? $templateId - self::CUSTOM_ID_OFFSET
            : $templateId;

        $stmt = $this->pdo->prepare(
            'SELECT js_paths, twig_path FROM custom_templates WHERE id = :id AND is_active = 1'
        );
        $stmt->execute([':id' => $customId]);
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$template) {
            return '';
        }
        // Also without CSS and JS: the template may use images of its own.
        $this->publishTemplate((string) $template['twig_path']);
        $jsPaths = $template['js_paths'];

        if (!$jsPaths) {
            return '';
        }

        $paths = $this->decodeJson($jsPaths, []);
        $output = '';
        $safeNonce = $nonce ? ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') . '"' : '';

        foreach ($paths as $path) {
            $safePath = $this->validateAssetPath((string)$path);
            if ($safePath === null) {
                continue;
            }
            $fullPath = $this->pluginDir . '/' . $safePath;
            if (file_exists($fullPath)) {
                $marker = str_starts_with($safePath, 'uploads/galleries/') ? ' data-series-asset' : '';
                $output .= '<script' . $marker . ' src="' . htmlspecialchars($this->assetUrl($safePath, $basePath), ENT_QUOTES, 'UTF-8') . '"' . $safeNonce . '></script>' . "\n";
            }
        }

        return $output;
    }

    /**
     * Ottiene tutti i path Twig da registrare
     * @return list<string>
     */
    public function getTwigPaths(): array
    {
        // Twig refuses a path that does not exist.
        return array_values(array_filter([
            $this->pluginDir . '/uploads/galleries',
            $this->pluginDir . '/uploads/albums',
            $this->pluginDir . '/uploads/homepages',
        ], is_dir(...)));
    }

    /**
     * Verifica se un template ID è custom
     */
    public function isCustomTemplate(int $templateId): bool
    {
        return $templateId >= self::CUSTOM_ID_OFFSET;
    }

    /**
     * Ottiene metadata completo di un template
     * @return array<string,mixed>|null
     */
    public function getTemplateMetadata(int $customId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM custom_templates WHERE id = :id'
        );
        $stmt->execute([':id' => $customId]);
        $template = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$template) {
            return null;
        }
        $this->publishTemplate((string) $template['twig_path']);

        $template['metadata'] = $this->decodeJson($template['metadata'] ?? null, []);
        $template['css_paths'] = $this->sanitizeAssetPaths($this->decodeJson($template['css_paths'] ?? '[]', []));
        $template['js_paths'] = $this->sanitizeAssetPaths($this->decodeJson($template['js_paths'] ?? '[]', []));

        return $template;
    }

    /**
     * @param array<array-key,mixed> $default
     * @return array<array-key,mixed>
     */
    private function decodeJson(?string $json, array $default): array
    {
        if ($json === null || $json === '') {
            return $default;
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $default;
        }

        return is_array($decoded) ? $decoded : $default;
    }

    public function resolveTwigTemplatePath(string $twigPath, string $type): ?string
    {
        $cleanPath = ltrim(str_replace('\\', '/', $twigPath), '/');
        $pluginPrefix = 'plugins/custom-templates-pro/';
        if (str_starts_with($cleanPath, $pluginPrefix)) {
            $cleanPath = substr($cleanPath, strlen($pluginPrefix));
        }
        if ($cleanPath === '' || str_contains($cleanPath, '..')) {
            return null;
        }

        $fullPath = $this->pluginDir . '/' . $cleanPath;
        $realPath = realpath($fullPath);
        if ($realPath === false) {
            return null;
        }

        $baseDir = realpath($this->pluginDir . '/uploads/' . $type);
        if ($baseDir === false) {
            return null;
        }
        $baseDir = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($realPath, $baseDir)) {
            return null;
        }

        $relative = substr($realPath, strlen($baseDir));
        return ltrim(str_replace('\\', '/', (string)$relative), '/');
    }

    private function validateAssetPath(string $path): ?string
    {
        $cleanPath = ltrim(str_replace('\\', '/', $path), '/');
        $pluginPrefix = 'plugins/custom-templates-pro/';
        if (str_starts_with($cleanPath, $pluginPrefix)) {
            $cleanPath = substr($cleanPath, strlen($pluginPrefix));
        }
        if ($cleanPath === '' || str_contains($cleanPath, '..')) {
            return null;
        }

        $fullPath = $this->pluginDir . '/' . $cleanPath;
        $realPath = realpath($fullPath);
        if ($realPath === false) {
            return null;
        }

        $uploadsDir = realpath($this->pluginDir . '/uploads');
        if ($uploadsDir === false) {
            return null;
        }
        $uploadsDir = rtrim($uploadsDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($realPath, $uploadsDir)) {
            return null;
        }

        // An incomplete copy would mix missing, old and new files.
        return $this->assets->publish($cleanPath) ? $cleanPath : null;
    }

    private function publishTemplate(string $twigPath): void
    {
        $this->assets->publish((string) preg_replace('#^/?plugins/custom-templates-pro/#', '', $twigPath));
    }

    /**
     * @param array<array-key,mixed> $paths
     * @return list<string>
     */
    private function sanitizeAssetPaths(array $paths): array
    {
        $clean = [];
        foreach ($paths as $path) {
            $safePath = $this->validateAssetPath((string)$path);
            // An update can remove a file that the database still lists.
            if ($safePath !== null && is_file($this->pluginDir . '/' . $safePath)) {
                $clean[] = $safePath;
            }
        }
        return $clean;
    }
}
