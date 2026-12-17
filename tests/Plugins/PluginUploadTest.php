<?php

declare(strict_types=1);

use App\Support\PluginSignature;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/AppSandbox.php';

/** Uploading a plugin, then a newer version of it, through the admin endpoint. */
final class PluginUploadTest extends TestCase
{
    private const EMAIL = 'admin@plugins.test';
    private const PASSWORD = 'Plugins-Test-123!';

    private AppSandbox $sandbox;
    private string $secret;
    private string $csrf;

    protected function setUp(): void
    {
        $keys = PluginSignature::generateKeypair();
        $this->secret = $keys['secret'];
        $this->sandbox = AppSandbox::create();
        $this->sandbox->startServer(['PLUGIN_SIGNING_PUBKEY' => $keys['public']]);
        $this->sandbox->installThroughWizard(self::EMAIL, self::PASSWORD, 'Plugin Upload Site');
        $this->sandbox->forgetCookies();
        $login = $this->sandbox->request('/admin/login');
        preg_match('/name="csrf" value="([^"]+)"/', $login['body'], $match);
        $this->sandbox->request('/admin/login', ['csrf' => $match[1], 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        preg_match('/name="csrf" value="([^"]+)"/', $this->sandbox->request('/admin/plugins')['body'], $match);
        $this->csrf = $match[1];
    }

    protected function tearDown(): void
    {
        $this->sandbox->destroy();
    }

    public function testInstalledPluginIsUpdatedOnlyByASignedNewerVersion(): void
    {
        $dir = $this->sandbox->root . '/plugins/upload-probe';

        self::assertSame(200, $this->upload('1.0.0')['status']);
        self::assertStringContainsString('Version: 1.0.0', (string) file_get_contents($dir . '/plugin.php'));
        $this->sandbox->request('/'); // the loader registers it
        mkdir($dir . '/uploads');
        file_put_contents($dir . '/uploads/mine.txt', 'mine');

        self::assertSame(400, $this->upload('1.1.0', false)['status'], 'unsigned update');
        self::assertSame(400, $this->upload('1.0.0')['status'], 'same version');
        self::assertSame(400, $this->upload('0.9.0')['status'], 'older version');
        self::assertStringContainsString('Version: 1.0.0', (string) file_get_contents($dir . '/plugin.php'));

        $update = $this->upload('1.1.0');
        self::assertSame(200, $update['status'], $update['body']);
        self::assertSame('1.0.0', json_decode($update['body'], true)['plugin']['updated_from']);
        self::assertStringContainsString('Version: 1.1.0', (string) file_get_contents($dir . '/plugin.php'));
        self::assertSame('mine', file_get_contents($dir . '/uploads/mine.txt'));
        $row = $this->sandbox->database()->query("SELECT version, is_active FROM plugin_status WHERE slug = 'upload-probe'")->fetch(PDO::FETCH_NUM);
        self::assertSame(['1.1.0', 1], [$row[0], (int) $row[1]]);
        self::assertSame(200, $this->sandbox->request('/admin/plugins')['status']);
        self::assertSame([], glob($this->sandbox->root . '/plugins/.[a-z]*-*'), 'no staging directory left');
    }

    /** @return array{status: int, body: string} */
    private function upload(string $version, bool $signed = true): array
    {
        $file = $this->sandbox->root . '/storage/tmp/upload-probe.zip';
        $zip = new ZipArchive();
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('upload-probe/plugin.json', (string) json_encode(['name' => 'Upload Probe', 'version' => $version]));
        $zip->addFromString('upload-probe/plugin.php', "<?php\n/**\n * Plugin Name: Upload Probe\n * Version: {$version}\n */\n");
        $zip->close();

        $headers = ['X-CSRF-Token: ' . $this->csrf, 'Accept: application/json'];
        if ($signed) {
            $headers[] = 'X-Plugin-Signature: ' . PluginSignature::signPlugin((string) file_get_contents($file), $this->secret);
        }
        $curl = curl_init($this->sandbox->baseUrl() . '/admin/plugins/upload');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->sandbox->root . '/.cookies',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => ['file' => new CURLFile($file, 'application/zip', 'upload-probe.zip')],
        ]);
        $body = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return ['status' => $status, 'body' => $body];
    }
}
