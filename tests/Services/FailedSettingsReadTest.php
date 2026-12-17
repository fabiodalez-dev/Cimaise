<?php

declare(strict_types=1);

use App\Services\SettingsService;
use App\Services\TwigGlobalsCache;
use App\Support\Database;
use App\Support\QueryCache;
use PHPUnit\Framework\TestCase;

/** A momentary database error must not reset the site to its defaults for minutes. */
final class FailedSettingsReadTest extends TestCase
{
    public function testDefaultsServedAfterAFailedReadAreNotCached(): void
    {
        $directory = sys_get_temp_dir() . '/cimaise-failed-settings-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $settingsCache = new ReflectionProperty(SettingsService::class, 'cache');
        $instance = new ReflectionProperty(QueryCache::class, 'instance');
        $oldSettings = $settingsCache->getValue();
        $oldInstance = $instance->getValue();
        $queryCache = (new ReflectionClass(QueryCache::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(QueryCache::class, 'useApcu'))->setValue($queryCache, false);
        (new ReflectionProperty(QueryCache::class, 'cacheDir'))->setValue($queryCache, $directory);

        try {
            $instance->setValue(null, $queryCache);
            $settingsCache->setValue(null, null);
            $db = new Database(database: ':memory:', isSqlite: true);
            $title = static fn (): mixed => TwigGlobalsCache::getGlobals($db, '', false)['site_title'] ?? null;

            // No settings table yet: the read fails.
            self::assertSame('Cimaise', $title());
            self::assertTrue(SettingsService::usingDefaults());

            $db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
            $db->pdo()->exec("DELETE FROM settings WHERE key = 'site.title'");
            $db->pdo()->exec("INSERT INTO settings (key, value) VALUES ('site.title', '\"Studio Rossi\"')");
            $settingsCache->setValue(null, null); // the next request

            self::assertSame('Studio Rossi', $title());
            self::assertFalse(SettingsService::usingDefaults());

            // A good read is cached.
            $db->pdo()->exec("UPDATE settings SET value = '\"Changed\"' WHERE key = 'site.title'");
            $settingsCache->setValue(null, null);
            self::assertSame('Studio Rossi', $title());
        } finally {
            $settingsCache->setValue(null, $oldSettings);
            $instance->setValue(null, $oldInstance);
            array_map('unlink', glob($directory . '/*') ?: []);
            @rmdir($directory);
        }
    }
}
