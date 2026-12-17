<?php

declare(strict_types=1);

namespace App\Middlewares;

use App\Support\LazySession;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Applies LazySession::finalize() to the finished response, then makes sure no
 * cache can store anything that belongs to one visitor. Registered as one of
 * the outermost middlewares so it sees error pages too.
 */
class LazySessionMiddleware implements MiddlewareInterface
{
    /** @param (\Closure(): list<string>)|null $sentHeaders Raw headers queued with header()/setcookie(); for tests */
    public function __construct(private readonly ?\Closure $sentHeaders = null)
    {
    }

    public function process(Request $request, Handler $handler): Response
    {
        return $this->secureCaching(LazySession::finalize($handler->handle($request)));
    }

    private function secureCaching(Response $response): Response
    {
        $cacheControl = strtolower($response->getHeaderLine('Cache-Control'));

        if ($this->setsCookie($response) || ($cacheControl === '' && $response->hasHeader('X-CSRF-Token'))) {
            return $response
                ->withHeader('Cache-Control', 'private, no-store, max-age=0')
                ->withHeader('Pragma', 'no-cache')
                ->withHeader('Expires', '0');
        }

        // A stored copy would hand this visitor's token to others. Nothing
        // reads the header from a cacheable page: forms carry the token.
        if (!str_contains($cacheControl, 'no-store')) {
            $response = $response->withoutHeader('X-CSRF-Token');
        }

        // Without an Expires header Apache's mod_expires appends its own
        // max-age by content type, even to no-store answers.
        if ($cacheControl !== '' && !$response->hasHeader('Expires')) {
            $maxAge = !str_contains($cacheControl, 'no-store') && preg_match('/\bmax-age=(\d+)/', $cacheControl, $m)
                ? (int) $m[1]
                : 0;
            $response = $response->withHeader('Expires', $maxAge > 0 ? gmdate('D, d M Y H:i:s', time() + $maxAge) . ' GMT' : '0');
        }

        return $response;
    }

    private function setsCookie(Response $response): bool
    {
        if ($response->hasHeader('Set-Cookie')) {
            return true;
        }
        foreach ($this->sentHeaders !== null ? ($this->sentHeaders)() : headers_list() as $header) {
            if (stripos($header, 'Set-Cookie:') === 0) {
                return true;
            }
        }

        return false;
    }
}
