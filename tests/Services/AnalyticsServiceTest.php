<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/TempQueryCache.php';

use App\Controllers\Admin\AnalyticsController;
use App\Services\AnalyticsService;
use App\Support\Database;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;

/** Retention, settings form, anonymisation, bots and visit duration. */
final class AnalyticsServiceTest extends TestCase
{
    private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0 Safari/537.36';

    private Database $db;
    private Closure $restoreCache;
    private array $session;
    private string $marker;

    protected function setUp(): void
    {
        $this->restoreCache = TempQueryCache::install();
        $this->session = $_SESSION ?? [];
        $_SESSION = ['csrf' => 'analytics-test'];
        $this->marker = sys_get_temp_dir() . '/cimaise-analytics-' . bin2hex(random_bytes(6));
        $this->db = new Database(database: ':memory:', isSqlite: true);
        $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
    }

    protected function tearDown(): void
    {
        ($this->restoreCache)();
        $_SESSION = $this->session;
        @unlink($this->marker);
    }

    private function service(): AnalyticsService
    {
        return new AnalyticsService($this->db->pdo());
    }

    private function setting(string $key, string $value): void
    {
        $this->db->pdo()->prepare('UPDATE analytics_settings SET setting_value = ? WHERE setting_key = ?')->execute([$value, $key]);
    }

    private function rows(string $table): int
    {
        return (int) $this->db->pdo()->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    private function visit(string $id, string $age): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO analytics_sessions(session_id, ip_hash, started_at, last_activity) VALUES(?, 'x', datetime('now', ?), datetime('now', ?))")->execute([$id, $age, $age]);
        $pdo->prepare("INSERT INTO analytics_pageviews(session_id, page_url, viewed_at) VALUES(?, '/', datetime('now', ?))")->execute([$id, $age]);
        $pdo->prepare("INSERT INTO analytics_events(session_id, event_type, occurred_at) VALUES(?, 'click', datetime('now', ?))")->execute([$id, $age]);
    }

    public function testRetentionZeroNeverDeletes(): void
    {
        $this->visit('old', '-3000 days');
        // Older versions could save a fraction, which used to count as one day.
        foreach (['0', '-5', '1.5', 'abc', '99999999'] as $value) {
            $this->setting('data_retention_days', $value);
            self::assertSame(0, $this->service()->cleanupOldData());
            self::assertSame(1, $this->rows('analytics_sessions'));
        }
    }

    public function testUnreadableSettingsNeverDecideADeletion(): void
    {
        $this->visit('old', '-3000 days');
        $this->db->pdo()->exec('DROP TABLE analytics_settings');
        self::assertSame(0, $this->service()->cleanupOldData());
        self::assertSame(1, $this->rows('analytics_sessions'));
    }

    public function testExpiredVisitsGoWithTheirRowsOnceADay(): void
    {
        $this->setting('data_retention_days', '30');
        for ($i = 0; $i < 620; $i++) {
            $this->visit('old' . $i, '-31 days');
        }
        $this->visit('recent', '-29 days');
        $this->service()->cleanupIfDue($this->marker);
        self::assertSame([1, 1, 1], [$this->rows('analytics_sessions'), $this->rows('analytics_pageviews'), $this->rows('analytics_events')]);

        $this->visit('later', '-40 days');
        $this->service()->cleanupIfDue($this->marker);
        self::assertSame(2, $this->rows('analytics_sessions'), 'already done today');
        file_put_contents($this->marker, (string) (time() - 1));
        $this->service()->cleanupIfDue($this->marker);
        self::assertSame(1, $this->rows('analytics_sessions'));
    }

