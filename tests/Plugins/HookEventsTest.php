<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/** Every event the analytics plugin listens to is fired by the application. */
final class HookEventsTest extends TestCase
{
    private const EMAIL = 'admin@hooks.test';
    private const PASSWORD = 'Hooks-Test-123!';

    private AppSandbox $sandbox;
    private string $csrf;

    protected function setUp(): void
    {
        $this->sandbox = AppSandbox::create();
        $this->sandbox->startServer();
        $this->sandbox->installThroughWizard(self::EMAIL, self::PASSWORD, 'Hooks Site');
        $this->sandbox->forgetCookies();
        $this->sandbox->request('/admin/login', ['csrf' => $this->token('/admin/login'), 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        $this->csrf = $this->token('/admin/tags/create');
    }

    protected function tearDown(): void
    {
        $this->sandbox->destroy();
    }

    public function testContentAndVisitorEventsReachThePlugin(): void
    {
        $db = $this->sandbox->database();
        $this->post('/admin/tags', ['name' => 'Hook Tag']);
        $this->post('/admin/categories', ['name' => 'Hook Category']);
        $category = (int) $db->query("SELECT id FROM categories WHERE name = 'Hook Category'")->fetchColumn();
        $album = ['title' => 'Hook Album', 'category_id' => $category, 'categories' => [$category], 'is_published' => 1, 'allow_downloads' => 1];
        $this->post('/admin/albums', $album);
        $id = (int) $db->query("SELECT id FROM albums WHERE title = 'Hook Album'")->fetchColumn();
        self::assertGreaterThan(0, $id);
        $this->post('/admin/albums/' . $id, ['title' => 'Hook Album 2', 'password' => 'secret-pass'] + $album);

        $image = $this->uploadImage($id, 1);
        $second = $this->uploadImage($id, 2);
        $third = $this->uploadImage($id, 3);

        // Visitor events, as the tracker of the public pages sends them.
        $this->json('/api/analytics/track', ['type' => 'pageview', 'session_id' => 's1', 'page_url' => '/album/x', 'page_type' => 'album', 'album_id' => $id, 'page_title' => 'Hook Album', 'referrer' => 'https://www.google.com/search?q=private']);
        $this->json('/api/analytics/track', ['type' => 'event', 'session_id' => 's1', 'event_type' => 'lightbox_open', 'event_category' => 'image', 'event_action' => 'open', 'image_id' => $image]);
        $db->exec('UPDATE albums SET password_hash = NULL, is_published = 1, allow_downloads = 1 WHERE id = ' . $id);
        self::assertSame(200, $this->sandbox->request('/download/image/' . $image)['status']);

        // Statistics switched off: visitors leave no trace, the server still serves them.
        $db->exec("UPDATE analytics_settings SET setting_value = 'false' WHERE setting_key = 'analytics_enabled'");
        self::assertSame(200, $this->sandbox->request('/download/image/' . $image)['status']);
        $this->json('/api/analytics/track', ['type' => 'pageview', 'session_id' => 's1', 'page_url' => '/']);

        $this->post('/admin/albums/' . $id . '/images/' . $image . '/delete', []);
        $this->json('/admin/albums/' . $id . '/images/bulk-delete', ['ids' => [$second]]);
        $this->post('/admin/media/images/' . $third . '/delete', []);
        self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM images WHERE album_id = ' . $id)->fetchColumn());
        $this->post('/admin/albums/' . $id . '/delete', []);

        $events = $db->query('SELECT event_name, value, metadata, referrer FROM analytics_pro_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $counts = array_count_values(array_column($events, 'event_name'));
        ksort($counts);
        self::assertSame([
            'album_created' => 1, 'album_deleted' => 1, 'album_updated' => 1, 'album_view' => 1,
            'category_created' => 1, 'image_deleted' => 3, 'image_download' => 1, 'image_uploaded' => 3,
            'lightbox_open' => 1, 'page_view' => 1, 'tag_created' => 1, 'user_login' => 1,
        ], $counts);
        self::assertSame('https://www.google.com', $events[array_search('page_view', array_column($events, 'event_name'), true)]['referrer']);
        $update = $events[array_search('album_updated', array_column($events, 'event_name'), true)];
        self::assertContains('title', json_decode($update['metadata'], true)['changed_fields']);
        self::assertStringNotContainsString('$', implode('', array_column($events, 'metadata')), 'no password hash');
    }

    /** @param array<string, mixed> $form */
    private function post(string $path, array $form): void
    {
        $status = $this->sandbox->request($path, ['csrf' => $this->csrf] + $form)['status'];
        self::assertContains($status, [200, 302], $path);
    }

    /** @param array<string, mixed> $data */
    private function json(string $path, array $data): void
    {
        $status = $this->send($path, (string) json_encode($data), ['Content-Type: application/json'])['status'];
        self::assertContains($status, [200, 204], $path);
    }

    private function uploadImage(int $album, int $shade): int
    {
        $file = $this->sandbox->root . '/storage/tmp/photo' . $shade . '.jpg';
        $canvas = imagecreatetruecolor(320, 240);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 60 * $shade, 80, 120));
        imagejpeg($canvas, $file);
        $result = $this->send('/admin/albums/' . $album . '/upload', ['file' => new CURLFile($file, 'image/jpeg', 'photo.jpg')]);
        self::assertSame(200, $result['status'], $result['body']);

        return (int) json_decode($result['body'], true)['id'];
    }

    /**
     * @param string|array<string, mixed> $body
     * @param list<string> $headers
     * @return array{status: int, body: string}
     */
    private function send(string $path, string|array $body, array $headers = []): array
    {
        $curl = curl_init($this->sandbox->baseUrl() . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->sandbox->root . '/.cookies',
            CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $this->csrf, 'Accept: application/json', ...$headers],
            CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
            CURLOPT_POSTFIELDS => $body,
        ]);
        $response = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return ['status' => $status, 'body' => $response];
    }

    private function token(string $page): string
    {
        preg_match('/name="csrf" value="([^"]+)"/', $this->sandbox->request($page)['body'], $match);

        return $match[1] ?? '';
    }
}
