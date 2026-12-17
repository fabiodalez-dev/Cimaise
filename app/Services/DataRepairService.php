<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\Logger;
use App\Support\Sanitizer;

/**
 * One-off repairs that SQL migrations cannot express. Runs from the admin and
 * from the maintenance command, once per repair.
 */
final class DataRepairService
{
    private const DONE_KEY = 'repair.data_1_5_2';

    /** Every setting written through Sanitizer::html() */
    private const RICH_TEXT_SETTINGS = [
        'home.gallery_text_content', 'about.text', 'about.footer_text', 'about.contact_intro',
        'license.content', 'privacy.content', 'cookie.content',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** Never throws: a failed repair is tried again next time. */
    public function runPending(): void
    {
        (new VariantMaintenanceService($this->db))->repairAttachedVariantsOnce();

        try {
            $settings = new SettingsService($this->db);
            if ($settings->get(self::DONE_KEY) === 'done') {
                return;
            }
            $count = $this->repairCustomFields() + $this->repairEmptySlugs() + $this->repairRichText($settings);
            // Always: an earlier attempt may have changed rows and failed later.
            (new PageCacheService($settings, $this->db))->clearAll();
            $settings->set(self::DONE_KEY, 'done');
            if ($count > 0) {
                Logger::info('Repaired data saved by older versions', ['rows' => $count], 'admin');
            }
        } catch (\Throwable $e) {
            Logger::warning('Data repair failed, will be retried', ['error' => $e->getMessage()], 'admin');
        }
    }

    /** A typed number used to be stored as the option with that ID, even one of another field. */
    public function repairCustomFields(): int
    {
        $count = 0;
        foreach (['album_custom_fields', 'image_custom_fields'] as $table) {
            $count += $this->db->execute(
                "UPDATE {$table} SET custom_value = field_value_id, field_value_id = NULL
                 WHERE field_value_id IS NOT NULL
                   AND field_type_id <> (SELECT v.field_type_id FROM custom_field_values v WHERE v.id = {$table}.field_value_id)"
            );
        }
        return $count;
    }

    /** Names without Latin letters used to get an empty slug. */
    public function repairEmptySlugs(): int
    {
        $count = 0;
        foreach (['categories' => 'category', 'tags' => 'tag'] as $table => $prefix) {
            $rows = $this->db->pdo()->query("SELECT id FROM {$table} WHERE slug = ''");
            foreach ($rows === false ? [] : $rows->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $base = $slug = $prefix . '-' . (int)$id;
                for ($suffix = 2; $this->db->query("SELECT COUNT(*) FROM {$table} WHERE slug = ?", [$slug])->fetchColumn() > 0; $suffix++) {
                    $slug = $base . '-' . $suffix;
                }
                $count += $this->db->execute("UPDATE {$table} SET slug = ? WHERE id = ? AND slug = ''", [$slug, (int)$id]);
            }
        }
        return $count;
    }

    /**
     * Versions before 1.5.2 read rich text as Latin-1 on every save and turned
     * "é" into "Ã©". The texts as they were are kept in
     * storage/backups/rich-text-before-1.5.2.json: the repair is a guess.
     *
     * @return int Number of texts changed
     */
    public function repairRichText(SettingsService $settings, ?string $backupFile = null): int
    {
        $changes = [];
        foreach (self::RICH_TEXT_SETTINGS as $key) {
            $value = $settings->get($key);
            if (is_string($value) && ($fixed = Sanitizer::repairEncoding($value)) !== $value) {
                $changes[] = ['setting' => $key, 'before' => $value, 'after' => $fixed];
            }
        }
        $rows = $this->db->pdo()->query("SELECT id, body FROM albums WHERE body IS NOT NULL AND body <> ''");
        foreach ($rows === false ? [] : $rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $fixed = Sanitizer::repairEncoding((string)$row['body']);
            if ($fixed !== $row['body']) {
                $changes[] = ['album' => (int)$row['id'], 'before' => (string)$row['body'], 'after' => $fixed];
            }
        }
        if ($changes === []) {
            return 0;
        }

        // Nothing is rewritten unless the old texts are safe on disk.
        $backupFile ??= dirname(__DIR__, 2) . '/storage/backups/rich-text-before-1.5.2.json';
        if (!is_dir(dirname($backupFile))) {
            @mkdir(dirname($backupFile), 0775, true);
        }
        $kept = is_file($backupFile) ? json_decode((string)file_get_contents($backupFile), true) : [];
        $kept = array_merge(is_array($kept) ? $kept : [], array_map(
            static fn (array $change): array => array_diff_key($change, ['after' => true]) + ['saved_at' => gmdate('c')],
            $changes
        ));
        $json = json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || file_put_contents($backupFile, $json, LOCK_EX) !== strlen($json)) {
            throw new \RuntimeException('Could not save the texts before repairing them');
        }

        $count = 0;
        $update = $this->db->pdo()->prepare('UPDATE albums SET body = ? WHERE id = ? AND body = ?');
        foreach ($changes as $change) {
            if (isset($change['setting'])) {
                $settings->set($change['setting'], $change['after']);
                $count++;
            } else {
                $update->execute([$change['after'], $change['album'], $change['before']]);
                $count += $update->rowCount();
            }
        }

        return $count;
    }
}
