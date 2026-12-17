<?php
declare(strict_types=1);

namespace CustomTemplatesPro\Services;

/**
 * Copies the static files of a template under the web root.
 *
 * With the document root on public/ the plugin directory is not reachable, and
 * the usual nginx rule for .css/.js never falls back to PHP, so the files have
 * to exist there. Only static types are copied: never Twig, JSON or PHP.
 */
class TemplateAssetPublisher
{
    private const EXTENSIONS = ['css', 'js', 'jpg', 'jpeg', 'png', 'svg'];

    /** @var array<string, bool> outcome by published directory */
    private static array $done = [];

    private string $pluginDir;
    private string $publicDir;

    public function __construct(?string $pluginDir = null, ?string $publicDir = null)
    {
        $this->pluginDir = $pluginDir ?? dirname(__DIR__);
        $this->publicDir = $publicDir ?? dirname($this->pluginDir, 2) . '/public/plugins/' . basename($this->pluginDir);
    }

    /**
     * Publish the template that owns an asset path (uploads/<type>/<slug>/...).
     * Files already published and unchanged are left alone.
     *
     * @return bool whether every file of the template is reachable by the
     *              browser in its current version
     */
    public function publish(string $assetPath): bool
    {
        $template = $this->templateDir($assetPath);

        return $template !== null && $this->publishDir($template);
    }

    /** Publish the scripts and styles of the plugin's own admin pages. */
    public function publishAdminAssets(): bool
    {
        return $this->publishDir('assets');
    }

    /**
     * Remove the published copy of a deleted template.
     *
     * @return bool whether nothing is left of it
     * @phpstan-impure
     */
    public function unpublish(string $assetPath): bool
    {
        $template = $this->templateDir($assetPath);
        if ($template === null || $this->isLinked()) {
            return true;
        }
        $dir = $this->publicDir . '/' . $template;
        unset(self::$done[$dir]);
        $this->removeTree($dir);
        clearstatcache();
        if (file_exists($dir) || is_link($dir)) {
            error_log('Custom Templates Pro: cannot remove the public copy of ' . $template);
            return false;
        }

        return true;
    }

    private function publishDir(string $directory): bool
    {
        $public = $this->publicDir . '/' . $directory;
        if (isset(self::$done[$public])) {
            return self::$done[$public];
        }
        if ($this->isLinked()) {
            return self::$done[$public] = true;
        }

        try {
            $this->removeLegacyCopy();
            $source = $this->pluginDir . '/' . $directory;
            foreach ($this->files($source) as $relative) {
                if ($this->isStatic($relative)) {
                    $this->copyIfChanged($source . '/' . $relative, $public . '/' . $relative);
                }
            }
            return self::$done[$public] = true;
        } catch (\Throwable $e) {
            error_log('Custom Templates Pro: cannot publish ' . $directory . ': ' . $e->getMessage());
            return self::$done[$public] = $this->isServedDirectly();
        }
    }

    private function isStatic(string $file): bool
    {
        return in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /** With the document root on the application root, or above it, the copy is not used. */
    private function isServedDirectly(): bool
    {
        $root = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $root = $root === '' ? false : realpath($root);
        $plugin = realpath($this->pluginDir);

        return $root !== false && $plugin !== false
            && str_starts_with($plugin, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    private function templateDir(string $assetPath): ?string
    {
        return preg_match('#^uploads/(?:galleries|albums|homepages)/[a-z0-9-]+(?=/|$)#', $assetPath, $match) === 1
            ? $match[0]
            : null;
    }

    /** Git checkouts and the Docker image link public/plugins/<slug> to the plugin. */
    private function isLinked(): bool
    {
        $public = realpath($this->publicDir);

        return $public !== false && $public === realpath($this->pluginDir);
    }

    /**
     * Releases up to 1.5.1 shipped a full copy of the plugin, PHP included,
     * under the web root. Its static files stay: the admin pages use them.
     */
    private function removeLegacyCopy(): void
    {
        if (!is_file($this->publicDir . '/plugin.php')) {
            return;
        }
        $removed = true;
        foreach ($this->files($this->publicDir) as $relative) {
            if ($relative === 'plugin.php' || (preg_match('#^(?:uploads|assets)/#', $relative) === 1 && $this->isStatic($relative))) {
                continue;
            }
            $removed = @unlink($this->publicDir . '/' . $relative) && $removed;
        }
        // Last, because it marks the copy: what could not be removed is tried again.
        if (!$removed || !@unlink($this->publicDir . '/plugin.php')) {
            error_log('Custom Templates Pro: cannot remove the old plugin copy in ' . $this->publicDir);
        }
    }

    private function copyIfChanged(string $source, string $target): void
    {
        if (is_file($target) && filesize($target) === filesize($source) && filemtime($target) >= filemtime($source)) {
            return;
        }
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('directory not writable: ' . $dir);
        }
        // Rename, so that a concurrent request never reads half a file.
        $temporary = $dir . '/.' . bin2hex(random_bytes(6)) . '.tmp';
        if (!@copy($source, $temporary) || !@rename($temporary, $target)) {
            @unlink($temporary);
            if (is_file($target) && hash_file('sha256', $target) === hash_file('sha256', $source)) {
                return; // read-only web root, but the release shipped this very file
            }
            throw new \RuntimeException('file not writable: ' . $target);
        }
        @chmod($target, 0644);
    }

    /** @return list<string> regular files below a directory, links skipped */
    private function files(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && !$file->isLink()) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            }
        }

        return $files;
    }

    private function removeTree(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);
        }
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
