<?php

declare(strict_types=1);

use App\Support\Database;
use App\Support\MigrationSchema;
use App\Support\SecretBox;
use App\Support\Updater;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AppSandbox.php';

final class UpdaterGithubTokenTest extends TestCase
{
    private const SELECT_TOKEN = "SELECT value FROM settings WHERE key = 'updater.github_token'";

    public function testUpgradeInitializesTokenOnceAndPreservesPreviousSettings(): void
    {
        $db = new Database(database: ':memory:', isSqlite: true);
        $pdo = $db->pdo();
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        self::assertSame('""', $pdo->query(self::SELECT_TOKEN)->fetchColumn());
        $pdo->exec("DELETE FROM settings WHERE key = 'updater.github_token'");
        $schema = new MigrationSchema($db);
        self::assertSame('1.5.2', $schema->startVersion('1.5.3'));
        $updater = new Updater($db);
        $result = $updater->runMigrations('1.5.2', '1.5.3');
        self::assertTrue($result['success'], (string) $result['error']);
        self::assertSame(['migrate_1.5.3_sqlite.sql'], $result['executed']);
        $schema->assertCurrent('1.5.3');
        self::assertSame('""', $pdo->query(self::SELECT_TOKEN)->fetchColumn());
        $pdo->exec("UPDATE settings SET value = '\"ENC:existing\"' WHERE key = 'updater.github_token'");
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/migrate_1.5.3_sqlite.sql'));
        self::assertSame([], $updater->runMigrations('1.5.2', '1.5.3')['executed']);
        self::assertSame(['"ENC:existing"'], $pdo->query(self::SELECT_TOKEN)->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testAdminCanSaveAndClearWithoutExposingTheToken(): void
    {
        $site = AppSandbox::create();
        try {
            $site->startServer(['SESSION_SECRET' => bin2hex(random_bytes(32)), 'UPDATER_API_BASE' => 'http://127.0.0.1:1']);
            $login = ['email' => 'owner@album.test', 'password' => 'Album-Test-427!'];
            $site->installThroughWizard($login['email'], $login['password'], 'Album Test');
            self::assertSame(1, preg_match('/name="csrf" value="([^"]+)"/', $site->request('/admin/login')['body'], $match));
            self::assertSame(302, $site->request('/admin/login', $login + ['csrf' => $match[1]])['status']);
            self::assertSame(1, preg_match('/name="csrf" value="([^"]+)"/', $site->request('/admin')['body'], $match));
            $post = static fn(string $token) => $site->request('/admin/updates/token', ['csrf' => $match[1], 'github_token' => $token]);
            $pdo = $site->database();
            $secret = bin2hex(random_bytes(24));
            $saved = $post($secret);
            self::assertSame(200, $saved['status']);
            self::assertStringNotContainsString($secret, $saved['body']);
            $cipher = json_decode($pdo->query(self::SELECT_TOKEN)->fetchColumn(), true);
            self::assertTrue(SecretBox::isEncrypted($cipher));
            self::assertStringNotContainsString($secret, $cipher);
            self::assertSame(422, $post("bad\ntoken")['status']);
            self::assertSame($cipher, json_decode($pdo->query(self::SELECT_TOKEN)->fetchColumn(), true));
            self::assertSame(200, $post('')['status']);
            self::assertSame('""', $pdo->query(self::SELECT_TOKEN)->fetchColumn());
        } finally {
            $site->destroy();
        }
    }
}
