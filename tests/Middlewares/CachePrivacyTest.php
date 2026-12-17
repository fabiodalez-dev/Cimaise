<?php

declare(strict_types=1);

use App\Middlewares\CacheMiddleware;
use App\Middlewares\CsrfMiddleware;
use App\Middlewares\LazySessionMiddleware;
use App\Services\SettingsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class CachePrivacyTest extends TestCase
{
    private const TOKEN = 'abababababababababababababababababababababababababababababababab';
    /** @var array<string, mixed> */
    private array $session;
    private string $scriptName;

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? [];
        $this->scriptName = $_SERVER['SCRIPT_NAME'];
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SESSION = ['csrf' => self::TOKEN];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
        $_SERVER['SCRIPT_NAME'] = $this->scriptName;
    }

    /** @param list<string> $sentHeaders */
    private function serve(string $path, Response $answer, array $sentHeaders = [], bool $cache = true): ResponseInterface
    {
        $settings = $this->createMock(SettingsService::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed =>
            $key === 'performance.cache_enabled' ? $cache : $default);
        $inner = new CacheMiddleware($settings);
        $csrf = new CsrfMiddleware('');
        $chain = $this->handler(fn ($request) => $csrf->process($request, $this->handler(fn ($r) => $inner->process($r, $this->handler(fn () => $answer)))));

        return (new LazySessionMiddleware(static fn (): array => $sentHeaders))
            ->process((new ServerRequestFactory())->createServerRequest('GET', 'http://x.test' . $path), $chain);
    }

    private function handler(Closure $do): RequestHandlerInterface
    {
        return new class ($do) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $do)
            {
            }
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->do)($request);
            }
        };
    }

    private function page(string $body = '<p>page</p>', string $type = 'text/html'): Response
    {
        $response = new Response();
        $response->getBody()->write($body);
        return $response->withHeader('Content-Type', $type);
    }

    private static function assertPrivate(ResponseInterface $response): void
    {
        self::assertStringContainsString('private', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('0', $response->getHeaderLine('Expires'), 'without Expires, mod_expires appends its own max-age');
    }

    public function testPlainPageStaysPublicAndCarriesNoToken(): void
    {
        $response = $this->serve('/category/x', $this->page());
        self::assertStringStartsWith('public', $response->getHeaderLine('Cache-Control'));
        self::assertFalse($response->hasHeader('X-CSRF-Token'));
    }

    public function testResponseThatSetsACookieIsPrivate(): void
    {
        self::assertPrivate($this->serve('/category/x', $this->page(), ['Set-Cookie: PHPSESSID=abc; path=/']));
        self::assertPrivate($this->serve('/api/albums', $this->page('{}', 'application/json'), ['set-cookie: PHPSESSID=abc']));
    }

    public function testPageWithTheVisitorsTokenIsPrivate(): void
    {
        $response = $this->serve('/about', $this->page('<input value="' . self::TOKEN . '">'));
        self::assertPrivate($response);
        self::assertFalse($response->hasHeader('ETag'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sessions(): iterable
    {
        yield 'unlocked album' => [['album_access' => [4 => 1]]];
        yield 'NSFW consent' => [['nsfw_confirmed_global' => true]];
        yield 'NSFW album' => [['nsfw_confirmed' => [4 => true]]];
        yield 'admin' => [['admin_id' => 1]];
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('sessions')]
    public function testContentOfAVisitorWithAccessIsPrivate(array $state): void
    {
        $_SESSION += $state;
        self::assertPrivate($this->serve('/galleries', $this->page()));
        self::assertPrivate($this->serve('/api/albums', $this->page('{}', 'application/json')));
    }

    public function testWithCacheDisabledATokenIsStillNotStorable(): void
    {
        self::assertPrivate($this->serve('/category/x', $this->page(), cache: false));
    }

    public function testFeedsShareOneShortPolicy(): void
    {
        $rss = $this->serve('/feed.xml', $this->page('<rss/>', 'application/rss+xml'));
        $atom = $this->serve('/feed/atom', $this->page('<feed/>', 'application/atom+xml'));
        self::assertSame('public, max-age=900', $rss->getHeaderLine('Cache-Control'));
        self::assertSame($rss->getHeaderLine('Cache-Control'), $atom->getHeaderLine('Cache-Control'));
        self::assertTrue($rss->hasHeader('Expires') && $atom->hasHeader('Expires'));
        self::assertFalse($rss->hasHeader('X-CSRF-Token'));
        self::assertStringContainsString('immutable', $this->serve('/assets/site.css', $this->page('a{}', 'text/css'))->getHeaderLine('Cache-Control'));
    }

    public function testConsentCookieDoesNotGetTheAnonymous304(): void
    {
        $settings = $this->createMock(SettingsService::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $default);
        $cache = $this->createMock(App\Services\PageCacheService::class);
        $cache->method('getHash')->willReturn('hash');
        $middleware = new CacheMiddleware($settings);
        (new ReflectionProperty(CacheMiddleware::class, 'pageCacheService'))->setValue($middleware, $cache);
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://x.test/')->withHeader('If-None-Match', '*');
        $handler = $this->handler(fn () => $this->page()->withHeader('Cache-Control', 'no-store'));

        self::assertSame(304, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame(200, $middleware->process($request->withCookieParams(['nsfw_consent' => 'signed']), $handler)->getStatusCode());
    }

    public function testOnlyServedAddressesGetTheEarly304(): void
    {
        $settings = $this->createMock(SettingsService::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $key === 'galleries.slug' ? 'works' : $default);
        $cache = $this->createMock(App\Services\PageCacheService::class);
        $cache->method('getHash')->willReturn('hash');
        $cache->method('albumPageKeyForSlug')->willReturn('album');
        $middleware = new CacheMiddleware($settings);
        (new ReflectionProperty(CacheMiddleware::class, 'pageCacheService'))->setValue($middleware, $cache);
        $notFound = $this->handler(static fn (): Response => new Response(404));
        $status = static fn (string $path): int => $middleware->process(
            (new ServerRequestFactory())->createServerRequest('GET', 'http://x.test' . $path)->withHeader('If-None-Match', '*'),
            $notFound
        )->getStatusCode();

        foreach (['/galleries' => 304, '/works' => 304, '/album/one' => 304, '/galleries/' => 404, '/galleries//' => 404, '/works/' => 404, '/album/one/' => 404] as $path => $expected) {
            self::assertSame($expected, $status($path), $path);
        }
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function trackingAddresses(): iterable
    {
        yield 'root' => ['', '/api/analytics/track', 200];
        yield 'subfolder' => ['/photos', '/photos/api/analytics/track', 200];
        yield 'nested subfolder' => ['/a/b', '/a/b/api/analytics/track', 200];
        yield 'subfolder, other route' => ['/photos', '/photos/admin/settings', 400];
        yield 'prefix of another folder' => ['/photos', '/photos-x/api/analytics/track', 400];
        yield 'suffix only' => ['', '/admin/api/analytics/track', 400];
        yield 'longer address' => ['/photos', '/photos/api/analytics/track/x', 400];
        yield 'base path twice' => ['/photos', '/photos/photos/api/analytics/track', 400];
        yield 'install prefix inside admin' => ['/photos', '/photos/admin/install/x', 400];
    }

    #[DataProvider('trackingAddresses')]
    public function testCsrfExemptionFollowsTheBasePath(string $base, string $path, int $status): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://x.test' . $path);
        $ok = $this->handler(static fn () => new Response(200));
        self::assertSame($status, (new CsrfMiddleware($base))->process($request, $ok)->getStatusCode());

        $_SERVER['SCRIPT_NAME'] = $base . '/public/index.php';
        self::assertSame($status, (new CsrfMiddleware())->process($request, $ok)->getStatusCode(), 'detected base path');
    }
}
