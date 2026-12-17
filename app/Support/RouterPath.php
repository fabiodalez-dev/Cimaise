<?php

declare(strict_types=1);

namespace App\Support;

use Slim\Psr7\Factory\UriFactory;

/**
 * The request path exactly as the router will match it, for code that has to
 * decide before routing (plugin gates on `cimaise_init`, the maintenance page).
 *
 * parse_url() on the raw REQUEST_URI disagrees with the router: it reads
 * `//admin/users` as host "admin" + path "/users" and rejects `///x`, while
 * the router collapses the leading slashes and serves /admin/users. A gate
 * built on it can be walked around, so the same PSR-7 factory is used here.
 */
final class RouterPath
{
    /**
     * Decoded path relative to the install base path, always starting with one
     * slash.
     *
     * @param array<string, mixed> $server
     * @throws \InvalidArgumentException When the request line cannot be parsed;
     *                                   gates must treat that as "not allowed".
     */
    public static function fromServer(array $server, ?string $sapi = null): string
    {
        $path = '/' . ltrim(rawurldecode((new UriFactory())->createFromGlobals($server)->getPath()), '/');
        $base = self::basePath($server, $sapi ?? PHP_SAPI);

        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }

        return '/' . ltrim($path, '/');
    }

    /**
     * Same rule as public/index.php: no base path on the built-in server, and
     * the public/ directory is never part of it.
     *
     * @param array<string, mixed> $server
     */
    private static function basePath(array $server, string $sapi): string
    {
        if ($sapi === 'cli-server') {
            return '';
        }
        $base = rtrim(str_replace('\\', '/', dirname((string) ($server['SCRIPT_NAME'] ?? ''))), '/.');

        return str_ends_with($base, '/public') ? substr($base, 0, -7) : $base;
    }
}
