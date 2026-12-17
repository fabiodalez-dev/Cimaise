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

    /**
     * @throws \RuntimeException When nothing was changed (the previous version, if any, is back in place).
     */
    public static function deploy(string $packageDir, string $pluginsDir, string $slug): void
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
            self::copyTree($packageDir, $staging, true);
            $replaces = is_dir($target);
            if ($replaces && is_dir($target . '/' . self::USER_DIR)) {
                self::copyTree($target . '/' . self::USER_DIR, $staging . '/' . self::USER_DIR, false);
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

        self::remove($previous);
        self::forgetCompiledFiles($target);
    }

    private static function copyTree(string $from, string $to, bool $overwrite): void
    {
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
                self::copyTree($item->getPathname(), $target, $overwrite);
            } elseif (($overwrite || !file_exists($target)) && !@copy($item->getPathname(), $target)) {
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
