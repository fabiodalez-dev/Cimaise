<?php
declare(strict_types=1);

namespace CimaiseAnalyticsPro;

use App\Services\SettingsService;
use App\Support\Database;

/**
 * Time zone convention: every timestamp is written and compared on the
 * database clock (CURRENT_TIMESTAMP: UTC on SQLite, the session time zone on
 * MySQL). Calendar days belong to the site time zone (APP_TIMEZONE) and are
 * converted with dbTime()/siteTimeShift(), never compared directly.
 */
class AnalyticsPro
{
    private const CLEANUP_BATCH = 500;
    private const CLEANUP_INTERVAL = 86400;
    /** Wait before continuing a clean-up that ran out of time. */
    private const CLEANUP_RESUME = 600;

    /**
     * Schema version marker. Bumped when the table layout changes.
     * Stored under the SCHEMA_SETTING_KEY in the settings table so subsequent
     * requests can short-circuit ensureTables() without touching the DDL.
     */
    private const SCHEMA_VERSION = '1';
    private const SCHEMA_SETTING_KEY = 'plugin_analytics_pro_schema';

    private Database $db;
    private SettingsService $settings;
    private ?string $ipSalt = null;
    private ?int $dbClockShift = null;
    /** @var array<string, mixed>|null */
    private ?array $analyticsSettings = null;
    /** @var array<string, true> Databases whose tables are known to exist. */
    private static array $tablesEnsured = [];

    public function __construct(Database $db, ?SettingsService $settings = null)
    {
        $this->db = $db;
        $this->settings = $settings ?? new SettingsService($db);
        // Persisted marker: skip DDL entirely on the hot boot path. A failed
        // creation leaves no marker, so the next request tries again.
        if (!isset(self::$tablesEnsured[$db->identity()])) {
            if ($this->isSchemaCurrent()) {
                self::$tablesEnsured[$db->identity()] = true;
            } else {
                $this->createTables();
            }
        }
    }

    private function createTables(): bool
    {
        if (!$this->ensureTables()) {
            return false;
        }
        $this->markSchemaCurrent();
        self::$tablesEnsured[$this->db->identity()] = true;
        return true;
    }

