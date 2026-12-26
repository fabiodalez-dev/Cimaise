<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use RuntimeException;

/**
 * An old install copied over by hand may have neither update logs nor a
 * migration history. Only rewind to identifiable, repeatable schema changes.
 */
final class MigrationSchema
{
    private const EXIF_COLUMNS = [
        'flash', 'white_balance', 'exposure_program', 'metering_mode', 'exposure_mode',
        'color_space', 'contrast', 'saturation', 'sharpness', 'scene_capture_type', 'light_source',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, string> Missing migration versions and their preceding releases, oldest first. */
    private function missing(string $version): array
    {
        $target = explode('-', $version, 2)[0];
        if (version_compare($target, '1.4.24', '<')) {
            return [];
        }
        $columns = [];
        if ($this->db->isSqlite()) {
            foreach (['social_networks', 'collections', 'albums', 'album_layouts', 'analytics_pageviews'] as $table) {
                foreach ($this->db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $column) {
                    $columns[$table][$column['name']] = $column['type'];
                }
            }
        } else {
            $rows = $this->db->query(
                "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.columns
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('social_networks', 'collections', 'albums', 'album_layouts', 'analytics_pageviews', 'images')"
            )->fetchAll(PDO::FETCH_NUM);
            foreach ($rows as [$table, $name, $type]) {
                $columns[$table][$name] = $type;
            }
        }

        $missing = [];
        if (!isset($columns['social_networks'])) {
            $missing['1.1.0'] = '1.0.2';
        }
        if (!isset($columns['collections'])) {
            $missing['1.4.0'] = '1.3.0';
        }
        if (!isset($columns['albums']['show_equipment'])) {
            $missing['1.4.24'] = '1.4.23';
        }
        if (version_compare($target, '1.5.0', '>=') && !isset($columns['album_layouts']['album_id'])) {
            $missing['1.5.0'] = '1.4.24';
        }
        if (version_compare($target, '1.5.2', '>=')) {
            if (!isset($columns['analytics_pageviews']['view_id'])) {
                $missing['1.5.2'] = '1.5.1';
            }
            if (!$this->db->isSqlite()) {
                foreach (self::EXIF_COLUMNS as $column) {
                    if (!in_array($columns['images'][$column] ?? null, ['int', 'bigint'], true)) {
                        $missing['1.5.2'] = '1.5.1';
                        break;
                    }
                }
            }
        }
        if (version_compare($target, '1.5.3', '>=')
            && !$this->db->query("SELECT 1 FROM settings WHERE `key` = 'updater.github_token'")->fetchColumn()) {
            $missing['1.5.3'] = '1.5.2';
        }
        if (version_compare($target, '1.5.4', '>=')
            && !$this->db->query("SELECT 1 FROM settings WHERE `key` = 'appearance.profile'")->fetchColumn()) {
            $missing['1.5.4'] = '1.5.3';
        }
        return $missing;
    }

    public function startVersion(string $version): string
    {
        $missing = $this->missing($version);
        return reset($missing) ?: $version;
    }

    /** Do not apply a later migration when a required earlier script is absent. */
    public function assertAvailable(string $target, string $path): void
    {
        $engine = $this->db->isSqlite() ? 'sqlite' : 'mysql';
        foreach (array_keys($this->missing($target)) as $version) {
            $name = "migrate_{$version}_{$engine}.sql";
            $file = $path . '/' . $name;
            if (!is_file($file) || !is_readable($file) || !filesize($file)) {
                throw new RuntimeException("Missing or unreadable migration: $name");
            }
        }
    }

    public function assertCurrent(string $target): void
    {
        $start = $this->startVersion($target);
        if ($start !== $target) {
            throw new RuntimeException("Incomplete database schema for $target. Check migrations after $start.");
        }
    }
}
