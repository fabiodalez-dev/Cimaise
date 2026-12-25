<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class AlbumPreviewTest extends TestCase
{
    private function render(string $edition, int $coverId): string
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/app/Views'));
        $twig->addFunction(new TwigFunction('trans', static fn (string $key): string => $key));
        $photos = [];
        foreach ([11, 12, 13, 14] as $id) {
            $photos[] = [
                'id' => $id,
                'fallback_src' => "/media/protected/{$id}/sm.jpg",
                'sources' => ['avif' => ["/media/protected/{$id}/md.avif 800w"]],
                'variants' => [['variant' => 'md', 'format' => 'jpg', 'width' => 800, 'path' => "/media/{$id}_md.jpg"]],
            ];
        }
        $viewer = in_array($edition, ['panel-notes', 'cover-rail', 'hero', 'minimal-album-page'], true);
        return $twig->render('frontend/_edition_preview.twig', [
            'album' => ['cover' => ['id' => $coverId], 'title' => 'Gallery'],
            'base_path' => '/site',
            'images' => $photos,
            'count' => count($photos),
            'edition' => $edition,
            'browse' => $viewer,
            'spread' => !$viewer,
        ]);
    }

    public function testViewerUsesOnlyTheAuthorizedAlbumCoverAndSources(): void
    {
        foreach (['panel-notes', 'cover-rail', 'hero', 'minimal-album-page'] as $edition) {
            $html = $this->render($edition, 13);
            self::assertStringContainsString('data-frame="13"', $html);
            self::assertStringContainsString('/site/media/protected/13/sm.jpg', $html);
            self::assertStringContainsString('/site/media/protected/13/md.avif 800w', $html);
            self::assertStringNotContainsString('/media/13_md.jpg', $html);
            self::assertSame(1, substr_count($html, '<picture>'));
            self::assertSame(2, substr_count($html, 'data-move='));
            self::assertSame(in_array($edition, ['panel-notes', 'cover-rail'], true), str_contains($html, 'class="edition-strip"'));
        }
    }

    public function testSpreadsAreDistinctAndFallbackToTheFirstAvailablePhoto(): void
    {
        foreach (['classic' => [13, 11, 12, 14], 'atlas-editorial' => [13, 11], 'quiet-stack' => [13, 11, 12]] as $edition => $ids) {
            $html = $this->render($edition, 13);
            preg_match_all('/data-frame="(\d+)"/', $html, $matches);
            self::assertSame($ids, array_map('intval', $matches[1]));
            self::assertStringNotContainsString('edition-strip', $html);
            self::assertStringContainsString('data-frame="11"', $this->render($edition, 999));
        }
    }
}
