<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\AnalyticsService;
use App\Support\Database;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

class DashboardController extends BaseController
{
    public function __construct(private readonly Database $db, private readonly Twig $view)
    {
        parent::__construct();
    }

    public function index(Request $request, Response $response): Response
    {
        if (!isset($_SESSION['admin_id'])) {
            return $response->withHeader('Location', $this->redirect('/admin/login'))->withStatus(302);
        }

        (new \App\Services\DataRepairService($this->db))->runPending();

        return $this->view->render($response, 'admin/dashboard.twig', [
            'userId' => $_SESSION['admin_id'],
            'userName' => $_SESSION['admin_name'] ?? '',
            'stats' => $this->gatherStats(),
            'recentAlbums' => $this->dashboardAlbums(),
            'largestAlbums' => $this->dashboardAlbums(bySize: true),
            'analytics' => $this->analytics(),
        ]);
    }

    /**
     * Analytics snapshot for the dashboard. Returns null when analytics is
     * disabled or has no data, so the template can hide the block entirely.
     *
     * @return array<string, mixed>|null
     */
    private function analytics(): ?array
    {
        try {
            $svc = new AnalyticsService($this->db->pdo());
            if (!$svc->isEnabled()) {
                return null;
            }
            $stats = $svc->getDashboardStats();

            // 7-day trend computed from the raw tables (the pre-aggregated
            // daily summary is only populated by the analytics:summarize cron,
            // so it can't be relied on here). getChartsData() is cross-DB safe.
            $today = date('Y-m-d');
            $start = date('Y-m-d', strtotime('-6 days'));
            $charts = $svc->getChartsData($start, $today);

            $pvByDate = [];
            foreach (($charts['pageviews'] ?? []) as $r) {
                $pvByDate[(string) $r['date']] = (int) $r['pageviews'];
            }
            $sessByDate = [];
            foreach (($charts['sessions'] ?? []) as $r) {
                $sessByDate[(string) $r['date']] = (int) $r['sessions'];
            }

            $series = [];
            for ($i = 6; $i >= 0; $i--) {
                $d = date('Y-m-d', strtotime("-{$i} days"));
                $series[] = [
                    'date' => $d,
                    'pv' => $pvByDate[$d] ?? 0,
                    'sessions' => $sessByDate[$d] ?? 0,
                ];
            }
            $pv7 = array_sum(array_column($series, 'pv'));
            $sess7 = array_sum(array_column($series, 'sessions'));
            $maxPv = max(array_column($series, 'pv'));

            // Top pages over the same 7-day window.
            $topPages = [];
            try {
                // Group by page_url alone (one row per URL even if its title
                // changed) and pick a representative title with MAX(). MAX()
                // also keeps page_title an aggregate, so this stays portable
                // under MySQL's ONLY_FULL_GROUP_BY.
                $stmt = $this->db->pdo()->prepare(
                    'SELECT page_url, MAX(page_title) AS page_title, COUNT(*) AS views
                     FROM analytics_pageviews
                     WHERE viewed_at >= ? AND viewed_at < ?
                     GROUP BY page_url
                     ORDER BY views DESC LIMIT 5'
                );
                $stmt->execute([$start . ' 00:00:00', date('Y-m-d 00:00:00', strtotime('+1 day'))]);
                $topPages = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable) {
                $topPages = [];
            }

            return [
                'realtime' => $stats['realtime'] ?? ['active_sessions' => 0, 'pageviews_24h' => 0],
                'top_pages' => $topPages,
                'series' => $series,
                'pv7' => $pv7,
                'sess7' => $sess7,
                'max_pv' => max(1, $maxPv),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Real counts for the dashboard KPI blocks. Defensive: any failure degrades
     * to zeros rather than breaking the page.
     *
     * @return array<string, int|string>
     */
    private function gatherStats(): array
    {
        $pdo = $this->db->pdo();
        $count = function (string $sql) use ($pdo): int {
            try {
                return (int) $pdo->query($sql)->fetchColumn();
            } catch (\Throwable) {
                return 0;
            }
        };

        $albums = $count('SELECT COUNT(*) FROM albums');
        $published = $count('SELECT COUNT(*) FROM albums WHERE is_published = 1');
        $bytes = 0;
        try {
            $bytes = (int) $pdo->query('SELECT COALESCE(SUM(size_bytes), 0) FROM image_variants')->fetchColumn();
        } catch (\Throwable) {
            $bytes = 0;
        }

        return [
            'albums' => $albums,
            'published' => $published,
            'drafts' => max(0, $albums - $published),
            'photos' => $count('SELECT COUNT(*) FROM images'),
            'categories' => $count('SELECT COUNT(*) FROM categories'),
            'collections' => $count('SELECT COUNT(*) FROM collections'),
            'tags' => $count('SELECT COUNT(*) FROM tags'),
            'storage_bytes' => $bytes,
            'storage_human' => $this->humanBytes($bytes),
        ];
    }

    /**
     * Album previews ordered by last edit or photo count.
     *
     * @return array<int, array<string, mixed>>
     */
    private function dashboardAlbums(bool $bySize = false, int $limit = 4): array
    {
        $pdo = $this->db->pdo();
        try {
            $order = $bySize ? 'photo_count DESC' : 'touched_at DESC';
            $stmt = $pdo->prepare(
                'SELECT a.id, a.title, a.is_published, a.is_nsfw,
                        (SELECT COUNT(*) FROM images photos WHERE photos.album_id = a.id) AS photo_count,
                        COALESCE(a.updated_at, a.created_at) AS touched_at,
                        iv.path AS cover_path
                 FROM albums a
                 LEFT JOIN images i ON i.id = a.cover_image_id
                 LEFT JOIN image_variants iv ON iv.id = (
                     SELECT iv2.id FROM image_variants iv2
                     WHERE iv2.image_id = i.id AND iv2.variant = \'sm\'
                     ORDER BY CASE iv2.format WHEN \'jpg\' THEN 1 WHEN \'webp\' THEN 2 WHEN \'avif\' THEN 3 ELSE 4 END, iv2.id
                     LIMIT 1
                 )
                 ORDER BY ' . $order . ', a.id DESC
                 LIMIT ?'
            );
            // Bind LIMIT as an explicit integer placeholder. With
            // ATTR_EMULATE_PREPARES=false a string bind would send a quoted LIMIT and
            // fail on MySQL, so PARAM_INT keeps it portable (SQLite + MySQL).
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function humanBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 MB';
        }
        $mb = $bytes / 1048576;
        if ($mb < 1024) {
            return number_format($mb, $mb < 10 ? 1 : 0, ',', '.') . ' MB';
        }
        return number_format($mb / 1024, 1, ',', '.') . ' GB';
    }
}
