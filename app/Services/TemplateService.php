<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;

class TemplateService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Bundled pages that render the shared photo grid and its layout picker. */
    public static function usesGalleryPicker(?string $page): bool
    {
        return in_array($page, [
            null, '', 'classic', 'hero',
            'custom_atlas-editorial', 'custom_cover-rail', 'custom_minimal-album-page',
            'custom_panel-notes', 'custom_quiet-stack', 'custom_split-story',
        ], true);
    }

    /**
     * Apply the same rules to page URLs, the legacy gallery and both fragment APIs.
     *
     * @param array<string, mixed> $album
     */
    public function canSwitch(array $album, ?int $target = null): bool
    {
        if (empty($album['allow_template_switch'])) {
            return false;
        }
        $page = ($album['album_page_template'] ?? '') ?: (new SettingsService($this->db))->get('gallery.page_template', 'classic');
        if (!self::usesGalleryPicker((string) $page)
            || (new AlbumLayoutService($this->db))->published((int) $album['id']) !== null) {
            return false;
        }
        if ($target === null) {
            return true;
        }
        foreach ($this->getGalleryTemplatesForSwitcher() as $template) {
            if ((int) $template['id'] === $target) {
                return true;
            }
        }
        return false;
    }

    /**
     * Public, non-sensitive covers for the layout editors.
     *
     * @return list<array<string, mixed>>
     */
    public function previewAlbums(): array
    {
        return $this->db->pdo()->query("
            SELECT iv.path, a.slug, a.allow_template_switch, al.published_json IS NOT NULL AS has_layout FROM albums a
            LEFT JOIN album_layouts al ON al.album_id = a.id
            JOIN image_variants iv ON iv.id = (
                SELECT MIN(v.id) FROM image_variants v WHERE v.image_id = a.cover_image_id AND v.variant = 'sm'
            )
            WHERE a.is_published = 1 AND COALESCE(a.is_nsfw, 0) = 0
              AND COALESCE(a.password_hash, '') = ''
              AND (a.published_at IS NULL OR a.published_at <= CURRENT_TIMESTAMP)
            ORDER BY (SELECT COUNT(*) FROM images i WHERE i.album_id = a.id) DESC, a.id DESC LIMIT 6
        ")->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Gallery templates for dropdowns (core + custom).
     */
    public function getGalleryTemplatesForDropdown(): array
    {
        $templates = [];

        try {
            $templates = $this->db->pdo()
                ->query('SELECT id, name FROM templates ORDER BY name')
                ->fetchAll() ?: [];
        } catch (\Throwable) {
            $templates = [];
        }

        foreach ($this->getCustomGalleryTemplateRows(['id', 'name']) as $row) {
            $templates[] = [
                'id' => 1000 + (int)$row['id'],
                'name' => $row['name'] . ' (Custom)',
            ];
        }

        return $templates;
    }

    /**
     * Full gallery templates list (core + custom).
     */
    public function getGalleryTemplates(): array
    {
        $templates = [];

        try {
            $templates = $this->db->pdo()
                ->query('SELECT * FROM templates ORDER BY name ASC')
                ->fetchAll() ?: [];
        } catch (\Throwable) {
            $templates = [];
        }

        foreach ($templates as &$template) {
            $template['settings'] = json_decode($template['settings'] ?? '{}', true) ?: [];
            $template['libs'] = json_decode($template['libs'] ?? '[]', true) ?: [];
        }
        unset($template);

        return array_merge($templates, $this->getCustomGalleryTemplates());
    }

    /**
     * Gallery templates visible in frontend switcher (filtered by show_in_switcher).
     */
    public function getGalleryTemplatesForSwitcher(): array
    {
        $templates = [];

        try {
            $templates = $this->db->pdo()
                ->query('SELECT * FROM templates WHERE show_in_switcher = 1 ORDER BY name ASC')
                ->fetchAll() ?: [];
        } catch (\Throwable) {
            $templates = [];
        }

        foreach ($templates as &$template) {
            $template['settings'] = json_decode($template['settings'] ?? '{}', true) ?: [];
            $template['libs'] = json_decode($template['libs'] ?? '[]', true) ?: [];
        }
        unset($template);

        return array_merge($templates, $this->getCustomGalleryTemplatesForSwitcher());
    }

    /**
     * Resolve a gallery template by ID (core or custom).
     */
    public function getGalleryTemplateById(int $templateId): ?array
    {
        if ($templateId >= 1000) {
            return $this->getCustomGalleryTemplateById($templateId - 1000);
        }

        try {
            $stmt = $this->db->pdo()->prepare('SELECT * FROM templates WHERE id = :id');
            $stmt->execute([':id' => $templateId]);
            $template = $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }

        if (!$template) {
            return null;
        }

        $template['settings'] = json_decode($template['settings'] ?? '{}', true) ?: [];
        $template['libs'] = json_decode($template['libs'] ?? '[]', true) ?: [];

        return $template;
    }

    private function getCustomGalleryTemplates(): array
    {
        $rows = $this->getCustomGalleryTemplateRows(['id', 'name', 'slug', 'description', 'metadata', 'show_in_switcher']);
        $templates = [];

        foreach ($rows as $row) {
            $metadata = json_decode($row['metadata'] ?? '{}', true) ?: [];
            $templates[] = [
                'id' => 1000 + (int)$row['id'],
                'name' => $row['name'],
                'slug' => $row['slug'],
                'description' => $row['description'] ?? '',
                'settings' => $metadata['settings'] ?? [],
                'libs' => $metadata['libraries'] ?? [],
                'is_custom' => true,
                'show_in_switcher' => (int)($row['show_in_switcher'] ?? 1),
                'custom_id' => (int)$row['id'],
            ];
        }

        return $templates;
    }

    private function getCustomGalleryTemplatesForSwitcher(): array
    {
        try {
            $stmt = $this->db->pdo()->query(
                "SELECT id, name, slug, description, metadata
                 FROM custom_templates
                 WHERE type = 'gallery' AND is_active = 1 AND show_in_switcher = 1
                 ORDER BY name ASC"
            );
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }

        $templates = [];
        foreach ($rows as $row) {
            $metadata = json_decode($row['metadata'] ?? '{}', true) ?: [];
            $templates[] = [
                'id' => 1000 + (int)$row['id'],
                'name' => $row['name'],
                'slug' => $row['slug'],
                'description' => $row['description'] ?? '',
                'settings' => $metadata['settings'] ?? [],
                'libs' => $metadata['libraries'] ?? [],
                'is_custom' => true,
                'custom_id' => (int)$row['id'],
            ];
        }

        return $templates;
    }

    private function getCustomGalleryTemplateById(int $customId): ?array
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT id, name, slug, description, metadata
                 FROM custom_templates
                 WHERE id = :id AND type = :type AND is_active = 1'
            );
            $stmt->execute([':id' => $customId, ':type' => 'gallery']);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }

        if (!$row) {
            return null;
        }

        $metadata = json_decode($row['metadata'] ?? '{}', true) ?: [];

        return [
            'id' => 1000 + (int)$row['id'],
            'name' => $row['name'],
            'slug' => $row['slug'],
            'description' => $row['description'] ?? '',
            'settings' => $metadata['settings'] ?? [],
            'libs' => $metadata['libraries'] ?? [],
            'is_custom' => true,
            'custom_id' => (int)$row['id'],
        ];
    }

    private function getCustomGalleryTemplateRows(array $fields): array
    {
        try {
            $columns = implode(', ', $fields);
            $stmt = $this->db->pdo()->query(
                "SELECT {$columns}
                 FROM custom_templates
                 WHERE type = 'gallery' AND is_active = 1
                 ORDER BY name ASC"
            );
            return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }
}
