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
        file_put_contents($this->public . '/plugin.php', '<?php');
        file_put_contents($this->public . '/Services/A.php', '<?php');
        file_put_contents($this->public . '/uploads/galleries/other/template.twig', 'twig');
        file_put_contents($this->public . '/uploads/galleries/other/styles.css', 'kept');

        $publisher = new TemplateAssetPublisher($this->plugin);
        $publisher->publish('uploads/galleries/demo/styles.css');

        self::assertSame('new', file_get_contents($this->public . '/uploads/galleries/demo/styles.css'));
        self::assertSame('kept', file_get_contents($this->public . '/uploads/galleries/other/styles.css'));
        foreach (['plugin.php', 'Services/A.php', 'uploads/galleries/other/template.twig', 'uploads/galleries/demo/template.twig'] as $file) {
            self::assertFileDoesNotExist($this->public . '/' . $file);
        }
        self::assertFileExists($this->plugin . '/plugin.php');

        $publisher->unpublish('uploads/galleries/demo');
        self::assertDirectoryDoesNotExist($this->public . '/uploads/galleries/demo');
        self::assertFileExists($this->plugin . '/uploads/galleries/demo/styles.css');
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
