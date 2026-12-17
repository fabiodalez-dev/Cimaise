<?php

declare(strict_types=1);

namespace App\Middlewares;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Rate limiting middleware with file-based storage.
 * Uses server-side file storage indexed by IP to prevent session cookie bypass.
 */
class RateLimitMiddleware implements MiddlewareInterface
{
    private readonly string $storageDir;
    private readonly AttemptLedger $ledger;

    /**
     * @param bool $countAllRequests When true every request consumes one slot of
     *   the window (plain request throttle), which is what a public endpoint
     *   such as the contact form or the search page needs. The default (false)
     *   keeps the outcome-based semantics: only recognised failures (bad
     *   login, wrong album password, 4xx download) are recorded and a
     *   successful auth resets the counter. For an endpoint whose outcome is
     *   never recognised as a failure that default records nothing at all.
     * @param string|null $storageDir Override of the counter directory
     *   (defaults to storage/rate_limits; mainly for tests).
     */
    public function __construct(
        int $maxAttempts = 5,
        int $windowSec = 600,
        private readonly bool $countAllRequests = false,
        ?string $storageDir = null
    ) {
        $this->ledger = new AttemptLedger($maxAttempts, $windowSec);
        // Use storage directory for rate limit data
        $this->storageDir = $storageDir ?? dirname(__DIR__, 2) . '/storage/rate_limits';
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0755, true);
        }
    }

    /** Resolve the client IP (shared TRUSTED_PROXIES policy, see ClientIp). */
    private function getClientIp(Request $request): string
    {
        return \App\Support\ClientIp::resolve($request->getServerParams());
    }

    /**
     * Get endpoint identifier with precise matching.
     *
     * $pattern is the matched Slim route pattern (e.g. "/album/{slug}/unlock")
     * when the middleware runs as route middleware. It is preferred over the
     * raw URI path for classification because it is independent of the
     * install base path (subdirectory installs) and of route parameters, so a
     * client cannot obtain a fresh counter by varying either.
     */
    private function getEndpointIdentifier(string $path, ?string $pattern): string
    {
        $route = $pattern ?? $path;

        // Album unlock keeps a per-album bucket: failures on one album must
        // not lock a visitor out of another one. Keyed on the DECODED,
        // lowercased path: Slim routes /album/pw%61lbum/unlock to the same album,
        // so the raw spelling must not mint a fresh bucket.
        if (preg_match('#/album/[^/]+/unlock$#', $route)) {
            return 'album_unlock:' . mb_strtolower(rawurldecode($path));
        }
        if (preg_match('#(^|/)(admin/)?login$#', $route)) {
            return 'login';
        }
        if (preg_match('#(^|/)download/image/[^/]+$#', $route)) {
            return 'download_image';
        }
        // The per-album NSFW consent POST must NOT key on the slug: a client
        // rotating slugs would otherwise get a fresh counter for each one.
        if (preg_match('#/album/[^/]+/nsfw-confirm$#', $route)) {
            return 'nsfw_confirm';
        }
        // Every other endpoint gets its own counter: the contact form, the
        // search page and the NSFW consent POSTs must not share one bucket per
        // IP (30 searches would otherwise block the contact form).
        return 'generic:' . $route;
    }

    private function tooManyAttempts(int $remaining): Response
    {
        $resp = new \Slim\Psr7\Response(429);
        $resp->getBody()->write("Too Many Attempts. Please try again in " . ceil($remaining / 60) . " minutes.");
        return $resp->withHeader('Retry-After', (string)$remaining);
    }

    /**
     * Clean up old rate limit files (call periodically).
     */
    public static function cleanup(string $storageDir, int $maxAge = 86400): void
    {
        $files = glob("{$storageDir}/*.json") ?: [];
        $now = time();

        foreach ($files as $file) {
            if ($now - filemtime($file) > $maxAge) {
                @unlink($file);
            }
        }
    }

    /**
     * Probabilistic cleanup: runs cleanup with ~1% chance per request.
     * This avoids the need for a cron job while preventing file accumulation.
     */
    private function maybeCleanup(): void
    {
        // 1% chance of running cleanup (1 in 100 requests)
        if (random_int(1, 100) === 1) {
            self::cleanup($this->storageDir);
        }
    }

    /**
     * Pattern of the route Slim matched for this request, or null when the
     * middleware runs before routing (or outside Slim, as in unit tests).
     */
    private function matchedRoutePattern(Request $request): ?string
    {
        $route = $request->getAttribute(\Slim\Routing\RouteContext::ROUTE);
        if ($route instanceof \Slim\Interfaces\RouteInterface) {
            return $route->getPattern();
        }
        return null;
    }

    public function process(Request $request, Handler $handler): Response
    {
        // Probabilistic cleanup of old rate limit files
        $this->maybeCleanup();

        $ip = $this->getClientIp($request);
        $path = $request->getUri()->getPath();
        $pattern = $this->matchedRoutePattern($request);

        // Use different keys for different endpoints to track separately
        $keyIdentifier = $this->getEndpointIdentifier($path, $pattern);
        $key = 'rl_' . sha1("{$keyIdentifier}:{$ip}");
        $now = time();

        $file = "{$this->storageDir}/{$key}.json";

        // Plain throttle: the request itself is the attempt, whatever the
        // handler answers. Recorded BEFORE the handler runs so a slow or
        // failing handler cannot be used to slip past the window.
        if ($this->countAllRequests) {
            $remaining = $this->ledger->hit($file, $now);
            return $remaining !== null ? $this->tooManyAttempts($remaining) : $handler->handle($request);
        }

        // Password checks hold a slot while they run, so parallel guesses are
        // counted too. Other endpoints (downloads) only look: a visitor opening
        // many files at once is not a failure.
        $slot = null;
        if ($keyIdentifier === 'login' || str_starts_with($keyIdentifier, 'album_unlock:')) {
            $slot = $this->ledger->reserve($file, $now);
            if (is_int($slot)) {
                return $this->tooManyAttempts($slot);
            }
        } else {
            $remaining = $this->ledger->retryAfter($file, $now);
            if ($remaining !== null) {
                return $this->tooManyAttempts($remaining);
            }
        }

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $e) {
            if ($slot !== null) {
                $this->ledger->settle($file, $slot, null, time());
            }
            throw $e;
        }

        // Detect failed attempts based on response type
        $isFailedAttempt = false;
        $isSuccessfulAuth = false;
        $statusCode = $response->getStatusCode();
        $isDownloadEndpoint = $keyIdentifier === 'download_image';

        // Login outcome is signalled by AuthController via the X-Auth-Result header
        // (robust against translations); only fall back to scanning the localized
        // response body when that header is absent. Body buffering is confined to the
        // login endpoint — every other route would otherwise pay the cost of fully
        // buffering its response (potentially large admin/gallery HTML) for a check
        // that never applies to it. Download endpoints never inspect the body at all.
        if ($keyIdentifier === 'login' && !$isDownloadEndpoint) {
            $authResult = $response->getHeaderLine('X-Auth-Result');
            if ($authResult === 'failed') {
                $isFailedAttempt = true;
            } elseif ($authResult === 'success') {
                $isSuccessfulAuth = true;
            } elseif ($authResult === '' && $statusCode === 200) {
                // Legacy fallback for handlers that don't emit X-Auth-Result.
                $body = (string)$response->getBody();
                // Rewind stream so downstream can read body (if seekable)
                if ($response->getBody()->isSeekable()) {
                    $response->getBody()->rewind();
                } else {
                    // Recreate body for non-seekable streams
                    $stream = fopen('php://temp', 'r+');
                    fwrite($stream, $body);
                    rewind($stream);
                    $response = $response->withBody(new \Slim\Psr7\Stream($stream));
                }
                if (
                    str_contains($body, 'Credenziali non valide') ||
                    str_contains($body, 'Invalid credentials') ||
                    str_contains($body, 'Login failed') ||
                    str_contains($body, 'Account disattivato') ||
                    str_contains($body, 'Account disabled')
                ) {
                    $isFailedAttempt = true;
                }
            }
        }

        // For album unlock: check for redirect with error parameter
        if ($statusCode === 302) {
            $location = $response->getHeaderLine('Location');
            if (str_contains($location, 'error=1') || str_contains($location, 'error=nsfw')) {
                $isFailedAttempt = true;
            }
            // For login: redirect back to /login indicates failure
            if ($keyIdentifier === 'login' && str_contains($location, '/login')) {
                $isFailedAttempt = true;
            }
            // Successful auth: redirect away from login without error
            if ($keyIdentifier === 'login' && !str_contains($location, '/login') && !str_contains($location, 'error=')) {
                $isSuccessfulAuth = true;
            }
            // Successful unlock: redirect without error parameter
            if (str_starts_with($keyIdentifier, 'album_unlock:') && !str_contains($location, 'error=')) {
                $isSuccessfulAuth = true;
            }
        }

        // M9: For downloads, only count failed attempts (4xx status), not every request
        $isDownloadFailure = $isDownloadEndpoint && $statusCode >= 400 && $statusCode < 500;

        // Only touch the counter when there is something to record or release.
        $success = $isSuccessfulAuth ? true : ($isFailedAttempt || $isDownloadFailure ? false : null);
        if ($slot !== null || $success !== null) {
            $this->ledger->settle($file, $slot, $success, time());
        }

        return $response;
    }
}
