<?php

declare(strict_types=1);

use CustomTemplatesPro\Services\TemplateAssetPublisher;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/TestFilesystem.php';
require_once __DIR__ . '/../../plugins/custom-templates-pro/Services/TemplateAssetPublisher.php';

final class TemplateAssetPublisherTest extends TestCase
{
    private string $root;
    private string $plugin;
    private string $public;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cimaise_publish_' . bin2hex(random_bytes(6));
        $this->plugin = $this->root . '/plugins/custom-templates-pro';
        $this->public = $this->root . '/public/plugins/custom-templates-pro';
        mkdir($this->plugin . '/uploads/galleries/demo', 0755, true);
        mkdir($this->root . '/public/plugins', 0755, true);
        file_put_contents($this->plugin . '/plugin.php', '<?php');
        file_put_contents($this->plugin . '/uploads/galleries/demo/styles.css', 'new');
        file_put_contents($this->plugin . '/uploads/galleries/demo/template.twig', 'twig');
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(TemplateAssetPublisher::class, 'done'))->setValue(null, []);
        TestFilesystem::remove($this->root);
    }

    public function testReleaseCopyLosesItsCodeAndGetsTheNewFiles(): void
    {
        mkdir($this->public . '/Services', 0755, true);
        mkdir($this->public . '/uploads/galleries/other', 0755, true);
        mkdir($this->public . '/assets/js', 0755, true);
        file_put_contents($this->public . '/assets/js/upload.js', 'old');
        file_put_contents($this->public . '/assets/js/config.json', '{}');
        file_put_contents($this->public . '/plugin.php', '<?php');
        file_put_contents($this->public . '/Services/A.php', '<?php');
        file_put_contents($this->public . '/uploads/galleries/other/template.twig', 'twig');
        file_put_contents($this->public . '/uploads/galleries/other/styles.css', 'kept');

        $publisher = new TemplateAssetPublisher($this->plugin);
        $publisher->publish('uploads/galleries/demo/styles.css');

        self::assertSame('new', file_get_contents($this->public . '/uploads/galleries/demo/styles.css'));
        self::assertSame('kept', file_get_contents($this->public . '/uploads/galleries/other/styles.css'));
        foreach (['plugin.php', 'Services/A.php', 'assets/js/config.json', 'uploads/galleries/other/template.twig', 'uploads/galleries/demo/template.twig'] as $file) {
            self::assertFileDoesNotExist($this->public . '/' . $file);
        }
        self::assertFileExists($this->plugin . '/plugin.php');
        self::assertFileExists($this->public . '/assets/js/upload.js');
        mkdir($this->plugin . '/assets/js', 0755, true);
        file_put_contents($this->plugin . '/assets/js/upload.js', 'current');
        self::assertTrue($publisher->publishAdminAssets());
        self::assertSame('current', file_get_contents($this->public . '/assets/js/upload.js'));

        self::assertTrue($publisher->unpublish('uploads/galleries/demo'));
        self::assertDirectoryDoesNotExist($this->public . '/uploads/galleries/demo');
        self::assertFileExists($this->plugin . '/uploads/galleries/demo/styles.css');
    }

    public function testIncompletePublicationIsReported(): void
    {
        // A directory where the second file has to go: fails for root too.
        file_put_contents($this->plugin . '/uploads/galleries/demo/z.js', 'js');
        mkdir($this->public . '/uploads/galleries/demo/z.js/x', 0755, true);
        $publisher = new TemplateAssetPublisher($this->plugin);
        $log = ini_set('error_log', $this->root . '/log');
        $root = $_SERVER['DOCUMENT_ROOT'] ?? null;
        try {
            $_SERVER['DOCUMENT_ROOT'] = $this->root . '/public';
            self::assertFalse($publisher->publish('uploads/galleries/demo/styles.css'));
            self::assertFalse($publisher->publish('uploads/galleries/demo/z.js'), 'the outcome is remembered');

            // The plugin directory itself is under the web root: no copy needed.
            $this->forget();
            $_SERVER['DOCUMENT_ROOT'] = $this->root;
            self::assertTrue($publisher->publish('uploads/galleries/demo/styles.css'));
        } finally {
            if ($root === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $root;
            }
            ini_set('error_log', (string) $log);
        }

        $this->forget();
        rmdir($this->public . '/uploads/galleries/demo/z.js/x');
        rmdir($this->public . '/uploads/galleries/demo/z.js');
        self::assertTrue($publisher->publish('uploads/galleries/demo/styles.css'));
        self::assertSame('js', file_get_contents($this->public . '/uploads/galleries/demo/z.js'));
    }

    public function testReadOnlyWebRootWithTheSameFilesIsComplete(): void
    {
        $dir = $this->public . '/uploads/galleries/demo';
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/styles.css', 'new');
        touch($dir . '/styles.css', time() - 3600);
        $this->readOnly($dir, function (): void {
            self::assertTrue((new TemplateAssetPublisher($this->plugin))->publish('uploads/galleries/demo/styles.css'));
        });
    }

    public function testRemainingPublicCopyIsReported(): void
    {
        $publisher = new TemplateAssetPublisher($this->plugin);
        $publisher->publish('uploads/galleries/demo/styles.css');
        $this->readOnly($this->public . '/uploads/galleries/demo', function () use ($publisher): void {
            self::assertFalse($publisher->unpublish('uploads/galleries/demo'));
        });
        self::assertTrue($publisher->unpublish('uploads/galleries/demo'));
        self::assertTrue($publisher->unpublish('uploads/galleries/demo'), 'already gone');
    }

    private function forget(): void
    {
        (new ReflectionProperty(TemplateAssetPublisher::class, 'done'))->setValue(null, []);
    }

    private function readOnly(string $dir, Closure $check): void
    {
        chmod($dir, 0555);
        clearstatcache();
        $log = ini_set('error_log', $this->root . '/log');
        try {
            if (is_writable($dir)) {
                self::markTestSkipped('permissions do not apply to this user');
            }
            $check();
        } finally {
            chmod($dir, 0755);
            ini_set('error_log', (string) $log);
        }
    }

    public function testLinkedCheckoutIsLeftAlone(): void
    {
        symlink($this->plugin, $this->public);
        $publisher = new TemplateAssetPublisher($this->plugin);
        $publisher->publish('uploads/galleries/demo/styles.css');
        $publisher->unpublish('uploads/galleries/demo');
        $publisher->unpublish('uploads/galleries/../../plugin.php');

        self::assertTrue(is_link($this->public));
        self::assertFileExists($this->plugin . '/plugin.php');
        self::assertFileExists($this->plugin . '/uploads/galleries/demo/template.twig');
    }
}