    public function testAnUpdatedSiteKeepsOldVisitsUntilTheSettingsAreSaved(): void
    {
        // As after an update: the default period is stored, nobody has chosen it.
        $this->db->pdo()->exec("DELETE FROM analytics_settings WHERE setting_key = 'retention_confirmed'");
        $this->visit('old', '-400 days');
        $this->visit('recent', '-10 days');
        self::assertSame('false', $this->service()->settingsMap()['retention_confirmed']);
        $this->service()->cleanupIfDue($this->marker);
        self::assertSame(2, $this->rows('analytics_sessions'));
        self::assertEqualsWithDelta(time() + 600, (int) file_get_contents($this->marker), 5, 'looked at again soon');

        $this->service()->updateSettings(['data_retention_days' => '365']);
        self::assertSame('true', $this->service()->settingsMap()['retention_confirmed']);
        file_put_contents($this->marker, (string) (time() - 1));
        $this->service()->cleanupIfDue($this->marker);
        self::assertSame(1, $this->rows('analytics_sessions'));
    }

    public function testANewInstallationAppliesTheRetentionPeriod(): void
    {
        self::assertTrue($this->service()->retentionConfirmed());
        $mysql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.mysql.sql');
        self::assertStringContainsString("('retention_confirmed', 'true',", $mysql);
    }

    public function testAnInterruptedCleanupIsNotReportedAsDone(): void
    {
        $this->setting('data_retention_days', '30');
        for ($i = 0; $i < 620; $i++) {
            $this->visit('old' . $i, '-31 days');
        }
        // The first batch goes through, the second does not.
        $this->db->pdo()->exec("CREATE TRIGGER stop BEFORE DELETE ON analytics_sessions WHEN OLD.session_id = 'old619' BEGIN SELECT RAISE(ABORT, 'no'); END");
        $complete = true;
        self::assertSame(500, $this->service()->cleanupOldData(complete: $complete));
        self::assertFalse($complete);
        $this->service()->cleanupIfDue($this->marker);
        self::assertEqualsWithDelta(time() + 600, (int) file_get_contents($this->marker), 5);

        $this->db->pdo()->exec('DROP TRIGGER stop');
        self::assertSame(120, $this->service()->cleanupOldData(complete: $complete));
        self::assertTrue($complete);
    }

    public function testAMissingTableIsACompleteCleanupOnlyWithoutVisits(): void
    {
        $this->setting('data_retention_days', '30');
        $this->visit('old', '-31 days');
        $pdo = $this->db->pdo();
        $pdo->exec('DROP TABLE analytics_events');
        $complete = true;
        self::assertSame(0, $this->service()->cleanupOldData(complete: $complete));
        self::assertFalse($complete);
        self::assertSame(1, $this->rows('analytics_sessions'));
        $this->service()->cleanupIfDue($this->marker);
        self::assertEqualsWithDelta(time() + 600, (int) file_get_contents($this->marker), 5);

        $pdo->exec('DROP TABLE analytics_pageviews');
        $pdo->exec('DROP TABLE analytics_sessions');
        $this->service()->cleanupOldData(complete: $complete);
        self::assertTrue($complete);
    }

    public function testSavingNeverDeleteStopsACleanupAlreadyPlanned(): void
    {
        $this->setting('data_retention_days', '30');
        $this->visit('old', '-31 days');
        $service = $this->service();
        $this->setting('data_retention_days', '0');
        self::assertSame(0, $service->cleanupOldData());
        self::assertSame(1, $this->rows('analytics_sessions'));
    }

