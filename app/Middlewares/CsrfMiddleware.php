<?php

declare(strict_types=1);

namespace App\Middlewares;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

class CsrfMiddleware implements MiddlewareInterface
{
    /** @var array<string> */
    private array $validateMethods = ['POST','PUT','PATCH','DELETE'];

    private readonly string $basePath;

    /** @param string|null $basePath Install base path; detected like public/index.php does when null */
    public function __construct(?string $basePath = null)
    {
        if ($basePath === null) {
            $basePath = PHP_SAPI === 'cli-server' ? '' : str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
            if (str_ends_with($basePath, '/public')) {
                $basePath = substr($basePath, 0, -7);
            }
        }
        $this->basePath = rtrim($basePath, '/.');
    }

    public function process(Request $request, Handler $handler): Response
    {
        if (!isset($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }

        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();
        // Only a whole leading segment is the base path (/foo is not /foobar),
        // and what is left must match the exempt address exactly.
        if ($this->basePath !== '' && str_starts_with($path, $this->basePath . '/')) {
            $path = substr($path, strlen($this->basePath));
        }

        // Skip CSRF validation for installer and public analytics tracking routes
        // Note: /admin/login now requires CSRF for security hardening
        if ((str_starts_with($path, '/install/') && $method === 'POST') ||
            ($path === '/api/analytics/track' && $method === 'POST')) {
            return $handler->handle($request);
        }

        if (in_array($method, $this->validateMethods, true)) {
            $parsed = (array)($request->getParsedBody() ?? []);
            $token = $parsed['csrf'] ?? $request->getHeaderLine('X-CSRF-Token');

            if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
                $response = new \Slim\Psr7\Response(400);
                $accept = $request->getHeaderLine('Accept');
                if (stripos($accept, 'application/json') !== false) {
                    $response->getBody()->write(json_encode(['ok' => false,'error' => 'Invalid CSRF token']));
                    return $response->withHeader('Content-Type', 'application/json');
                }
                $response->getBody()->write('Invalid CSRF token');
                return $response;
            }
            // Do not rotate token to avoid breaking parallel forms/AJAX
        }
        // Pass down the chain
        $response = $handler->handle($request);
        // Expose the current CSRF token so clients can update their token after
        // POSTs — but never on image responses (/media/ variants and the like):
        // those are long-cacheable (public, immutable), and a shared cache/CDN
        // would store one visitor's session-bound token and replay it to every
        // other visitor. Content-Type is used instead of the path so the guard
        // also holds for subdirectory installs (prefixed request paths).
        $isImage = str_starts_with($response->getHeaderLine('Content-Type'), 'image/');
        if (isset($_SESSION['csrf']) && !$isImage) {
            return $response->withHeader('X-CSRF-Token', $_SESSION['csrf']);
        }
        return $response;
    }
}
