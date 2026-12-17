<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Puts the files of an extracted plugin package in the plugins directory.
 *
 * The package is extracted in the system temp directory, often another
 * filesystem, where rename() cannot move a directory. It is therefore copied
 * next to its destination first, and only swapped in with rename() there: the
 * plugin is never seen half written.
 */
final class PluginPackage
{
    /** Files added by the site owner, kept when the plugin is replaced. */
    private const USER_DIR = 'uploads';

    /** How long lock() waits for another request that is changing the same plugin. */
    public static float $lockWaitSeconds = 15.0;

    /**
     * Take the lock that every operation replacing or removing the files of a
     * plugin must hold, from reading the installed version to the last write.
     * It is not reentrant.
     *
     * @return resource Release it with fclose().
     * @throws \RuntimeException When it stays busy or cannot be created.
     */
    public static function lock(string $pluginsDir, string $slug)
    {
        $dir = dirname($pluginsDir) . '/storage/locks';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the lock directory');
        }
        // Never unlinked: replacing the inode would allow two owners.
        $lock = @fopen($dir . '/plugin-' . strtolower($slug) . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open the plugin lock');
        }
        $deadline = microtime(true) + self::$lockWaitSeconds;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                throw new \RuntimeException('Another operation on this plugin is in progress');
            }
            usleep(100000);
        }

        return $lock;
    }

    /**
     * The caller holds lock().
     *
     * @param (callable(): void)|null $commit Runs with the new files in place,
     *        while the previous version still exists: if it throws, that version
     *        is put back.
     * @throws \Throwable When nothing was changed (the previous version, if any, is back in place).
     */
    public static function deploy(string $packageDir, string $pluginsDir, string $slug, ?callable $commit = null): void
    {
        $target = $pluginsDir . '/' . $slug;
        if (is_link($target)) {
            throw new \RuntimeException('The plugin directory is a symbolic link');
        }
        if (!is_dir($pluginsDir) && !@mkdir($pluginsDir, 0755, true) && !is_dir($pluginsDir)) {
            throw new \RuntimeException('Cannot create the plugins directory');
        }

        // Dot directories are invisible to the plugin loader.
        $suffix = bin2hex(random_bytes(6));
        $staging = $pluginsDir . '/.staging-' . $suffix;
        $previous = $pluginsDir . '/.previous-' . $suffix;

        try {
            self::copyTree($packageDir, $staging);
            $replaces = is_dir($target);
            if ($replaces && is_dir($target . '/' . self::USER_DIR)) {
                // On top of the package: the site's own file wins over one of
                // the same name shipped with the new version.
                self::copyTree($target . '/' . self::USER_DIR, $staging . '/' . self::USER_DIR);
            }
            if ($replaces && !@rename($target, $previous)) {
                throw new \RuntimeException('Cannot move the installed version away');
            }
            if (!@rename($staging, $target)) {
                if ($replaces) {
                    @rename($previous, $target);
                }
                throw new \RuntimeException('Cannot move the plugin into place');
            }
        } catch (\Throwable $e) {
            self::remove($staging);
            throw $e;
        }

        self::forgetCompiledFiles($target);
        if ($commit !== null) {
            try {
                $commit();
            } catch (\Throwable $e) {
                self::putBack($target, $staging, $replaces ? $previous : null, $e);
                throw $e;
            }
        }
        self::remove($previous);
    }

    private static function putBack(string $target, string $staging, ?string $previous, \Throwable $reason): void
    {
        $moved = @rename($target, $staging);
        if (!$moved || ($previous !== null && !@rename($previous, $target))) {
            if ($moved) {
                @rename($staging, $target);
            }
            throw new \RuntimeException(
                'The previous version could not be put back' . ($previous !== null ? ', it is in ' . basename($previous) : '')
                    . ': ' . $reason->getMessage(),
                0,
                $reason
            );
        }
        self::remove($staging);
        if ($previous !== null) {
            self::forgetCompiledFiles($target);
        }
    }

    /** Files already in $to are replaced. */
    private static function copyTree(string $from, string $to): void
    {
        if (is_file($to)) {
            @unlink($to);
        }
        if (!is_dir($to) && !@mkdir($to, 0755, true) && !is_dir($to)) {
            throw new \RuntimeException('Cannot create directory: ' . basename($to));
        }
        foreach (new \FilesystemIterator($from, \FilesystemIterator::SKIP_DOTS) as $item) {
            /** @var \SplFileInfo $item */
            $target = $to . '/' . $item->getFilename();
            if ($item->isLink()) {
                continue;
            }
            if ($item->isDir()) {
                self::copyTree($item->getPathname(), $target);
                continue;
            }
            self::remove($target);
            if (!@copy($item->getPathname(), $target)) {
                throw new \RuntimeException('Cannot write file: ' . $item->getFilename());
            }
        }
    }

    private static function remove(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir() && !$item->isLink()) {
                self::remove($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    private static function forgetCompiledFiles(string $dir): void
    {
        clearstatcache();
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                @opcache_invalidate($file->getPathname(), true);
            }
        }
    }
}
