<?php

declare(strict_types=1);

use App\Support\Database;
use CimaiseAnalyticsPro\AnalyticsPro;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/TempQueryCache.php';
require_once __DIR__ . '/../Support/TestFilesystem.php';
require_once __DIR__ . '/../../plugins/cimaise-analytics-pro/src/AnalyticsPro.php';

final class AnalyticsProTest extends TestCase
{
    private string $dir;
    private Closure $restoreCache;
    private Database $db;
    private string $timezone;
    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        $this->server = $_SERVER;
        $this->restoreCache = TempQueryCache::install();
        $this->dir = sys_get_temp_dir() . '/cimaise_apro_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        copy(dirname(__DIR__, 2) . '/database/template.sqlite', $this->dir . '/db.sqlite');
        $this->db = new Database(database: $this->dir . '/db.sqlite', isSqlite: true);
        $this->db->pdo()->exec('PRAGMA foreign_keys = ON');
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11) Chrome/140.0 Safari/537.36 Edg/140.0';
        $_SERVER['HTTP_REFERER'] = 'https://search.test/find?q=private+words';
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        $_SERVER = $this->server;
        $_SESSION = [];
        ($this->restoreCache)();
        TestFilesystem::remove($this->dir);
    }

    public function testTableCreationIsRetriedAfterAFailure(): void
    {
        $this->uninstall();
        // A view with the name of a table makes its creation and indexes fail.
        $this->db->pdo()->exec('CREATE VIEW analytics_pro_events AS SELECT 1 AS x');
        self::assertFalse((new AnalyticsPro($this->db))->trackEvent('probe'));
        self::assertFalse($this->marker(), 'a failed creation must not be recorded as done');

        $this->db->pdo()->exec('DROP VIEW analytics_pro_events');
        self::assertTrue((new AnalyticsPro($this->db))->trackEvent('probe'));
        self::assertSame(1, $this->rows('events'));
        self::assertSame('1', $this->marker());
    }

    public function testTablesMissingBehindTheMarkerAreCreatedAgain(): void
    {
        $analytics = new AnalyticsPro($this->db);
        foreach (['dimensions', 'events', 'sessions'] as $table) {
            $this->db->pdo()->exec('DROP TABLE analytics_pro_' . $table);
        }
        self::assertTrue($analytics->trackEvent('probe'));
        self::assertSame(1, $this->rows('events'));
    }

    public function testARetryInsideACallersTransactionDoesNotDuplicate(): void
    {
        $analytics = new AnalyticsPro($this->db);
        $this->db->pdo()->exec('DROP TABLE analytics_pro_dimensions');
        $this->db->pdo()->beginTransaction();
        self::assertTrue($analytics->trackEvent('page_view', ['dimensions' => ['variant' => 'B']]));
        $this->db->pdo()->commit();
        self::assertSame([1, 1, 1], [$this->rows('events'), $this->rows('sessions'), $this->rows('dimensions')]);
        self::assertSame(1, (int) $this->db->query('SELECT pageviews FROM analytics_pro_sessions')->fetchColumn());

        // A failed attempt leaves the work of the caller alone.
        $this->db->pdo()->exec("CREATE TRIGGER reject BEFORE INSERT ON analytics_pro_events BEGIN SELECT RAISE(ABORT, 'no'); END");
        $this->db->pdo()->beginTransaction();
        $this->retention('77');
        self::assertFalse($analytics->trackEvent('search'));
        $this->db->pdo()->commit();
        self::assertSame(77, $analytics->retentionDays());
        self::assertSame(1, (int) $this->db->query('SELECT events_count FROM analytics_pro_sessions')->fetchColumn());
    }

    public function testSessionRowsAndEventsStayTogether(): void
    {
        $analytics = new AnalyticsPro($this->db);
        // The event cannot be stored: no session may be left behind.
        $this->db->pdo()->exec("CREATE TRIGGER reject BEFORE INSERT ON analytics_pro_events BEGIN SELECT RAISE(ABORT, 'no'); END");
        self::assertFalse($analytics->trackEvent('page_view'));
        self::assertSame(0, $this->rows('sessions'));
        self::assertArrayNotHasKey('analytics_session_id', $_SESSION);
        $this->db->pdo()->exec('DROP TRIGGER reject');

        self::assertTrue($analytics->trackEvent('page_view', ['dimensions' => ['variant' => 'B']]));
        self::assertTrue($analytics->trackEvent('search'));
        $session = $this->db->query('SELECT * FROM analytics_pro_sessions')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $session);
        self::assertSame([1, 2], [(int) $session[0]['pageviews'], (int) $session[0]['events_count']]);
        self::assertSame(1, (int) $this->db->query('SELECT event_id FROM analytics_pro_dimensions')->fetchColumn());

        // The row is gone (retention clean-up) but the visitor still has the id.
        $this->db->pdo()->exec('DELETE FROM analytics_pro_sessions');
        self::assertTrue($analytics->trackEvent('search'));
        self::assertSame(1, $this->rows('sessions'));
    }

    public function testRetention(): void
    {
        $analytics = new AnalyticsPro($this->db);
        $this->oldVisit('old', 400, 400);
        $this->oldVisit('returning', 400, 1);
        $this->oldVisit('recent', 10, 10);
        $marker = $this->dir . '/cleanup.next';

        $this->retention('0');
        $analytics = new AnalyticsPro($this->db);
        self::assertSame(0, $analytics->retentionDays());
        $analytics->cleanupIfDue($marker);
        self::assertSame(0, $analytics->cleanup(0));
        self::assertSame([3, 3, 3], [$this->rows('events'), $this->rows('sessions'), $this->rows('dimensions')]);

        // Setting missing or unreadable: never a reason to delete.
        $this->db->pdo()->exec("DELETE FROM analytics_settings WHERE setting_key = 'data_retention_days'");
        self::assertSame(0, (new AnalyticsPro($this->db))->retentionDays());

        $this->db->pdo()->exec("INSERT INTO analytics_settings (setting_key, setting_value) VALUES ('data_retention_days', '365')");
        $analytics = new AnalyticsPro($this->db);
        $analytics->cleanupIfDue($marker);
        self::assertSame(3, $this->rows('events'), 'already done today');
        unlink($marker);
        $analytics->cleanupIfDue($marker);
        self::assertSame(['recent'], $this->db->query('SELECT session_id FROM analytics_pro_events')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(['recent', 'returning'], $this->db->query('SELECT session_id FROM analytics_pro_sessions ORDER BY session_id')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(1, $this->rows('dimensions'));
        self::assertGreaterThan(time() + 80000, (int) file_get_contents($marker));
    }

    public function testAnUpdatedSiteKeepsItsDataUntilTheRetentionIsConfirmed(): void
    {
        $this->oldVisit('old', 400, 400);
        $this->retention('365');
        $this->db->pdo()->exec("DELETE FROM analytics_settings WHERE setting_key = 'retention_confirmed'");
        $marker = $this->dir . '/cleanup.next';
        $analytics = new AnalyticsPro($this->db);
        $analytics->cleanupIfDue($marker);
        self::assertSame(1, $this->rows('events'));
        self::assertEqualsWithDelta(time() + 600, (int) file_get_contents($marker), 5);

        // What saving the analytics settings does.
        $this->db->pdo()->exec("INSERT INTO analytics_settings (setting_key, setting_value) VALUES ('retention_confirmed', 'true')");
        unlink($marker);
        $analytics->cleanupIfDue($marker);
        self::assertSame(0, $this->rows('events'));
    }

    public function testCleanupReadsTheSettingAgainAndRetriesSoonAfterAnError(): void
    {
        $this->oldVisit('old', 400, 400);
        $marker = $this->dir . '/cleanup.next';
        $analytics = new AnalyticsPro($this->db);
        $this->retention('365');
        $analytics->trackEvent('probe'); // loads the settings
        $this->retention('0');
        $analytics->cleanupIfDue($marker);
        self::assertSame(2, $this->rows('events'));

        $this->retention('365');
        $this->db->pdo()->exec("CREATE TRIGGER stop BEFORE DELETE ON analytics_pro_sessions BEGIN SELECT RAISE(ABORT, 'no'); END");
        unlink($marker);
        $analytics->cleanupIfDue($marker);
        self::assertSame(1, $this->rows('events'));
        self::assertEqualsWithDelta(time() + 600, (int) file_get_contents($marker), 5);
    }

    public function testAMissingTableDoesNotPostponeTheCleanupForADay(): void
    {
        $this->oldVisit('old', 400, 400);
        $this->retention('365');
        $analytics = new AnalyticsPro($this->db);
        $this->db->pdo()->exec('DROP TABLE analytics_pro_dimensions');
        $marker = $this->dir . '/cleanup.next';
        $analytics->cleanupIfDue($marker);
        self::assertSame(1, $this->rows('events'));
        self::assertEqualsWithDelta(time() + 600, (int) file_get_contents($marker), 5);
    }

    public function testCleanupDoesNotWaitForALockBeyondItsBudget(): void
    {
        $this->oldVisit('old', 400, 400);
        $this->retention('365');
        $analytics = new AnalyticsPro($this->db);
        $writer = new Database(database: $this->dir . '/db.sqlite', isSqlite: true);
        $writer->pdo()->beginTransaction();
        $marker = $this->dir . '/cleanup.next';
        $start = microtime(true);
        $analytics->cleanupIfDue($marker, 1);
        self::assertLessThan(10, microtime(true) - $start);
        $writer->pdo()->rollBack();
        self::assertSame(1, $this->rows('events'));
        self::assertLessThan(time() + 700, (int) file_get_contents($marker));
        self::assertSame(30000, (int) $this->db->query('PRAGMA busy_timeout')->fetchColumn());
    }

    public function testEventsAreGroupedWithTheOffsetOfTheirOwnDay(): void
    {
        date_default_timezone_set('Europe/Rome');
        $zone = new DateTimeZone('Europe/Rome');
        // Summer and winter offsets of the last year, whatever today is.
        $moments = [];
        foreach ($zone->getTransitions(time() - 300 * 86400, time()) as $period) {
            $moments[$period['offset']] = $period['ts'] + 86400;
        }
        self::assertCount(2, $moments);
        $expected = [];
        foreach ($moments as $offset => $moment) {
            // 23:30 UTC is always the next day there; 22:30 only in summer.
            foreach (['22:30:00', '23:30:00'] as $time) {
                $at = gmdate('Y-m-d ', $moment) . $time;
                $this->db->execute("INSERT INTO analytics_pro_events (event_name, created_at) VALUES ('page_view', ?)", [$at]);
                $day = date('Y-m-d', (int) strtotime($at . ' UTC'));
                $expected[$day] = ($expected[$day] ?? 0) + 1;
            }
        }
        $periods = array_map(intval(...), array_column((new AnalyticsPro($this->db))->getEventStats('day', 365), 'count', 'period'));
        ksort($periods);
        ksort($expected);
        self::assertSame($expected, $periods);
        self::assertCount(3, $expected);
    }

    public function testDaysFollowTheSiteTimeZone(): void
    {
        // Far from UTC, so that "today" differs from the UTC day for most of it.
        foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'UTC'] as $zone) {
            date_default_timezone_set($zone);
            $this->db->pdo()->exec('DELETE FROM analytics_pro_events');
            $analytics = new AnalyticsPro($this->db);
            $midnight = (int) strtotime('today');
            foreach ([$midnight - 1, $midnight, time()] as $moment) {
                $this->db->execute("INSERT INTO analytics_pro_events (event_name, created_at) VALUES ('page_view', ?)", [gmdate('Y-m-d H:i:s', $moment)]);
            }
            self::assertSame(2, (int) $analytics->getRealtimeStats()['events_today'], $zone);
            $periods = array_column($analytics->getEventStats('day', 5), 'count', 'period');
            self::assertSame([date('Y-m-d') => 2, date('Y-m-d', $midnight - 1) => 1], array_map(intval(...), $periods), $zone);
            $csv = $analytics->exportToCSV(['date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d')]);
            self::assertSame(3, substr_count($csv, "\n"), $zone);
        }
    }

    public function testPersonalDataFollowsTheAnonymisationSetting(): void
    {
        (new AnalyticsPro($this->db))->trackEvent('page_view', ['label' => str_repeat('é', 400)]);
        $event = $this->db->query('SELECT * FROM analytics_pro_events')->fetch(PDO::FETCH_ASSOC);
        self::assertSame([null, 'https://search.test', 'Edge', 'desktop'], [$event['user_agent'], $event['referrer'], $event['browser'], $event['device_type']]);
        self::assertSame(255, mb_strlen($event['label']));

        $this->db->pdo()->exec("UPDATE analytics_settings SET setting_value = 'false' WHERE setting_key = 'ip_anonymization'");
        (new AnalyticsPro($this->db))->trackEvent('search');
        $event = $this->db->query("SELECT * FROM analytics_pro_events WHERE event_name = 'search'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame([$_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_REFERER']], [$event['user_agent'], $event['referrer']]);

        (new AnalyticsPro($this->db))->trackEvent('page_view', ['referrer' => '']);
        self::assertNull($this->db->query("SELECT referrer FROM analytics_pro_events ORDER BY id DESC LIMIT 1")->fetchColumn(), 'a direct visit');
    }

    public function testUninstallRemovesEverythingAndReinstallWorks(): void
    {
        (new AnalyticsPro($this->db))->trackEvent('probe');
        $this->uninstall();
        self::assertSame([], $this->db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'analytics_pro_%'")->fetchAll(PDO::FETCH_COLUMN));
        self::assertFalse($this->marker());
        self::assertGreaterThan(0, (int) $this->db->query('SELECT COUNT(*) FROM analytics_settings')->fetchColumn(), 'core analytics untouched');

        $install = require dirname(__DIR__, 2) . '/plugins/cimaise-analytics-pro/install.php';
        // A seed that stops half way leaves nothing behind.
        $this->db->pdo()->exec('CREATE TABLE analytics_pro_funnels (id INTEGER PRIMARY KEY, name TEXT, description TEXT, steps TEXT, is_active INTEGER)');
        $this->db->pdo()->exec("CREATE TRIGGER stop BEFORE INSERT ON analytics_pro_funnels WHEN NEW.name LIKE 'User%' BEGIN SELECT RAISE(ABORT, 'no'); END");
        self::assertFalse($install($this->db)['success']);
        self::assertSame(0, $this->rows('funnels'));
        $this->db->pdo()->exec('DROP TABLE analytics_pro_funnels');
        self::assertTrue($install($this->db)['success']);
        self::assertTrue($install($this->db)['success']);
        self::assertSame(3, $this->rows('funnels'), 'default funnels are not duplicated');
        self::assertTrue((new AnalyticsPro($this->db))->trackEvent('probe'));
    }

    private function uninstall(): void
    {
        $uninstall = require dirname(__DIR__, 2) . '/plugins/cimaise-analytics-pro/uninstall.php';
        self::assertTrue($uninstall($this->db)['success']);
        (new ReflectionProperty(AnalyticsPro::class, 'tablesEnsured'))->setValue(null, []);
    }

    private function oldVisit(string $id, int $startedDaysAgo, int $activeDaysAgo): void
    {
        $at = static fn (int $days): string => gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $this->db->execute('INSERT INTO analytics_pro_sessions (session_id, started_at, last_activity) VALUES (?, ?, ?)', [$id, $at($startedDaysAgo), $at($activeDaysAgo)]);
        $this->db->execute("INSERT INTO analytics_pro_events (event_name, session_id, created_at) VALUES ('probe', ?, ?)", [$id, $at($startedDaysAgo)]);
        $this->db->execute("INSERT INTO analytics_pro_dimensions (event_id, dimension_name) VALUES (?, 'd')", [$this->db->pdo()->lastInsertId()]);
    }

    private function retention(string $days): void
    {
        $this->db->execute("UPDATE analytics_settings SET setting_value = ? WHERE setting_key = 'data_retention_days'", [$days]);
    }

    private function marker(): string|false
    {
        $value = $this->db->query("SELECT value FROM settings WHERE `key` = 'plugin_analytics_pro_schema'")->fetchColumn();
        return $value === false ? false : (string) $value;
    }

    private function rows(string $table): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM analytics_pro_' . $table)->fetchColumn();
    }
}
