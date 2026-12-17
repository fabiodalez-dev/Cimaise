<?php

declare(strict_types=1);

use App\Support\PagePermalinks;
use App\Support\RouteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;

final class PagePermalinksTest extends TestCase
{
    private const DEFAULTS = ['about' => 'about', 'galleries' => 'galleries', 'license' => 'license', 'privacy' => 'privacy-policy', 'cookie' => 'cookie-policy'];

    /** @return iterable<string, array{array<string, string>, array<string, string>}> */
    public static function settings(): iterable
    {
        yield 'defaults' => [[], []];
        yield 'all custom' => [
            ['about' => 'chi-sono', 'galleries' => 'portfolio', 'license' => 'licenza', 'privacy' => 'privacy', 'cookie' => 'cookies'],
            ['about' => 'chi-sono', 'galleries' => 'portfolio', 'license' => 'licenza', 'privacy' => 'privacy', 'cookie' => 'cookies'],
        ];
        yield 'made safe' => [['galleries' => ' /My Work/ ', 'about' => 'a--b_c'], ['galleries' => 'my-work', 'about' => 'a-b-c']];
        yield 'pattern syntax is not a route pattern' => [['galleries' => '{slug:.+}'], ['galleries' => 'slug']];
        yield 'reserved words' => [['about' => 'admin', 'galleries' => 'album', 'license' => 'assets', 'privacy' => 'API', 'cookie' => '///'], []];
        yield 'default of another page' => [['about' => 'license', 'galleries' => 'privacy-policy'], []];
        yield 'duplicate: the first page keeps it' => [['about' => 'info', 'license' => 'info', 'cookie' => 'info'], ['about' => 'info']];
        yield 'existing public directory' => [['galleries' => 'media'], []];
    }

    /**
     * @param array<string, string> $configured
     * @param array<string, string> $expected
     */
    #[DataProvider('settings')]
    public function testResolve(array $configured, array $expected): void
    {
        self::assertSame($expected + self::DEFAULTS, array_replace($expected, PagePermalinks::resolve($configured + self::DEFAULTS)));
    }

    public function testEveryApplicationAddressIsReserved(): void
    {
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/app/Config/routes.php')($app, ['db' => null]);
        $taken = [...PagePermalinks::RESERVED, ...array_values(self::DEFAULTS)];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $segment = preg_split('#[/\[{]#', ltrim($route->getPattern(), '/'))[0] ?? '';
            // Slugs never contain a dot, so /feed.xml cannot collide.
            if ($segment !== '' && !str_contains($segment, '.')) {
                self::assertContains($segment, $taken, $route->getPattern());
            }
        }
    }

    public function testAChangedSlugChangesTheRouteCacheFile(): void
    {
        $dir = sys_get_temp_dir() . '/cimaise_permalinks_' . bin2hex(random_bytes(5));
        $file = static function (string $slug) use ($dir): ?string {
            $app = AppFactory::create();
            $app->get('/galleries', static fn () => null);
            $app->get('/' . $slug, static fn () => null);
            return RouteCache::configure($app->getRouteCollector(), $dir);
        };
        try {
            self::assertNotSame($file('portfolio'), $file('works'));
        } finally {
            @rmdir($dir);
        }
    }
}