    public function testSettingsFormSwitchesTrackingOffAndOn(): void
    {
        $controller = new class($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views')) extends AnalyticsController {
            protected function ensureSession(): void {}
        };
        $save = function (array $body) use ($controller): void {
            $controller->settings((new ServerRequestFactory())->createServerRequest('POST', '/admin/analytics/settings')
                ->withParsedBody($body + ['csrf' => 'analytics-test']), new Response());
        };
        $this->db->pdo()->exec("DELETE FROM analytics_settings WHERE setting_key = 'export_enabled'");

        $save(['analytics_enabled' => 'false', 'ip_anonymization' => 'true', 'export_enabled' => 'false', 'data_retention_days' => '0', 'ip_salt' => 'stolen']);
        $service = $this->service();
        self::assertFalse($service->isEnabled());
        self::assertFalse($service->isRealtimeEnabled());
        $map = $service->settingsMap();
        self::assertSame(['false', 'true', 'false', '0'], [$map['analytics_enabled'], $map['ip_anonymization'], $map['export_enabled'], $map['data_retention_days']]);
        self::assertSame('true', $map['bot_detection_enabled'], 'a field that was not sent keeps its value');
        self::assertArrayNotHasKey('ip_salt', $map);
        self::assertNotSame('stolen', $this->db->pdo()->query("SELECT setting_value FROM analytics_settings WHERE setting_key = 'ip_salt'")->fetchColumn());

        $save(['analytics_enabled' => 'true', 'data_retention_days' => 'abc']);
        self::assertTrue($this->service()->isEnabled());
        self::assertSame('0', $this->service()->settingsMap()['data_retention_days']);
    }

    public function testTheSettingsPageHasSeparateForms(): void
    {
        $twig = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Views/admin/analytics/settings.twig');
        $depth = 0;
        preg_match_all('~<form\b|</form>~', $twig, $tags);
        foreach ($tags[0] as $tag) {
            $depth += $tag === '</form>' ? -1 : 1;
            self::assertLessThanOrEqual(1, $depth, 'nested form');
        }
        self::assertSame(0, $depth);
        self::assertLessThan(strpos($twig, '</form>'), strpos($twig, "admin.analytics.settings.save'"));
        self::assertStringNotContainsString('.disabled =', $twig);
    }

    public function testIpv6AddressesAreGroupedByNetwork(): void
    {
        $service = $this->service();
        $hash = fn (string $ip): string => (string) (new ReflectionMethod($service, 'hashIp'))->invoke($service, $ip);
        self::assertSame($hash('2001:db8:1::1'), $hash('2001:0db8:0001:ffff:0:0:0:9'));
        self::assertNotSame($hash('2001:db8:1::1'), $hash('2001:db8:2::1'));
        self::assertSame($hash('203.0.113.7'), $hash('203.0.113.200'));
        self::assertSame($hash('203.0.113.7'), $hash('::ffff:203.0.113.9'));
    }

    public function testBotsLeaveNoRowsAndNoErrors(): void
    {
        $log = $this->rows('analytics_pageviews');
        $service = $this->service();
        $bot = ['session_id' => 'bot', 'page_url' => '/', 'user_agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)', 'ip' => '66.249.66.1'];
        $service->trackPageView($bot);
        $service->trackEvent(['session_id' => 'bot', 'event_type' => 'click']);
        self::assertSame($log, $this->rows('analytics_pageviews'));
        self::assertSame([0, 0], [$this->rows('analytics_sessions'), $this->rows('analytics_events')]);

        $service->trackPageView(['session_id' => 'human', 'user_agent' => self::BROWSER] + $bot);
        $service->trackEvent(['session_id' => 'human', 'event_type' => 'click']);
        self::assertSame([1, 1, 1], [$this->rows('analytics_sessions'), $this->rows('analytics_pageviews'), $this->rows('analytics_events')]);
    }

    public function testDurationCoversTheWholeVisit(): void
    {
        $this->visit('visit', '-10 minutes');
        $this->service()->recordActivity('visit', 12);
        $row = $this->db->pdo()->query("SELECT s.duration, p.time_on_page FROM analytics_sessions s JOIN analytics_pageviews p ON p.session_id = s.session_id")->fetch(PDO::FETCH_ASSOC);
        self::assertEqualsWithDelta(600, (int) $row['duration'], 3);
        self::assertSame(12, (int) $row['time_on_page']);

        $this->visit('sleeping', '-5 hours');
        $this->service()->recordActivity('sleeping', 3);
        self::assertSame(0, (int) $this->db->pdo()->query("SELECT duration FROM analytics_sessions WHERE session_id = 'sleeping'")->fetchColumn());
        self::assertSame(0, (int) $this->db->pdo()->query("SELECT time_on_page FROM analytics_pageviews WHERE session_id = 'sleeping'")->fetchColumn());
    }

