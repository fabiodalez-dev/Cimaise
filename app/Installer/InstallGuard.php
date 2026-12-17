<?php

declare(strict_types=1);

namespace App\Installer;

use App\Support\Database;
use PDO;

// public/installer.php uses this class without the Composer autoloader.
require_once __DIR__ . '/../Support/Database.php';

/**
 * Decides whether the web installer may run, and protects databases from it.
 *
 * Shared by public/index.php and public/installer.php so both entry points give
 * the same answer. A configured .env means the site was installed: if its
 * database is missing or cannot be verified the installer stays shut, because
 * opening it would let any visitor take the site over.
 */
final class InstallGuard
{
    public const OPEN = 'open';
    public const INSTALLED = 'installed';
    /** .env is configured but the SQLite file is gone. */
    public const DATABASE_MISSING = 'database-missing';
    /** .env is configured but no finished install could be confirmed. */
    public const UNVERIFIED = 'unverified';
    /** A populated database without its .env. */
    public const ORPHANED = 'orphaned';

    /** SESSION_SECRET shipped in .env.example; both installers replace it. */
    private const TEMPLATE_SECRET = 'your-session-secret-key-here';

    public static function state(string $root): string
    {
        $envFile = $root . '/.env';
        if (!self::hasEnv($root)) {
            return self::sqliteHasUsers($root . '/database/database.sqlite') === false ? self::OPEN : self::ORPHANED;
        }
        $content = is_readable($envFile) ? @file_get_contents($envFile) : false;
        if (!is_string($content)) {
            return self::UNVERIFIED;
        }

        $env = self::parseEnv($content);
        $installedMarker = is_file($root . '/storage/tmp/.installed');

        if (self::value($env, 'DB_CONNECTION', 'sqlite') === 'sqlite') {
            $path = self::sqlitePath($root, $env);
            if (!self::hasContent($path) && class_exists(\Dotenv\Dotenv::class)) {
                // Take a site down only if the parser it boots with agrees.
                try {
                    $path = self::sqlitePath($root, \Dotenv\Dotenv::parse($content));
                } catch (\Throwable) {
                }
            }
            if (!self::hasContent($path)) {
                return self::isUntouchedTemplate($root, $env, $installedMarker) ? self::OPEN : self::DATABASE_MISSING;
            }
            $installed = $installedMarker ?: self::sqliteHasUsers($path);
            if ($installed === null) {
                return self::UNVERIFIED;
            }
        } else {
            $installed = $installedMarker;
            if (!$installed) {
                try {
                    $pdo = Database::connectMysql(
                        self::value($env, 'DB_HOST', '127.0.0.1'),
                        (int) self::value($env, 'DB_PORT', '3306'),
                        self::value($env, 'DB_DATABASE', 'cimaise'),
                        self::value($env, 'DB_USERNAME', 'root'),
                        self::value($env, 'DB_PASSWORD', ''),
                        'utf8mb4',
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
                        self::value($env, 'DB_HOST_PINNED_IP', '') ?: null
                    );
                    $installed = in_array('users', self::mysqlTables($pdo), true)
                        && (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
                } catch (\Throwable) {
                    return self::UNVERIFIED;
                }
            }
        }

        if ($installed) {
            return self::INSTALLED;
        }
        return self::isUntouchedTemplate($root, $env, $installedMarker) ? self::OPEN : self::UNVERIFIED;
    }

    /** Directory lock held by this process. */
    private static ?string $lockDirectory = null;

    /**
     * One installation at a time, web wizard and console alike. Taken before
     * the final state check and held until .env is written or rolled back: the
     * lock ends with releaseLock() or with the process.
     *
     * A directory is what keeps two installations apart: creating one either
     * succeeds or finds it there, on every file system. The file lock, where it
     * works, refuses a second run sooner and tells whether a directory left
     * behind belongs to a process that is gone.
     *
     * @return resource|string the locked file, or the path of the directory
     *                         where the file cannot be locked
     */
    public static function acquireLock(string $root)
    {
        $file = $root . '/database/.install.lock';
        // Read-only is enough to lock a file left by the console's user.
        $lock = @fopen($file, 'c') ?: @fopen($file, 'r');
        if ($lock === false) {
            throw new \RuntimeException('Directory database/ is not writable.');
        }
        $locked = flock($lock, LOCK_EX | LOCK_NB, $busy);
        if (!$locked) {
            fclose($lock);
            if ($busy === 1) {
                throw new \RuntimeException('Another installation is running. Wait for it to finish, then reload the page or try again.');
            }
        }

        $directory = $file . '.d';
        $marker = $directory . '/locked';
        if (!@mkdir($directory, 0755)) {
            clearstatcache();
            // The marker says that its owner held the file lock, which is now
            // ours: that process was killed.
            if (!$locked || !is_file($marker)) {
                if ($locked) {
                    fclose($lock);
                }
                throw new \RuntimeException(is_dir($directory)
                    ? 'Another installation is running. If it was interrupted, delete the directory database/.install.lock.d on the server, then try again.'
                    : 'Directory database/ is not writable.');
            }
        }
        if ($locked) {
            @touch($marker);
        }
        self::$lockDirectory = $directory;
        $held = $locked ? $lock : $directory;
        // Also after a fatal error.
        register_shutdown_function(self::releaseLock(...), $held);
        return $held;
    }

    /**
     * The file itself stays: deleting it would let a waiting process and a new
     * one lock two different files.
     *
     * @param resource|string|null $lock
     */
    public static function releaseLock($lock): void
    {
        // Once only: afterwards the directory may belong to another installation.
        if (self::$lockDirectory !== null && (is_resource($lock) || $lock === self::$lockDirectory)) {
            @unlink(self::$lockDirectory . '/locked');
            @rmdir(self::$lockDirectory);
            self::$lockDirectory = null;
        }
        if (is_resource($lock)) {
            fclose($lock);
        }
    }

    /** Whether .env exists with any content (an unreadable one counts). */
    public static function hasEnv(string $root): bool
    {
        $file = $root . '/.env';
        return is_file($file) && @filesize($file) !== 0;
    }

    /** Answer a request that must reach neither the site nor the installer. */
    public static function deny(string $state): never
    {
        [$status, $title, $paragraphs] = match ($state) {
            self::ORPHANED => [423, 'Existing installation found', [
                'This site already has a database with an administrator, but its <code>.env</code> configuration file is missing, so the installer stays locked.',
                'Restore <code>.env</code> (in Docker: the storage volume). To start over on purpose, delete <code>database/database.sqlite</code> on the server first.',
            ]],
            self::DATABASE_MISSING => [503, 'Database unavailable', [
                'This site is configured, but its database file is missing, so the installer stays locked.',
                'Restore the database file (in Docker: the database volume). To run a new installation on purpose, remove <code>.env</code> on the server first.',
            ]],
            default => [503, 'Database unavailable', [
                'This site is configured, but its database cannot be reached or verified at the moment, so the installer stays locked.',
                'Check the database service and the credentials in <code>.env</code>. To run a new installation on purpose, remove <code>.env</code> on the server and use an empty database.',
            ]],
        };
        http_response_code($status);
        if ($status === 503) {
            header('Retry-After: 120');
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        header('X-Robots-Tag: noindex');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . $title . ' — Cimaise</title>'
            . '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;'
            . 'background:#111;color:#eee;display:flex;align-items:center;justify-content:center;'
            . 'min-height:100vh;margin:0;text-align:center}main{max-width:34rem;padding:2rem}'
            . 'h1{font-size:1.5rem;font-weight:600}p{color:#aaa;line-height:1.6}code{color:#ddd}</style></head>'
            . '<body><main><h1>' . $title . '</h1><p>' . implode('</p><p>', $paragraphs) . '</p></main></body></html>';
        exit;
    }

    /**
     * Whether an installer may write to this SQLite path: nothing there, a
     * zero-byte file, or a database without a single table, view or trigger.
     */
    public static function sqliteIsEmpty(string $path): bool
    {
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        if (!is_file($path)) {
            return false;
        }
        if (filesize($path) === 0) {
            return true;
        }
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            return (int) $pdo->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn() === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> Tables and views of the connected MySQL database. */
    public static function mysqlTables(PDO $pdo): array
    {
        return array_map(strval(...), $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Claim an empty MySQL database for this run, before anything is created.
     * The lock lives as long as the connection and keeps a second installer out,
     * so every table found later was created by this run.
     */
    public static function claimEmptyMysqlDatabase(PDO $pdo): void
    {
        $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute(['cimaise_install_' . md5($name)]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new \RuntimeException('Another installation is running on this database.');
        }
        $lock->closeCursor();
        if (self::mysqlTables($pdo) !== []) {
            throw new \RuntimeException("The database \"{$name}\" is not empty. Choose an empty database; nothing was changed.");
        }
    }

    /** Undo a failed run. Only valid after claimEmptyMysqlDatabase() succeeded on this connection. */
    public static function dropCreatedTables(PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (self::mysqlTables($pdo) as $table) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    /** Whether the database has at least one user; null when it cannot be read. */
    private static function sqliteHasUsers(string $path): ?bool
    {
        if (!self::hasContent($path)) {
            return false;
        }
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn() === false) {
                return false;
            }
            return (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function hasContent(string $path): bool
    {
        return is_file($path) && (int) @filesize($path) > 0;
    }

    /**
     * The release notes tell new users to copy .env.example before opening the
     * installer. Such a file proves nothing was installed only while its secret
     * is still the shipped one and neither the marker nor an upload exists.
     *
     * @param array<string, string|null> $env
     */
    private static function isUntouchedTemplate(string $root, array $env, bool $installedMarker): bool
    {
        if ($installedMarker || self::value($env, 'SESSION_SECRET', '') !== self::TEMPLATE_SECRET) {
            return false;
        }
        foreach (@scandir($root . '/storage/originals') ?: [] as $entry) {
            if (!str_starts_with($entry, '.')) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, string|null> $env */
    private static function sqlitePath(string $root, array $env): string
    {
        $path = self::value($env, 'DB_DATABASE', $root . '/database/database.sqlite');
        return str_starts_with($path, '/') ? $path : $root . '/' . $path;
    }

    /**
     * Same precedence as app/Config/bootstrap.php: the process environment
     * wins over the file.
     *
     * @param array<string, string|null> $env
     */
    private static function value(array $env, string $key, string $default): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? $env[$key] ?? getenv($key);
        return is_string($value) ? $value : $default;
    }

    /** @return array<string, string> */
    private static function parseEnv(string $content): array
    {
        $env = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $value = trim($value);
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/s', $value, $match)) {
                $value = self::unescape($match[1]);
            } elseif (preg_match("/^'([^']*)'/", $value, $match)) {
                $value = $match[1];
            } else {
                $value = rtrim((string) preg_replace('/\s+#.*$|^#.*$/', '', $value));
            }
            $env[trim((string) preg_replace('/^export\s+/', '', trim($key)))] = $value;
        }
        return $env;
    }

    /**
     * Undo the escaping the installers apply inside double quotes. One pass, so
     * an escaped backslash followed by "n" does not become a newline.
     */
    private static function unescape(string $value): string
    {
        return (string) preg_replace_callback(
            '/\\\\(.)/s',
            static fn (array $m): string => match ($m[1]) {
                'n' => "\n",
                'r' => "\r",
                '"', '$', '\\' => $m[1],
                default => $m[0],
            },
            $value
        );
    }
}
