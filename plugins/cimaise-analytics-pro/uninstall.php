<?php
/**
 * Uninstall script for Cimaise Analytics Pro
 * Removes every table and setting owned by the plugin. Deactivating it keeps them.
 */

declare(strict_types=1);

use App\Support\Database;

return function (Database $db): array {
    try {
        // Referencing tables first, so that foreign keys allow the drop.
        foreach (['dimensions', 'events', 'sessions', 'funnels'] as $table) {
            $db->pdo()->exec('DROP TABLE IF EXISTS analytics_pro_' . $table);
        }
        // Without the schema marker a later install creates the tables again.
        $db->execute('DELETE FROM settings WHERE `key` IN (?, ?)', ['plugin_analytics_pro_schema', 'analytics.ip_salt']);

        $marker = dirname(__DIR__, 2) . '/storage/tmp/analytics-pro-cleanup.next';
        if (is_file($marker)) {
            @unlink($marker);
        }

        return ['success' => true, 'message' => 'Cimaise Analytics Pro uninstalled, all its data removed'];
    } catch (\Throwable $e) {
        return ['success' => false, 'message' => 'Error during uninstallation: ' . $e->getMessage()];
    }
};
