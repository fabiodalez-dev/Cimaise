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

    /** @var array<string, true> */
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
     */
    public function publish(string $assetPath): void
    {
        $template = $this->templateDir($assetPath);
        if ($template === null || isset(self::$done[$this->publicDir . '/' . $template])) {
            return;
        }
        self::$done[$this->publicDir . '/' . $template] = true;
        if ($this->isLinked()) {
            return;
        }

        try {
            $this->removeLegacyCopy();
            $source = $this->pluginDir . '/' . $template;
            foreach ($this->files($source) as $relative) {
                if (in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                    $this->copyIfChanged($source . '/' . $relative, $this->publicDir . '/' . $template . '/' . $relative);
                }
            }
        } catch (\Throwable $e) {
            error_log('Custom Templates Pro: cannot publish the assets of ' . $template . ': ' . $e->getMessage());
        }
    }

    /** Remove the published copy of a deleted template. */
    public function unpublish(string $assetPath): void
    {
        $template = $this->templateDir($assetPath);
        if ($template === null || $this->isLinked()) {
            return;
        }
        unset(self::$done[$this->publicDir . '/' . $template]);
        $this->removeTree($this->publicDir . '/' . $template);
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
     * under the web root.
     */
    private function removeLegacyCopy(): void
    {
        if (!is_file($this->publicDir . '/plugin.php')) {
            return;
        }
        foreach ($this->files($this->publicDir) as $relative) {
            if (!str_starts_with($relative, 'uploads/')
                || !in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                @unlink($this->publicDir . '/' . $relative);
            }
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
        if (!is_dir($dir) || is_link($dir)) {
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
