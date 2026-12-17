<?php
/**
 * Installation script for Cimaise Analytics Pro
 * This script runs when the plugin is installed
 */

declare(strict_types=1);

use App\Support\Database;

return function (Database $db): array {
    try {
        // Database::pdo() returns a live PDO or throws — a failed connection is
        // caught by the surrounding catch (Throwable) below.

        // PluginManager runs install.php BEFORE plugin.php, so AnalyticsPro::ensureTables()
        // hasn't necessarily created this table yet — create it here so seeding can't fail.
        $db->pdo()->exec($db->isSqlite()
            ? 'CREATE TABLE IF NOT EXISTS analytics_pro_funnels (
                   id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT,
                   steps TEXT NOT NULL, is_active INTEGER DEFAULT 1,
                   created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)'
            : 'CREATE TABLE IF NOT EXISTS analytics_pro_funnels (
                   id INT UNSIGNED NOT NULL AUTO_INCREMENT, name VARCHAR(190) NOT NULL, description TEXT NULL,
                   steps TEXT NOT NULL, is_active TINYINT(1) DEFAULT 1,
                   created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                   updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                   PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        $defaultFunnels = [
            [
                'name' => 'Album Purchase Funnel',
                'description' => 'Track user journey from homepage to album purchase',
                'steps' => json_encode(['page_view', 'album_view', 'lightbox_open', 'image_download'])
            ],
            [
                'name' => 'User Engagement Funnel',
                'description' => 'Track user engagement with content',
                'steps' => json_encode(['page_view', 'album_view', 'search', 'image_download'])
            ],
            [
                'name' => 'Content Creation Funnel',
                'description' => 'Track admin content creation workflow',
                'steps' => json_encode(['user_login', 'album_created', 'image_uploaded'])
            ]
        ];

        // The table has no unique key on the name: seed it only when empty, all
        // or nothing. SQLite transactions already run one at a time; on MySQL two
        // installations would both see an empty table.
        $pdo = $db->pdo();
        $lock = "CONCAT('cimaise_apro_', MD5(DATABASE()))";
        if (!$db->isSqlite() && (int) $pdo->query("SELECT GET_LOCK({$lock}, 10)")->fetchColumn() !== 1) {
            throw new RuntimeException('another installation is in progress');
        }
        try {
            $pdo->beginTransaction();
            $isEmpty = (int) $pdo->query('SELECT COUNT(*) FROM analytics_pro_funnels')->fetchColumn() === 0;
            $stmt = $pdo->prepare('INSERT INTO analytics_pro_funnels (name, description, steps, is_active) VALUES (?, ?, ?, 1)');
            foreach ($isEmpty ? $defaultFunnels : [] as $funnel) {
                $stmt->execute([$funnel['name'], $funnel['description'], $funnel['steps']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            if (!$db->isSqlite()) {
                $pdo->query("SELECT RELEASE_LOCK({$lock})")->fetchColumn();
            }
        }

        return [
            'success' => true,
            'message' => 'Cimaise Analytics Pro installed successfully'
        ];
    } catch (\Throwable $e) {
        return [
            'success' => false,
            'message' => 'Installation warning: ' . $e->getMessage()
        ];
    }
};
