<?php

declare(strict_types=1);

namespace App\Middlewares;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * File-based rate limiting middleware without Redis dependency
 * Uses filesystem for persistent rate limiting across server restarts
 */
class FileBasedRateLimitMiddleware implements MiddlewareInterface
{
    /**
     * Response header set by AuthController to signal the auth outcome.
     * Used for login throttling detection instead of matching localized body
     * text (which silently breaks whenever translations change).
     */
    private const AUTH_RESULT_HEADER = 'X-Auth-Result';

    private readonly string $storageDir;
    private readonly AttemptLedger $ledger;

    /**
     * @param bool $countAllRequests When true every request consumes one slot of
     *   the window (plain request throttle). The default (false) keeps the
     *   login semantics: only failed attempts count and a success resets the
     *   counter — which for an endpoint that always answers 2xx (analytics
     *   beacons) means the limit can never trigger.
     */
    public function __construct(
        string $storageDir,
        int $maxAttempts = 5,
        private readonly int $windowSec = 600,
        private readonly string $keyPrefix = 'rate_limit',
        private readonly bool $countAllRequests = false
    ) {
        $this->storageDir = rtrim($storageDir, '/');
        $this->ledger = new AttemptLedger($maxAttempts, $windowSec);

        // Ensure storage directory exists
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0750, true);
        }
    }

    /**
     * Enforce the per-IP+endpoint limit: short-circuit with 429 when exceeded,
     * otherwise run the handler, record failures / clear on success, and strip
     * the internal auth-result sentinel from the outgoing response.
     */
    public function process(Request $request, Handler $handler): Response
    {
        $ip = $this->getClientIp($request);
        $path = $this->canonicalPath($request);
        $method = $request->getMethod();

        // Create unique key for this IP + endpoint
        $key = $this->keyPrefix . '_' . hash('sha256', $ip . ':' . $path . ':' . $method);
        $filePath = $this->storageDir . '/' . $key . '.json';

        $now = time();

        // Plain throttle: the request itself is the attempt, regardless of
        // outcome. Read, check and record happen under ONE lock, BEFORE the
        // handler runs, so neither concurrent requests nor a slow/failing
        // handler can slip past the window.
        if ($this->countAllRequests) {
            if ($this->ledger->hit($filePath, $now) !== null) {
                return $this->createRateLimitResponse();
            }

            return $handler->handle($request)->withoutHeader(self::AUTH_RESULT_HEADER);
        }

        // The attempt takes its slot BEFORE the handler runs: password checks
        // are slow, so parallel guesses would otherwise all pass the check
        // before the first failure is written.
        $slot = $this->ledger->reserve($filePath, $now);
        if (is_int($slot)) {
            return $this->createRateLimitResponse();
        }

        $success = null;
        try {
            $response = $handler->handle($request);
            if ($this->isSuccessfulAttempt($request, $response)) {
                $success = true;
            } elseif ($this->isFailedAttempt($request, $response)) {
                $success = false;
            }
        } finally {
            $this->ledger->settle($filePath, $slot, $success, time());
        }

        // Never leak the internal auth-outcome signal to the client.
        return $response->withoutHeader(self::AUTH_RESULT_HEADER);
    }

    /** Resolve the client IP (shared TRUSTED_PROXIES policy, see ClientIp). */
    private function getClientIp(Request $request): string
    {
        return \App\Support\ClientIp::resolve($request->getServerParams());
    }

    /**
     * Canonical endpoint for keying and outcome classification: the matched
     * route pattern when available, otherwise the percent-DECODED path. The
     * raw path has many spellings (/admin/l%6Fgin) that Slim routes to the
     * same handler, so it must never be the bucket identity.
     */
    private function canonicalPath(Request $request): string
    {
        $route = $request->getAttribute(\Slim\Routing\RouteContext::ROUTE);
        if ($route instanceof \Slim\Interfaces\RouteInterface) {
            return $route->getPattern();
        }
        return rawurldecode($request->getUri()->getPath());
    }

    private function isLoginEndpoint(Request $request): bool
    {
        return $this->keyPrefix === 'login' || str_contains($this->canonicalPath($request), '/login');
    }

    /**
     * Check if the request was a failed attempt (e.g., failed login).
     *
     * Login outcome is read from the AUTH_RESULT_HEADER sentinel set by
     * AuthController, never from localized body text. For non-login endpoints
     * we fall back to treating 4xx as a failure.
     */
    private function isFailedAttempt(Request $request, Response $response): bool
    {
        if ($this->isLoginEndpoint($request)) {
            return $response->getHeaderLine(self::AUTH_RESULT_HEADER) === 'failed';
        }

        // For other endpoints, consider 4xx errors as failed attempts
        return $response->getStatusCode() >= 400 && $response->getStatusCode() < 500;
    }

    /**
     * Whether the response counts as a success that clears the counter. For
     * `/login` only an explicit `X-Auth-Result: success` qualifies; other
     * endpoints treat any 2xx as success.
     */
    private function isSuccessfulAttempt(Request $request, Response $response): bool
    {
        // For login endpoints, only an explicit success signal clears the counter.
        // (Previously any 2xx — including the rendered error page — wrongly cleared it.)
        if ($this->isLoginEndpoint($request)) {
            return $response->getHeaderLine(self::AUTH_RESULT_HEADER) === 'success';
        }

        return $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
    }

    /** Build the 429 Too Many Requests JSON response with a Retry-After header. */
    private function createRateLimitResponse(): Response
    {
        $response = new \Slim\Psr7\Response(429);

        $retryAfter = $this->windowSec;
        $errorMessage = json_encode([
            'error' => 'Too many attempts',
            'message' => "Rate limit exceeded. Try again in {$retryAfter} seconds.",
            'retry_after' => $retryAfter
        ]);

        $response->getBody()->write($errorMessage);

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Retry-After', (string)$retryAfter);
    }

    /**
     * Cleanup old rate limit files (call this periodically)
     */
    public function cleanup(): int
    {
        $cleaned = 0;
        $cutoffTime = time() - max($this->windowSec * 2, AttemptLedger::PENDING_MAX_SEC); // Nothing in the file counts any more

        try {
            $files = glob($this->storageDir . '/' . $this->keyPrefix . '_*.json');
            if ($files === false) {
                return 0;
            }

            foreach ($files as $file) {
                $mtime = filemtime($file);
                if ($mtime !== false && $mtime < $cutoffTime && unlink($file)) {
                    $cleaned++;
                }
            }
        } catch (\Throwable) {
            // Ignore cleanup errors
        }

        return $cleaned;
    }
}