    public function testTimeGoesToThePageThatSentIt(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO analytics_sessions(session_id, ip_hash) VALUES('s', 'x')");
        // Page A, its reload, then page B.
        foreach ([1 => ['/a?x=1', 300], 2 => ['/a?x=1', 100], 3 => ['/b', 1]] as $id => [$url, $age]) {
            $pdo->prepare("INSERT INTO analytics_pageviews(id, session_id, page_url, viewed_at) VALUES(?, 's', ?, datetime('now', ?))")->execute([$id, $url, "-{$age} seconds"]);
        }
        $controller = new AnalyticsController($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views'));
        $beacon = function (array $data) use ($controller): void {
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/analytics/track');
            $request->getBody()->write((string) json_encode(['type' => 'page_end', 'session_id' => 's'] + $data));
            $request->getBody()->rewind();
            $controller->track($request, new Response());
        };
        $times = fn (): array => array_map(intval(...), $pdo->query('SELECT id, time_on_page FROM analytics_pageviews ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR));

        $beacon(['page_url' => '/a?x=1', 'time_on_page' => 99]);
        self::assertSame([1 => 0, 2 => 99, 3 => 0], $times());
        $beacon(['page_url' => '/a?x=1', 'time_on_page' => 200]);
        $beacon(['page_url' => '/never-recorded', 'time_on_page' => 7]);
        self::assertSame([1 => 200, 2 => 99, 3 => 0], $times());
        $beacon(['time_on_page' => 1]);
        self::assertSame([1 => 200, 2 => 99, 3 => 1], $times());
    }

    public function testALateBeaconDoesNotEndUpOnAReload(): void
    {
        $controller = new AnalyticsController($this->db, Twig::create(dirname(__DIR__, 2) . '/app/Views'));
        $send = function (array $data) use ($controller): void {
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/analytics/track')->withHeader('User-Agent', self::BROWSER);
            $request->getBody()->write((string) json_encode($data + ['session_id' => 's', 'page_url' => '/a', 'user_agent' => self::BROWSER]));
            $request->getBody()->rewind();
            $controller->track($request, new Response());
        };
        $send(['type' => 'pageview', 'view_id' => 'view_1']);
        $send(['type' => 'pageview', 'view_id' => 'view_2']);
        $send(['type' => 'page_end', 'view_id' => 'view_1', 'time_on_page' => 3]);
        $send(['type' => 'heartbeat', 'view_id' => 'unknown', 'time_on_page' => 9]);
        self::assertSame(
            ['view_1' => 3, 'view_2' => 0],
            array_map(intval(...), $this->db->pdo()->query('SELECT view_id, time_on_page FROM analytics_pageviews ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR))
        );
    }

    public function testEngagementListsDownloadedPhotos(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO categories(id, name, slug) VALUES(990, 'C', 'c990');
            INSERT INTO albums(id, title, slug, category_id) VALUES(990, 'Album', 'a990', 990);
            INSERT INTO images(id, album_id, original_path, file_hash, width, height, mime, caption) VALUES(990, 990, '/storage/originals/x.jpg', 'x', 1, 1, 'image/jpeg', 'Sunset')");
        $this->visit('v', '-1 minutes');
        $pdo->exec("INSERT INTO analytics_events(session_id, event_type, image_id, album_id) VALUES('v', 'download', 990, 990)");
        $stats = json_encode($this->service()->getEngagementStats(date('Y-m-d', time() - 86400), date('Y-m-d', time() + 86400)));
        self::assertStringContainsString('Sunset', (string) $stats);
    }
}
