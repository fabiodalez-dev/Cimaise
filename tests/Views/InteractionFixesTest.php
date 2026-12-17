<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class InteractionFixesTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public function testClearFiltersButtonIsNotShadowedByASecondPanel(): void
    {
        self::assertStringNotContainsString('id="clear-filters"', self::read('app/Views/frontend/_layout.twig'));
        self::assertSame(1, substr_count(self::read('app/Views/frontend/_galleries_filters.twig'), 'id="clear-filters"'));
    }

    public function testEveryGalleriesTemplateLinksItsAlbums(): void
    {
        foreach (glob(dirname(__DIR__, 2) . '/app/Views/frontend/galleries*.twig') ?: [] as $file) {
            self::assertDoesNotMatchRegularExpression('/role=\\\\?"link\\\\?"/', (string) file_get_contents($file), basename($file));
        }
    }

    public function testNewServiceWorkerDoesNotReloadOpenTabsByItself(): void
    {
        $runtime = self::read('app/Views/frontend/_pwa_runtime.twig');
        self::assertSame(1, substr_count($runtime, 'location.reload()'), 'only the Reload button of the banner reloads');
        self::assertDoesNotMatchRegularExpression('/controllerchange[^}]*location\.reload/s', $runtime);
    }

    public function testModernHomeWrapsEachColumnOnItsOwnHeight(): void
    {
        $js = self::read('resources/js/home-modern.js');
        self::assertStringContainsString('const wrapHeight = items.length * itemHeight;', $js);
        self::assertDoesNotMatchRegularExpression('#length / 2\) \* itemHeight#', $js);
    }

    public function testCustomFieldOptionsAreMarkedInBothAlbumForms(): void
    {
        foreach (['create', 'edit'] as $form) {
            $twig = self::read("app/Views/admin/albums/$form.twig");
            self::assertStringContainsString('name="custom_fields_marked" value="{{ optionMark }}"', $twig, $form);
            self::assertStringContainsString('<option value="{{ optionMark }}:{{ value.id }}"', $twig, $form);
        }
        self::assertStringNotContainsString('isCustom and saved.value', self::read('app/Views/admin/albums/edit.twig'), 'hides a typed "0"');
    }

    /** The unhashed copy is what the installer, the preload hints and the service worker use. */
    public function testUnhashedStylesheetMatchesTheBuild(): void
    {
        $manifest = json_decode(self::read('public/assets/.vite/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            self::read('public/assets/' . $manifest['resources/app.css']['file']),
            self::read('public/assets/app.css')
        );
    }
}