    /**
     * Check the schema marker (best effort — false on any error).
     */
    private function isSchemaCurrent(): bool
    {
        try {
            $stmt = $this->db->pdo()->prepare("SELECT value FROM settings WHERE `key` = ?");
            $stmt->bindValue(1, self::SCHEMA_SETTING_KEY);
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return $row && isset($row['value']) && (string)$row['value'] === self::SCHEMA_VERSION;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Persist the schema marker after a successful ensureTables() run.
     */
    private function markSchemaCurrent(): void
    {
        try {
            $sql = $this->db->isSqlite()
                ? "INSERT OR REPLACE INTO settings (`key`, value) VALUES (?, ?)"
                : "INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)";
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->bindValue(1, self::SCHEMA_SETTING_KEY);
            $stmt->bindValue(2, self::SCHEMA_VERSION);
            $stmt->execute();
        } catch (\Throwable) {
            // settings table absent during install — retry on next boot
        }
    }

    /**
     * Create the analytics tables that do not exist yet.
     */
    private function ensureTables(): bool
    {
        try {
            if ($this->db->isSqlite()) {
                $this->db->pdo()->exec("
                    CREATE TABLE IF NOT EXISTS analytics_pro_events (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        event_name TEXT NOT NULL,
                        category TEXT,
                        action TEXT,
                        label TEXT,
                        value INTEGER,
                        user_id INTEGER,
                        session_id TEXT,
                        ip_hash TEXT,
                        user_agent TEXT,
                        referrer TEXT,
                        device_type TEXT,
                        browser TEXT,
                        country TEXT,
                        metadata TEXT,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
                        FOREIGN KEY (session_id) REFERENCES analytics_pro_sessions(session_id) ON DELETE SET NULL
                    )
                ");

                $this->db->pdo()->exec("
                    CREATE TABLE IF NOT EXISTS analytics_pro_sessions (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        session_id TEXT NOT NULL UNIQUE,
                        user_id INTEGER,
                        ip_hash TEXT,
                        user_agent TEXT,
                        device_type TEXT,
                        browser TEXT,
                        country TEXT,
                        started_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        last_activity DATETIME DEFAULT CURRENT_TIMESTAMP,
                        ended_at DATETIME,
                        duration INTEGER DEFAULT 0,
                        pageviews INTEGER DEFAULT 0,
                        events_count INTEGER DEFAULT 0,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
                    )
                ");

                $this->db->pdo()->exec("
                    CREATE TABLE IF NOT EXISTS analytics_pro_funnels (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        description TEXT,
                        steps TEXT NOT NULL,
                        is_active INTEGER DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )
                ");

                $this->db->pdo()->exec("
                    CREATE TABLE IF NOT EXISTS analytics_pro_dimensions (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        event_id INTEGER NOT NULL,
                        dimension_name TEXT NOT NULL,
                        dimension_value TEXT,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (event_id) REFERENCES analytics_pro_events(id) ON DELETE CASCADE
                    )
                ");

                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_event_name ON analytics_pro_events(event_name)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_category ON analytics_pro_events(category)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_created_at ON analytics_pro_events(created_at)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_user_id ON analytics_pro_events(user_id)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_session_id ON analytics_pro_events(session_id)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_events_cat_created ON analytics_pro_events(category, created_at)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_sessions_user_id ON analytics_pro_sessions(user_id)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_sessions_started_at ON analytics_pro_sessions(started_at)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_dimensions_event_id ON analytics_pro_dimensions(event_id)");
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_analytics_pro_dimensions_name ON analytics_pro_dimensions(dimension_name)");
            } else {
                $this->db->pdo()->exec("
                    CREATE TABLE IF NOT EXISTS analytics_pro_sessions (
                        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        session_id VARCHAR(64) NOT NULL,
                        user_id INT UNSIGNED NULL,
                        ip_hash CHAR(64) NULL,
                        user_agent TEXT NULL,
                        device_type VARCHAR(50) NULL,
                        browser VARCHAR(50) NULL,
                        country VARCHAR(80) NULL,
                        started_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        last_activity DATETIME DEFAULT CURRENT_TIMESTAMP,
                        ended_at DATETIME NULL,
                        duration INT DEFAULT 0,
                        pageviews INT DEFAULT 0,
                        events_count INT DEFAULT 0,
                        PRIMARY KEY (id),
                        UNIQUE KEY idx_analytics_pro_session_id (session_id),
                        KEY idx_analytics_pro_sessions_user_id (user_id),
                        KEY idx_analytics_pro_sessions_started_at (started_at),
                        CONSTRAINT fk_analytics_pro_sessions_user
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");

                $this->db->pdo()->exec("
                    CREATE TABLE IF NOT EXISTS analytics_pro_events (
                        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        event_name VARCHAR(120) NOT NULL,
                        category VARCHAR(120) NULL,
                        action VARCHAR(120) NULL,
                        label VARCHAR(255) NULL,
                        value INT NULL,
                        user_id INT UNSIGNED NULL,
                        session_id VARCHAR(64) NULL,
                        ip_hash CHAR(64) NULL,
                        user_agent TEXT NULL,
                        referrer TEXT NULL,
                        device_type VARCHAR(50) NULL,
                        browser VARCHAR(50) NULL,
                        country VARCHAR(80) NULL,
                        metadata TEXT NULL,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        KEY idx_analytics_pro_event_name (event_name),
                        KEY idx_analytics_pro_category (category),
                        KEY idx_analytics_pro_created_at (created_at),
                        KEY idx_analytics_pro_user_id (user_id),
                        KEY idx_analytics_pro_session_id (session_id),
                        KEY idx_analytics_pro_events_cat_created (category, created_at),
                        CONSTRAINT fk_analytics_pro_events_user
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
                        CONSTRAINT fk_analytics_pro_events_session
                            FOREIGN KEY (session_id) REFERENCES analytics_pro_sessions(session_id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");

                $this->db->pdo()->exec("
                    CREATE TABLE IF NOT EXISTS analytics_pro_funnels (
                        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        name VARCHAR(190) NOT NULL,
                        description TEXT NULL,
                        steps TEXT NOT NULL,
                        is_active TINYINT(1) DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");

                $this->db->pdo()->exec("
                    CREATE TABLE IF NOT EXISTS analytics_pro_dimensions (
                        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        event_id INT UNSIGNED NOT NULL,
                        dimension_name VARCHAR(190) NOT NULL,
                        dimension_value TEXT NULL,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        KEY idx_analytics_pro_dimensions_event_id (event_id),
                        KEY idx_analytics_pro_dimensions_name (dimension_name),
                        CONSTRAINT fk_analytics_pro_dimensions_event
                            FOREIGN KEY (event_id) REFERENCES analytics_pro_events(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }

            return true;
        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error creating tables (will retry): " . $e->getMessage());
            return false;
        }
    }

    /**
     * Track an event
     */
    public function trackEvent(string $eventName, array $data = []): bool
    {
        try {
            $this->storeEvent($eventName, $data);
            return true;
        } catch (\PDOException $e) {
            // The marker can outlive the tables (database restored or tables
            // dropped by hand): create them and store the event again.
            if ($this->isMissingTable($e) && $this->createTables()) {
                try {
                    $this->storeEvent($eventName, $data);
                    return true;
                } catch (\Throwable $retry) {
                    $e = $retry;
                }
            }
            error_log("Analytics Pro: Error tracking event: " . $e->getMessage());
        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error tracking event: " . $e->getMessage());
        }
        return false;
    }

    private function isMissingTable(\PDOException $e): bool
    {
        return $e->getCode() === '42S02' || str_contains($e->getMessage(), 'no such table');
    }

    /**
     * Session row, event and dimensions are written together: a failure must
     * not leave a session without events, or a visitor whose session id points
     * to a row that does not exist.
     */
    private function storeEvent(string $eventName, array $data): void
    {
        $pdo = $this->db->pdo();
        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $ownTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();

        try {
            $sessionId = $this->touchSession($eventName === 'page_view');

            $pdo->prepare("
                INSERT INTO analytics_pro_events
                (event_name, category, action, label, value, user_id, session_id, ip_hash,
                 user_agent, referrer, device_type, browser, country, metadata)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $this->fit($eventName, 120),
                $this->fit($data['category'] ?? null, 120),
                $this->fit($data['action'] ?? null, 120),
                $this->fit($data['label'] ?? null, 255),
                $data['value'] ?? null,
                $data['user_id'] ?? $_SESSION['admin_id'] ?? null,
                $sessionId,
                $this->hashIp($_SERVER['REMOTE_ADDR'] ?? null),
                $this->storedUserAgent(),
                $this->storedReferrer((string) ($_SERVER['HTTP_REFERER'] ?? '')),
                $data['device_type'] ?? $this->detectDeviceType($userAgent),
                $data['browser'] ?? $this->detectBrowser($userAgent),
                $this->fit($data['country'] ?? $_SERVER['HTTP_CF_IPCOUNTRY'] ?? null, 80),
                isset($data['metadata']) ? json_encode($data['metadata'], JSON_INVALID_UTF8_SUBSTITUTE) : null,
            ]);

            if (!empty($data['dimensions'])) {
                $this->trackDimensions((int) $pdo->lastInsertId(), $data['dimensions']);
            }
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Only now: the row is certain to exist.
        $_SESSION['analytics_session_id'] = $sessionId;
    }

    /**
     * Refresh the visitor's session row, or create it when there is none (new
     * visitor, or a row removed by the retention clean-up).
     */
    private function touchSession(bool $isPageview): string
    {
        $sessionId = $_SESSION['analytics_session_id'] ?? null;
        $sessionId = is_string($sessionId) && $sessionId !== '' ? $sessionId : bin2hex(random_bytes(16));
        $views = $isPageview ? 1 : 0;

        $durationExpr = $this->db->isSqlite()
            ? "CAST(strftime('%s', 'now') AS INTEGER) - CAST(strftime('%s', started_at) AS INTEGER)"
            : "TIMESTAMPDIFF(SECOND, started_at, CURRENT_TIMESTAMP)";
        $update = $this->db->pdo()->prepare("
            UPDATE analytics_pro_sessions
            SET last_activity = CURRENT_TIMESTAMP,
                duration = {$durationExpr},
                pageviews = pageviews + {$views},
                events_count = events_count + 1
            WHERE session_id = ?
        ");
        $update->execute([$sessionId]);
        if ($update->rowCount() > 0) {
            return $sessionId;
        }

        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $this->db->pdo()->prepare("
            INSERT INTO analytics_pro_sessions
            (session_id, user_id, ip_hash, user_agent, device_type, browser, country, pageviews, events_count)
            VALUES (?, ?, ?, ?, ?, ?, ?, {$views}, 1)
        ")->execute([
            $sessionId,
            $_SESSION['admin_id'] ?? null,
            $this->hashIp($_SERVER['REMOTE_ADDR'] ?? null),
            $this->storedUserAgent(),
            $this->detectDeviceType($userAgent),
            $this->detectBrowser($userAgent),
            $this->fit($_SERVER['HTTP_CF_IPCOUNTRY'] ?? null, 80),
        ]);

        return $sessionId;
    }

    /** Cut a text to its MySQL column width, where strict mode would reject it. */
    private function fit(mixed $value, int $length): ?string
    {
        return $value === null ? null : mb_substr(mb_scrub((string) $value, 'UTF-8'), 0, $length, 'UTF-8');
    }

    /**
     * With IP anonymisation on, the full user agent is not kept either: device
     * and browser are stored in their own columns.
     */
    private function storedUserAgent(): ?string
    {
        return $this->anonymises() ? null : ($_SERVER['HTTP_USER_AGENT'] ?? null);
    }

    /** With IP anonymisation on, only the origin of the referrer is kept. */
    private function storedReferrer(string $referrer): ?string
    {
        if ($referrer === '') {
            return null;
        }
        if (!$this->anonymises()) {
            return $referrer;
        }
        $parts = parse_url($referrer);
        return is_array($parts) && isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'] . '://' . $parts['host']
            : null;
    }

    private function anonymises(): bool
    {
        return SettingsService::boolean($this->analyticsSetting('ip_anonymization'), true);
    }

    /**
     * A value of Admin > Analytics > Settings, or null when it cannot be read.
     */
    private function analyticsSetting(string $key): ?string
    {
        if ($this->analyticsSettings === null) {
            $this->analyticsSettings = [];
            try {
                $stmt = $this->db->pdo()->query('SELECT setting_key, setting_value FROM analytics_settings');
                $this->analyticsSettings = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
            } catch (\Throwable) {
                // Unknown is handled by each caller.
            }
        }
        $value = $this->analyticsSettings[$key] ?? null;
        return $value === null ? null : trim((string) $value, " \t\n\r\"");
    }

    private function hashIp(?string $ip): ?string
    {
        if (!$ip) {
            return null;
        }

        if ($this->anonymises()) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $parts = explode('.', $ip);
                $parts[3] = '0';
                $ip = implode('.', $parts);
            } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $binary = inet_pton($ip);
                if ($binary !== false) {
                    $masked = substr($binary, 0, 6) . str_repeat("\0", 10);
                    $ip = inet_ntop($masked) ?: $ip;
                }
            }
        }

        return hash('sha256', $ip . $this->getIpSalt());
    }

    private function getIpSalt(): string
    {
        if ($this->ipSalt !== null) {
            return $this->ipSalt;
        }

        $salt = '';
        try {
            $salt = (string)$this->settings->get('analytics.ip_salt', '');
        } catch (\Throwable $e) {
            error_log("Analytics Pro: Unable to retrieve IP salt from settings: " . $e->getMessage());
            $salt = '';
        }

        if ($salt === '') {
            $salt = bin2hex(random_bytes(16));
            try {
                $this->settings->set('analytics.ip_salt', $salt);
            } catch (\Throwable $e) {
                error_log("Analytics Pro: Unable to persist IP salt to settings: " . $e->getMessage());
            }
        }

        $this->ipSalt = $salt;
        return $salt;
    }

    /** Seconds between the database clock and UTC. */
    private function dbClockShift(): int
    {
        if ($this->dbClockShift === null) {
            $now = (string) $this->db->pdo()->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
            // Offsets are multiples of 15 minutes; rounding drops the latency.
            $this->dbClockShift = (int) (round(((int) strtotime($now . ' UTC') - time()) / 900) * 900);
        }
        return $this->dbClockShift;
    }

    /** A moment written the way the database stores it. */
    private function dbTime(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp + $this->dbClockShift());
    }

    /** Seconds to add to a stored timestamp to read it in the site time zone. */
    private function siteTimeShift(): int
    {
        return (int) date('Z') - $this->dbClockShift();
    }

    /**
     * Track custom dimensions
     */
    private function trackDimensions(int $eventId, array $dimensions): void
    {
        $stmt = $this->db->pdo()->prepare("
            INSERT INTO analytics_pro_dimensions (event_id, dimension_name, dimension_value)
            VALUES (?, ?, ?)
        ");

        foreach ($dimensions as $name => $value) {
            $stmt->execute([$eventId, $name, $value]);
        }
    }

    /**
     * Get real-time statistics
     */
    public function getRealtimeStats(): array
    {
        $stats = [];
        $fiveMinAgo = $this->db->dateSubExpression('minutes', 5);

        try {
            // Active users (last 5 minutes)
            $stmt = $this->db->pdo()->query("
                SELECT COUNT(DISTINCT session_id) as active_users
                FROM analytics_pro_sessions
                WHERE last_activity >= {$fiveMinAgo}
            ");
            $result = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stats['active_users'] = $result['active_users'] ?? 0;

            // H8: Use range predicates instead of DATE() to allow index usage
            $todayStart = $this->dbTime((int) strtotime('today'));
            $tomorrowStart = $this->dbTime((int) strtotime('tomorrow'));

            // Events today
            $stmt = $this->db->pdo()->prepare("
                SELECT COUNT(*) as events_today
                FROM analytics_pro_events
                WHERE created_at >= ? AND created_at < ?
            ");
            $stmt->execute([$todayStart, $tomorrowStart]);
            $result = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stats['events_today'] = $result['events_today'] ?? 0;

            // Pageviews today
            $stmt = $this->db->pdo()->prepare("
                SELECT COUNT(*) as pageviews_today
                FROM analytics_pro_events
                WHERE event_name = 'page_view' AND created_at >= ? AND created_at < ?
            ");
            $stmt->execute([$todayStart, $tomorrowStart]);
            $result = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stats['pageviews_today'] = $result['pageviews_today'] ?? 0;

            // Average session duration today
            $stmt = $this->db->pdo()->prepare("
                SELECT AVG(duration) as avg_duration
                FROM analytics_pro_sessions
                WHERE started_at >= ? AND started_at < ? AND duration > 0
            ");
            $stmt->execute([$todayStart, $tomorrowStart]);
            $result = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stats['avg_session_duration'] = round((float) ($result['avg_duration'] ?? 0), 2);

        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error getting realtime stats: " . $e->getMessage());
        }

        return $stats;
    }

    /**
     * Get event statistics by period
     */
    public function getEventStats(string $period = 'day', int $limit = 30): array
    {
        $limit = max(1, min($limit, 365));
        $rowLimit = $limit * 100;

        $dateFormat = match ($period) {
            'hour' => '%Y-%m-%d %H:00:00',
            'day' => '%Y-%m-%d',
            'month' => '%Y-%m',
            default => '%Y-%m-%d',
        };

        // Week period needs special handling — both DBs use ISO week/year for consistency
        if ($period === 'week') {
            if ($this->db->isSqlite()) {
                // %G/%V (ISO week) require SQLite >= 3.46.0; fall back to %Y-%W for older versions
                $dateFormatExpr = version_compare($this->db->sqliteVersion(), '3.46.0', '>=')
                    ? "strftime('%G-W%V', local_at)"
                    : "strftime('%Y-W%W', local_at)";
            } else {
                $dateFormatExpr = "DATE_FORMAT(local_at, '%x-W%v')";
            }
        } else {
            $dateFormatExpr = $this->db->dateFormatExpression('local_at', $dateFormat);
        }
        $intervalExpr = match ($period) {
            'hour' => $this->db->dateSubExpression('hours', 24),
            'day' => $this->db->dateSubExpression('days', $limit),
            'week' => $this->db->dateSubExpression('weeks', $limit),
            'month' => $this->db->dateSubExpression('months', $limit),
            default => $this->db->dateSubExpression('days', $limit),
        };

        try {
            $shift = $this->siteTimeShift();
            $localTimeExpr = $this->db->isSqlite()
                ? "datetime(created_at, '" . sprintf('%+d', $shift) . " seconds')"
                : "DATE_ADD(created_at, INTERVAL {$shift} SECOND)";
            $stmt = $this->db->pdo()->prepare("
                SELECT
                    {$dateFormatExpr} as period,
                    event_name,
                    COUNT(*) as count,
                    COUNT(DISTINCT session_id) as unique_sessions,
                    COUNT(DISTINCT user_id) as unique_users
                FROM (
                    SELECT {$localTimeExpr} AS local_at, event_name, session_id, user_id
                    FROM analytics_pro_events
                    WHERE created_at >= {$intervalExpr}
                ) events
                GROUP BY period, event_name
                ORDER BY period DESC, count DESC
                LIMIT ?
            ");

            $stmt->execute([$rowLimit]);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);

        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error getting event stats: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Get top events by category
     */
    public function getTopEventsByCategory(string $category, int $limit = 10): array
    {
        try {
            $thirtyDaysAgo = $this->db->dateSubExpression('days', 30);
            $stmt = $this->db->pdo()->prepare("
                SELECT
                    event_name,
                    COUNT(*) as count,
                    COUNT(DISTINCT session_id) as unique_sessions,
                    MAX(created_at) as last_occurrence
                FROM analytics_pro_events
                WHERE category = ? AND created_at >= {$thirtyDaysAgo}
                GROUP BY event_name
                ORDER BY count DESC
                LIMIT ?
            ");

            $stmt->execute([$category, $limit]);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);

        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error getting top events: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Get user journey (events for a session)
     */
    public function getUserJourney(string $sessionId): array
    {
        try {
            $stmt = $this->db->pdo()->prepare("
                SELECT *
                FROM analytics_pro_events
                WHERE session_id = ?
                ORDER BY created_at ASC
            ");

            $stmt->execute([$sessionId]);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);

        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error getting user journey: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Get conversion funnel analysis
     */
    public function getFunnelAnalysis(array $steps): array
    {
        $results = [];
        $previousCount = null;

        try {
            $thirtyDaysAgo = $this->db->dateSubExpression('days', 30);
            foreach ($steps as $step) {
                $stmt = $this->db->pdo()->prepare("
                    SELECT COUNT(DISTINCT session_id) as count
                    FROM analytics_pro_events
                    WHERE event_name = ? AND created_at >= {$thirtyDaysAgo}
                ");

                $stmt->execute([$step]);
                $result = $stmt->fetch(\PDO::FETCH_ASSOC);
                $count = $result['count'] ?? 0;

                $results[] = [
                    'step' => $step,
                    'count' => $count,
                    'conversion_rate' => $previousCount ? ($count / $previousCount) * 100 : 100,
                    'drop_off' => $previousCount ? (($previousCount - $count) / $previousCount) * 100 : 0,
                ];

                $previousCount = $count;
            }

        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error getting funnel analysis: " . $e->getMessage());
        }

        return $results;
    }

    /**
     * Prefix a value that a spreadsheet would treat as a formula with a single
     * quote, so it is rendered as literal text (CSV/formula injection guard).
     */
    private static function csvSafe(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
    }

    /**
     * Export events to CSV
     *
     * `date_from` and `date_to` are in the site time zone; a `date_to` without
     * a time includes that whole day.
     */
    public function exportToCSV(array $filters = []): string
    {
        $query = "SELECT * FROM analytics_pro_events WHERE 1=1";
        $params = [];

        foreach (['date_from' => '>=', 'date_to' => '<='] as $filter => $operator) {
            if (empty($filters[$filter])) {
                continue;
            }
            $value = (string) $filters[$filter];
            $dayEnd = $filter === 'date_to' && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 ? ' 23:59:59' : '';
            $timestamp = strtotime($value . $dayEnd);
            if ($timestamp === false) {
                return '';
            }
            $query .= " AND created_at {$operator} ?";
            $params[] = $this->dbTime($timestamp);
        }

        if (!empty($filters['event_name'])) {
            $query .= " AND event_name = ?";
            $params[] = $filters['event_name'];
        }

        if (!empty($filters['category'])) {
            $query .= " AND category = ?";
            $params[] = $filters['category'];
        }

        $query .= " ORDER BY created_at DESC LIMIT 10000";

        try {
            $stmt = $this->db->pdo()->prepare($query);
            $stmt->execute($params);

            // M10: Cursor-based export — stream rows instead of fetchAll()
            $csv = fopen('php://temp', 'r+');
            $headerWritten = false;

            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                if (!$headerWritten) {
                    fputcsv($csv, array_keys($row), escape: '');
                    $headerWritten = true;
                }
                // Neutralise CSV/formula injection: fields like label, referrer
                // and user_agent are attacker-controlled (HTTP headers, search
                // queries). A value starting with = + - @ (or tab/CR) is run as
                // a formula by Excel/Sheets when the admin opens the export, so
                // prefix those with a single quote to force text.
                fputcsv($csv, array_map([self::class, 'csvSafe'], $row), escape: '');
            }

            rewind($csv);
            $output = stream_get_contents($csv);
            fclose($csv);

            return $output;

        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error exporting to CSV: " . $e->getMessage());
            return '';
        }
    }

    /**
     * Get device statistics
     */
    public function getDeviceStats(int $days = 30): array
    {
        try {
            $days = max(1, $days);
            $dateThreshold = $this->db->dateSubExpression('days', $days);
            $stmt = $this->db->pdo()->query("
                SELECT
                    device_type,
                    COUNT(*) as count,
                    COUNT(DISTINCT session_id) as unique_sessions,
                    ROUND(AVG(duration), 2) as avg_session_duration
                FROM analytics_pro_sessions
                WHERE started_at >= {$dateThreshold}
                GROUP BY device_type
                ORDER BY count DESC
            ");
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);

        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error getting device stats: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Get browser statistics
     */
    public function getBrowserStats(int $days = 30): array
    {
        try {
            $days = max(1, $days);
            $dateThreshold = $this->db->dateSubExpression('days', $days);
            $stmt = $this->db->pdo()->query("
                SELECT
                    browser,
                    COUNT(*) as count,
                    COUNT(DISTINCT session_id) as unique_sessions
                FROM analytics_pro_sessions
                WHERE started_at >= {$dateThreshold}
                GROUP BY browser
                ORDER BY count DESC
            ");
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);

        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error getting browser stats: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Delete events older than the given number of days, and the sessions with
     * no activity since. 0 or less means "never": nothing is deleted.
     */
    public function cleanup(int $days = 90): int
    {
        $deleted = 0;
        $this->purge($days, 0, $deleted);
        return $deleted;
    }

    /**
     * Days to keep the data for: the "data retention" of Admin > Analytics >
     * Settings. 0 = keep for ever, also when the setting cannot be read.
     */
    public function retentionDays(): int
    {
        $value = $this->analyticsSetting('data_retention_days');
        return $value !== null && ctype_digit($value) ? (int) $value : 0;
    }

    /**
     * Apply the retention period without cron: real work at most once a day,
     * in a shutdown function so that no visitor waits for it.
     */
    public function scheduleCleanup(?string $marker = null): void
    {
        $marker ??= self::cleanupMarker();
        if ((int) @file_get_contents($marker) <= time()) {
            register_shutdown_function(fn () => $this->cleanupIfDue($marker));
        }
    }

    public static function cleanupMarker(): string
    {
        return dirname(__DIR__, 3) . '/storage/tmp/analytics-pro-cleanup.next';
    }

    public function cleanupIfDue(string $marker, int $timeBudget = 2): void
    {
        $handle = @fopen($marker, 'c+');
        if ($handle === false) {
            return;
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB) || (int) stream_get_contents($handle) > time()) {
                return;
            }
            $deleted = 0;
            $done = $this->purge($this->retentionDays(), $timeBudget, $deleted);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) (time() + ($done ? self::CLEANUP_INTERVAL : self::CLEANUP_RESUME)));
        } finally {
            fclose($handle);
        }
    }

    /**
     * Short batches, so that a large backlog never holds a long write lock.
     *
     * @return bool False when the time budget ran out before the end.
     */
    private function purge(int $days, int $timeBudget, int &$deleted): bool
    {
        if ($days <= 0) {
            return true;
        }
        $deadline = $timeBudget > 0 ? microtime(true) + $timeBudget : null;

        try {
            $threshold = $this->db->dateSubExpression('days', $days);
            $steps = [
                // Dimensions first: not every older install has the cascade.
                ["SELECT id FROM analytics_pro_events WHERE created_at < {$threshold}", [
                    'DELETE FROM analytics_pro_dimensions WHERE event_id IN (%s)',
                    'DELETE FROM analytics_pro_events WHERE id IN (%s)',
                ]],
                // By last activity: a visit still going on keeps its row.
                ["SELECT id FROM analytics_pro_sessions WHERE last_activity < {$threshold}", [
                    'DELETE FROM analytics_pro_sessions WHERE id IN (%s)',
                ]],
            ];
            foreach ($steps as [$select, $deletes]) {
                while (true) {
                    if ($deadline !== null && microtime(true) >= $deadline) {
                        return false;
                    }
                    $ids = $this->db->pdo()->query($select . ' LIMIT ' . self::CLEANUP_BATCH)->fetchAll(\PDO::FETCH_COLUMN);
                    if ($ids === []) {
                        break;
                    }
                    $in = implode(',', array_map(intval(...), $ids));
                    $count = 0;
                    foreach ($deletes as $delete) {
                        $count = (int) $this->db->pdo()->exec(sprintf($delete, $in));
                    }
                    if ($count === 0) {
                        break;
                    }
                    $deleted += $count;
                }
            }
        } catch (\Throwable $e) {
            error_log("Analytics Pro: Error cleaning up data: " . $e->getMessage());
        }
        return true;
    }

    /**
     * Detect device type
     */
    private function detectDeviceType(string $userAgent): string
    {
        if (preg_match('/tablet|ipad/i', $userAgent)) {
            return 'tablet';
        }
        if (preg_match('/mobile|android|iphone/i', $userAgent)) {
            return 'mobile';
        }
        return 'desktop';
    }

    /**
     * Detect browser
     */
    private function detectBrowser(string $userAgent): string
    {
        // Edge and Opera also carry "Chrome" and "Safari": test them first.
        return match (true) {
            preg_match('/\bEdg(e|A|iOS)?\//', $userAgent) === 1 => 'Edge',
            preg_match('/\bOPR\/|Opera/', $userAgent) === 1 => 'Opera',
            str_contains($userAgent, 'Firefox') => 'Firefox',
            str_contains($userAgent, 'Chrome') => 'Chrome',
            str_contains($userAgent, 'Safari') => 'Safari',
            default => 'Unknown',
        };
    }
}
