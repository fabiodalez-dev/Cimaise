<?php

/**
 * Application Updater
 *
 * Handles version checking, downloading, and installing updates from GitHub releases.
 * Supports both SQLite and MySQL databases.
 *
 * Log output: storage/logs/app-*.log (filter with grep -i "updater")
 */

declare(strict_types=1);

namespace App\Support;

use PDO;
use Exception;
use ZipArchive;

class Updater
{
    /** Default GitHub API base URL (override with env UPDATER_API_BASE) */
    private const DEFAULT_API_BASE = 'https://api.github.com';

    /** Seconds to wait for a GitHub API answer, and limit for starting another attempt. */
    private const API_TIMEOUT = 10;

    /** Default GitHub repository slug (override with env UPDATER_REPO) */
    private const DEFAULT_REPO = 'fabiodalez-dev/cimaise';

    /**
     * Exception code marking a *transient* GitHub failure (5xx / 429 / connection
     * drop) that survived the in-request retries. Callers that would otherwise
     * flatten an exception to a null/"not found" result (e.g. getReleaseByVersion)
     * inspect this code to re-throw instead, so a momentary GitHub outage is never
     * reported to the user as a missing release.
     */
    private const ERR_GITHUB_UNAVAILABLE = 503;

    /**
     * First release whose package carries a publisher signature
     * (`cimaise-vX.Y.Z.zip.sig`, produced by the `sign` job of
     * .github/workflows/release.yml; see PluginSignature::packageMessage()).
     *
     * Staged rollout (docs/updater.md, "Firma del pacchetto"):
     *  - target >= this version  -> the signature is MANDATORY (fail closed);
     *  - installed >= this version -> also mandatory, whatever the target: an
     *    install that already verifies publisher signatures never goes back to
     *    a digest-only package, so a downgrade to an old, unsigned release
     *    cannot be used to slip in a re-uploaded asset (ratchet);
     *  - otherwise (an older install updating to a pre-signature release,
     *    which only happens in dev/test trees) the legacy digest-only check
     *    applies, logged as a warning.
     * The comparison counts pre-releases of this version as signed
     * (1.4.30-rc.1 >= 1.4.30-dev), since they come from the same workflow.
     *
     * MUST equal the first version tagged with the signing workflow in place.
     */
    public const PACKAGE_SIGNATURE_REQUIRED_FROM = '1.4.30';

    /** How many update_* database dumps createBackup() leaves in storage/backups. */
    public const BACKUPS_TO_KEEP = 5;

    /**
     * Whether installing $target over $current would go backwards. A signed
     * older release is still a valid package, so the signature alone does not
     * stop a rollback onto code with already-fixed vulnerabilities (or onto a
     * schema older than the database). Re-installing the same version is not
     * a downgrade. An unparseable target counts as a downgrade (fail closed);
     * an unparseable local version.json cannot be ordered against anything,
     * so it does not block the update that would repair it.
     */
    public static function isDowngrade(string $target, string $current): bool
    {
        $grammar = '/^v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\z/';
        if (preg_match($grammar, trim($target), $t) !== 1) {
            return true;
        }
        if (preg_match($grammar, trim($current), $c) !== 1) {
            return false;
        }

        return version_compare($t[1], $c[1], '<');
    }

    /** Upper bound for a downloaded .sig asset (a real one is 89 bytes). */
    private const MAX_SIGNATURE_BYTES = 1024;

    private readonly string $rootPath;
    private readonly string $backupPath;
    private readonly string $tempPath;

    /** @var array<string> Files/directories to preserve during update */
    private array $preservePaths = [
        '.env',
        // 'storage/' is the catch-all: every existing file under storage/ is
        // user/runtime data and must survive updates. Shipping skeleton dirs
        // still works because copyDirectory() only skips targets that EXIST —
        // missing dirs/.gitkeep from the package are still created.
        'storage/',
        'storage/originals',
        'storage/backups',
        'storage/cache',
        'storage/logs',
        'storage/tmp',
        'storage/translations',
        'public/media',
        'public/.htaccess',
        'public/robots.txt',
        // Generated per-install from the uploaded logo (prefix matches:
        // favicon.ico, favicon-*.png, android-chrome-*.png, icon-*.png)
        'public/favicon',
        'public/apple-touch-icon.png',
        'public/android-chrome-',
        'public/icon-',
        'public/site.webmanifest',
        'public/sitemap.xml',
        'public/sitemap_index.xml',
        'database/database.sqlite',
        'database/database.sqlite-wal',
        'database/database.sqlite-shm',
        'CLAUDE.md',
    ];

    /**
     * Directories to skip completely during update.
     * @var array<string>
     */
    private array $skipPaths = [
        '.git',
        'node_modules',
    ];

    /** @var list<string> Paths created by the running installation, in order. */
    private array $createdPaths = [];

    private readonly bool $dockerDeployment;

    public function __construct(private readonly Database $db, ?bool $dockerDeployment = null)
    {
        $this->dockerDeployment = $dockerDeployment ?? DockerEnvironment::detected();
        $this->rootPath = dirname(__DIR__, 2);
        $this->backupPath = $this->rootPath . '/storage/backups';
        // Use storage/tmp instead of sys_get_temp_dir() for shared hosting compatibility
        $storageTmp = $this->rootPath . '/storage/tmp';

        // Ensure storage/tmp directory exists
        if (!is_dir($storageTmp)) {
            @mkdir($storageTmp, 0755, true);
        }

        // Clean up old update temp directories to free disk space
        $this->cleanupOldTempDirs($storageTmp);

        $this->tempPath = $storageTmp . '/cimaise_update_' . uniqid('', true);

        $this->debugLog('DEBUG', 'Updater initialized', [
            'rootPath' => $this->rootPath,
            'backupPath' => $this->backupPath,
            'tempPath' => $this->tempPath,
            'php_version' => PHP_VERSION,
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'allow_url_fopen' => ini_get('allow_url_fopen'),
            'curl_available' => extension_loaded('curl'),
            'openssl_available' => extension_loaded('openssl'),
            'zip_available' => class_exists('ZipArchive'),
            'database_type' => $this->db->isSqlite() ? 'sqlite' : 'mysql',
        ]);

        // Ensure backup directory exists
        if (!is_dir($this->backupPath) && (!mkdir($this->backupPath, 0755, true) && !is_dir($this->backupPath))) {
            $this->debugLog('ERROR', 'Cannot create backup directory', [
                'path' => $this->backupPath,
                'error' => error_get_last()
            ]);
            throw new \RuntimeException(sprintf('Cannot create backup directory: %s', $this->backupPath));
        }
    }

    /**
     * Debug logging helper - logs to both Logger and error_log
     */
    private function debugLog(string $level, string $message, array $context = []): void
    {
        $fullMessage = "[Updater] {$message}";

        // Always log to error_log for immediate visibility
        error_log($fullMessage . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // Also log to Logger
        $method = strtolower($level);
        if (method_exists(Logger::class, $method)) {
            Logger::$method($fullMessage, $context, 'updater');
        } else {
            Logger::info($fullMessage, $context, 'updater');
        }
    }

    /**
     * Clean up old temporary update directories to free disk space.
     * Removes directories older than 1 hour.
     */
    private function cleanupOldTempDirs(string $tmpDir): void
    {
        if (!is_dir($tmpDir)) {
            return;
        }

        // Clean up old update temp directories
        $dirs = @glob($tmpDir . '/cimaise_update_*', GLOB_ONLYDIR);
        if ($dirs === false) {
            return;
        }

        $now = time();
        $maxAge = 3600; // 1 hour

        foreach ($dirs as $dir) {
            $mtime = @filemtime($dir);
            if ($mtime !== false && ($now - $mtime) > $maxAge) {
                $this->debugLog('DEBUG', 'Cleaning old temp directory', ['path' => $dir, 'age_hours' => round(($now - $mtime) / 3600, 2)]);
                $this->deleteDirectorySafe($dir);
            }
        }

        // Also clean up old app backup directories in storage/tmp (not storage/backups)
        $appBackups = @glob($tmpDir . '/cimaise_app_backup_*', GLOB_ONLYDIR);
        if ($appBackups !== false) {
            foreach ($appBackups as $backup) {
                $mtime = @filemtime($backup);
                if ($mtime !== false && ($now - $mtime) > $maxAge) {
                    $this->debugLog('DEBUG', 'Cleaning old app backup temp directory', ['path' => $backup]);
                    $this->deleteDirectorySafe($backup);
                }
            }
        }
    }

    /**
     * Delete a single file, refusing any target that resolves outside the
     * application root. Every unlink in this class funnels through here so a
     * traversal path in a malicious/malformed update package or patch
     * instruction can never remove a file outside the install tree.
     *
     * The final path component is NOT dereferenced (parent realpath + basename),
     * so a symlink is removed as the link itself, and a symlinked target is
     * never followed out of the root for the containment check.
     *
     * Idempotent: a missing file counts as success. Returns false (and logs to
     * the security channel) when the resolved path escapes $this->rootPath.
     */
    private function safeUnlink(string $path): bool
    {
        if (!is_file($path) && !is_link($path)) {
            return true; // already gone — idempotent
        }

        $root   = realpath($this->rootPath);
        $parent = realpath(dirname($path));
        $real   = ($parent === false) ? false : $parent . DIRECTORY_SEPARATOR . basename($path);

        if ($root === false || $real === false
            || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            Logger::warning(
                '[Updater] refused unlink outside application root',
                ['path' => $path],
                'security'
            );
            return false;
        }

        // nosemgrep: php.lang.security.unlink-use.unlink-use -- $real is realpath-confined to $this->rootPath directly above; this is the single audited deletion sink for the class.
        return @unlink($real);
    }

    /**
     * Last-resort directory removal when the ordinary recursive delete left
     * entries behind (typically read-only files/dirs). Recursively relaxes
     * permissions, then retries the normal PHP delete — no shell, so there is
     * no command-injection surface. Best-effort: callers re-check is_dir().
     */
    private function forceDeleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        @chmod($dir, 0777);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            @chmod($item->getPathname(), 0777);
        }

        $this->deleteDirectory($dir);
    }

    /**
     * Safely delete a directory (for cleanup, doesn't throw on failure)
     */
    private function deleteDirectorySafe(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = @scandir($dir);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if ($file === '.') {
                continue;
            }
            if ($file === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_dir($path)) {
                $this->deleteDirectorySafe($path);
            } else {
                $this->safeUnlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Get current installed version (read from version.json on every call,
     * so it changes when another process installs an update).
     *
     * @phpstan-impure
     */
    public function getCurrentVersion(): string
    {
        $versionFile = $this->rootPath . '/version.json';

        $this->debugLog('DEBUG', 'Reading current version', ['file' => $versionFile]);

        if (!file_exists($versionFile)) {
            $this->debugLog('WARNING', 'version.json not found', ['path' => $versionFile]);
            return '0.0.0';
        }

        $content = file_get_contents($versionFile);
        if ($content === false) {
            $this->debugLog('ERROR', 'Cannot read version.json', [
                'path' => $versionFile,
                'error' => error_get_last()
            ]);
            return '0.0.0';
        }

        $data = json_decode($content, true);
        if (!is_array($data) || !isset($data['version'])) {
            $this->debugLog('ERROR', 'Invalid version.json', [
                'content' => $content,
                'json_error' => json_last_error_msg()
            ]);
            return '0.0.0';
        }

        $this->debugLog('INFO', 'Current version detected', ['version' => $data['version']]);
        return $data['version'];
    }

    /**
     * Check for available updates from GitHub
     * @return array{available: bool, current: string, latest: string, release: array|null, package_asset: bool, asset_name: string|null, error: string|null}
     */
    public function checkForUpdates(): array
    {
        $currentVersion = $this->getCurrentVersion();

        $this->debugLog('INFO', 'Checking for updates', [
            'current_version' => $currentVersion
        ]);

        try {
            $release = $this->getLatestRelease();

            if ($release === null) {
                $this->debugLog('WARNING', 'No release found on GitHub');
                return [
                    'available' => false,
                    'current' => $currentVersion,
                    'latest' => $currentVersion,
                    'release' => null,
                    'package_asset' => false,
                    'asset_name' => null,
                    'error' => 'Unable to fetch release information'
                ];
            }

            $latestVersion = ltrim((string) $release['tag_name'], 'v');
            $updateAvailable = version_compare($latestVersion, $currentVersion, '>');

            // Surface whether the release carries the installable package asset:
            // a release without it cannot be installed (the workflow failed) and
            // the UI must warn instead of offering a doomed update.
            $packageAsset = $this->findPackageAsset($release);

            $this->debugLog('INFO', 'Check completed', [
                'current' => $currentVersion,
                'latest' => $latestVersion,
                'update_available' => $updateAvailable,
                'release_name' => $release['name'] ?? 'N/A',
                'published_at' => $release['published_at'] ?? 'N/A',
                'package_asset' => $packageAsset['name'] ?? null
            ]);

            return [
                'available' => $updateAvailable,
                'current' => $currentVersion,
                'latest' => $latestVersion,
                'release' => $release,
                'package_asset' => $packageAsset !== null,
                'asset_name' => $packageAsset['name'] ?? null,
                'error' => null
            ];

        } catch (Exception $e) {
            $this->debugLog('ERROR', 'Error checking updates', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            return [
                'available' => false,
                'current' => $currentVersion,
                'latest' => $currentVersion,
                'release' => null,
                'package_asset' => false,
                'asset_name' => null,
                'error' => $e->getMessage(),
                'rate_limited' => $e->getCode() === 429,
            ];
        }
    }

    /**
     * Read an environment value ($_ENV / $_SERVER / getenv) as string.
     */
    private function envValue(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return is_string($value) ? trim($value) : '';
    }

    /**
     * GitHub API base URL (env override: UPDATER_API_BASE) without trailing slash.
     */
    private function apiBase(): string
    {
        $base = $this->envValue('UPDATER_API_BASE');
        // HTTPS only: the base receives the bearer token and serves release
        // metadata. Plain http is allowed for loopback test servers only.
        $isLoopbackHttp = (bool) preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?(/|$)#i', $base);
        if ($base === '' || (!preg_match('#^https://#i', $base) && !$isLoopbackHttp)) {
            $base = self::DEFAULT_API_BASE;
        }
        return rtrim($base, '/');
    }

    /**
     * GitHub repository slug "owner/name" (env override: UPDATER_REPO).
     */
    private function repoSlug(): string
    {
        $repo = $this->envValue('UPDATER_REPO');
        if ($repo === '' || !preg_match('#^[\w.-]+/[\w.-]+$#', $repo)) {
            return self::DEFAULT_REPO;
        }
        return $repo;
    }

    public function hasEnvironmentToken(): bool
    {
        return $this->envValue('UPDATER_GITHUB_TOKEN') !== '';
    }

    /**
     * Optional GitHub bearer token. The env var UPDATER_GITHUB_TOKEN wins;
     * otherwise an admin-configured token, stored encrypted-at-rest in the
     * settings table (key `updater.github_token`, "ENC:" wire format), is
     * decrypted on demand. Decrypt failure / missing key yields no token —
     * never a plaintext leak.
     */
    private function githubToken(): string
    {
        $env = $this->envValue('UPDATER_GITHUB_TOKEN');
        if ($env !== '') {
            return $env;
        }

        try {
            $stored = (new \App\Services\SettingsService($this->db))->get('updater.github_token');
            if (is_string($stored) && $stored !== '') {
                $plain = \App\Support\SecretBox::decrypt($stored);
                if (is_string($plain) && $plain !== '') {
                    return $plain;
                }
            }
        } catch (\Throwable) {
            // Settings unavailable (e.g. mid-install) — fall through to none.
        }

        return '';
    }

    /**
     * Whether a URL targets the GitHub API host — the ONLY host that may
     * receive the Authorization bearer token. Release asset downloads
     * (browser_download_url and the .sha256 sidecar) resolve to CDN hosts
     * (objects.githubusercontent.com) via redirects; sending the token there
     * would leak it to non-API hosts, so those requests go anonymous
     * (release assets on public repos don't need auth anyway).
     */
    private function isApiUrl(string $url): bool
    {
        $apiHost = parse_url($this->apiBase(), PHP_URL_HOST);
        $urlHost = parse_url($url, PHP_URL_HOST);

        return is_string($apiHost) && $apiHost !== ''
            && is_string($urlHost) && $urlHost !== ''
            && strcasecmp($apiHost, $urlHost) === 0;
    }

    /**
     * Whether the prerelease (RC) channel is enabled via environment opt-in.
     * UPDATER_ALLOW_PRERELEASE=1/true/yes/on or UPDATER_CHANNEL != "stable".
     */
    private function prereleaseChannelEnabled(): bool
    {
        $allow = strtolower($this->envValue('UPDATER_ALLOW_PRERELEASE'));
        if (in_array($allow, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        $channel = strtolower($this->envValue('UPDATER_CHANNEL'));
        return $channel !== '' && $channel !== 'stable';
    }

    /**
     * Build GitHub request headers, optionally with Authorization bearer token.
     * @return array<string>
     */
    private function githubHeaders(string $accept = 'application/vnd.github.v3+json', bool $withAuth = true): array
    {
        $headers = [
            'User-Agent: Cimaise-Updater/1.0',
            'Accept: ' . $accept,
        ];

        $token = $this->githubToken();
        if ($withAuth && $token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        return $headers;
    }

    /**
     * Low-level HTTPS GET against the GitHub API with optional bearer token.
     * On 401/403 with a token configured, retries once without the token
     * (an invalid/expired token must not break public-repo updates).
     *
     * @return array{status: int, body: string|false}
     */
    private function httpGet(string $url, string $accept = 'application/vnd.github.v3+json'): array
    {
        // SECURITY: token scoped to the API host only (see isApiUrl).
        $attemptWithAuth = $this->githubToken() !== '' && $this->isApiUrl($url);
        $withAuth = $attemptWithAuth;

        do {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => $this->githubHeaders($accept, $withAuth),
                    // Do not forward the bearer header on API redirects.
                    'follow_location' => $withAuth ? 0 : 1,
                    'timeout' => self::API_TIMEOUT,
                    'ignore_errors' => true
                ],
                'ssl' => [
                    // SECURITY: SSL verification stays ON, always. No insecure fallback.
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ]
            ]);

            $http_response_header = []; // stays so when the connection cannot be opened
            $body = @file_get_contents($url, false, $context);
            $responseHeaders = $http_response_header;

            $status = 0;
            if (!empty($responseHeaders[0]) && preg_match('/HTTP\/\d(?:\.\d)?\s+(\d+)/', $responseHeaders[0], $matches)) {
                $status = (int)$matches[1];
            }

            // A renamed repository answers 301: follow it without the token.
            if ($withAuth && in_array($status, [301, 302, 307, 308, 401, 403], true)) {
                $this->debugLog('WARNING', 'GitHub refused or redirected the authenticated request, retrying without token', [
                    'url' => $url,
                    'status' => $status
                ]);
                $withAuth = false;
                continue;
            }

            return ['status' => $status, 'body' => $body];
        } while (true);
    }

    /**
     * Get latest release from GitHub API.
     *
     * Default (stable channel): /releases/latest — GitHub natively excludes
     * drafts and prereleases. With the RC channel enabled (env opt-in), the
     * full release list is walked and the first non-draft entry (prerelease
     * included) is returned.
     */
    private function getLatestRelease(): ?array
    {
        if ($this->prereleaseChannelEnabled()) {
            $this->debugLog('INFO', 'Prerelease channel enabled - walking the release list', [
                'repo' => $this->repoSlug()
            ]);

            foreach ($this->getAllReleases(15) as $release) {
                if (!empty($release['draft'])) {
                    continue;
                }
                if (!isset($release['tag_name'])) {
                    continue;
                }
                return $release;
            }

            return null;
        }

        $url = $this->apiBase() . "/repos/{$this->repoSlug()}/releases/latest";

        $this->debugLog('INFO', 'GitHub API request - latest release', [
            'url' => $url,
            'repo' => $this->repoSlug()
        ]);

        return $this->makeGitHubRequest($url);
    }

    /**
     * Whether a GitHub GET should be retried: a dropped connection, any 5xx
     * (GitHub's "Unicorn!" 502/503/504), or a 429 soft-throttle. These are all
     * momentary and idempotent-safe to retry. A 4xx (404 missing release,
     * 401/403 auth — already handled in httpGet) is NOT transient and must not
     * be retried. Pure/static so it can be unit-tested without any HTTP.
     */
    public static function isTransientGitHubFailure(int $status, bool $connectionFailed): bool
    {
        return $connectionFailed
            || ($status >= 500 && $status <= 599)
            || $status === 429;
    }

    /**
     * Make HTTP request to GitHub API with detailed logging
     */
    private function makeGitHubRequest(string $url): ?array
    {
        // GitHub occasionally returns a transient 5xx (the "Unicorn!" 502/503/504
        // page) or 429 under soft-throttle, and the connection itself can fail on
        // a flaky network. None of these mean the release is missing — they are
        // momentary. Retry the GET (idempotent) a few times with a short backoff
        // so a brief GitHub hiccup doesn't surface as a hard "update check failed"
        // (or, worse, a misleading "Version not found" downstream).
        // An unreachable GitHub must end in a message on the page, not in PHP's
        // time limit: no retry once the wait is already long. 0 means no limit
        // (an update is being installed) and stays as it is.
        $timeLimit = (int) ini_get('max_execution_time');
        if ($timeLimit > 0) {
            @set_time_limit(max($timeLimit, 90));
        }
        $startedAt = microtime(true);
        $maxAttempts = 3;
        $attempt = 0;
        $response = false;
        $statusCode = 0;

        do {
            $attempt++;

            $this->debugLog('DEBUG', 'Preparing HTTP request', [
                'url' => $url,
                'method' => 'GET',
                'attempt' => $attempt,
                'max_attempts' => $maxAttempts,
            ]);

            // SECURITY: no insecure TLS fallback (see httpGet). A failed certificate
            // check must fail the request — silently disabling verification would
            // let a MITM serve attacker-controlled data.
            $result = $this->httpGet($url);
            $response = $result['body'];
            $statusCode = $result['status'];

            $this->debugLog('DEBUG', 'HTTP response received', [
                'response_length' => $response !== false ? strlen($response) : 0,
                'status_code' => $statusCode,
                'attempt' => $attempt,
            ]);

            $isTransient = self::isTransientGitHubFailure($statusCode, $response === false);

            if ($isTransient && $attempt < $maxAttempts && microtime(true) - $startedAt < self::API_TIMEOUT) {
                $this->debugLog('WARNING', 'Transient GitHub error, retrying after backoff', [
                    'url' => $url,
                    'status_code' => $statusCode,
                    'connection_failed' => ($response === false),
                    'attempt' => $attempt,
                    'next_attempt_in_seconds' => $attempt,
                ]);
                sleep($attempt); // linear backoff: 1s, then 2s
                continue;
            }

            break;
        } while (true);

        if ($response === false) {
            $error = error_get_last();
            $this->debugLog('ERROR', 'HTTP request failed', [
                'url' => $url,
                'error' => $error,
                'attempts' => $attempt,
            ]);

            $this->diagnoseConnectionProblem($url);

            throw new Exception(
                'Cannot connect to GitHub: ' . ($error['message'] ?? 'Unknown error'),
                self::ERR_GITHUB_UNAVAILABLE
            );
        }

        if ($statusCode >= 500 && $statusCode <= 599) {
            $this->debugLog('ERROR', 'GitHub API still unavailable after retries', [
                'status_code' => $statusCode,
                'attempts' => $attempt,
                'response' => $response,
            ]);

            // A transient GitHub-side failure — do NOT phrase it as a missing
            // release. Tell the user it is GitHub being momentarily unavailable
            // and that retrying shortly will likely succeed.
            throw new Exception(
                "GitHub is temporarily unavailable (HTTP {$statusCode}). Please try again in a few minutes.",
                self::ERR_GITHUB_UNAVAILABLE
            );
        }

        if ($statusCode >= 400) {
            $this->debugLog('ERROR', 'GitHub API returned error', [
                'status_code' => $statusCode,
                'response' => $response
            ]);

            $errorData = json_decode($response, true);
            $errorMessage = $errorData['message'] ?? 'Unknown GitHub error';

            $limited = $statusCode === 429 || ($statusCode === 403 && stripos((string) $errorMessage, 'rate limit') !== false);
            throw new Exception("GitHub API error ({$statusCode}): {$errorMessage}", $limited ? 429 : 0);
        }

        $data = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->debugLog('ERROR', 'JSON parsing error', [
                'json_error' => json_last_error_msg()
            ]);
            return null;
        }

        if (!is_array($data) || !isset($data['tag_name'])) {
            $this->debugLog('WARNING', 'GitHub response missing tag_name', [
                'keys' => is_array($data) ? array_keys($data) : 'not_array'
            ]);
            return null;
        }

        $this->debugLog('INFO', 'Release found', [
            'tag_name' => $data['tag_name'],
            'name' => $data['name'] ?? 'N/A',
            'assets_count' => count($data['assets'] ?? [])
        ]);

        return $data;
    }

    /**
     * Diagnose connection problems
     */
    private function diagnoseConnectionProblem(string $url): void
    {
        $this->debugLog('INFO', '=== CONNECTION DIAGNOSIS ===');

        $host = parse_url($url, PHP_URL_HOST);
        $ip = @gethostbyname($host);
        $this->debugLog('DEBUG', 'DNS lookup', [
            'host' => $host,
            'resolved_ip' => $ip,
            'dns_ok' => ($ip !== $host)
        ]);

        $this->debugLog('DEBUG', 'PHP config check', [
            'allow_url_fopen' => ini_get('allow_url_fopen'),
            'default_socket_timeout' => ini_get('default_socket_timeout'),
            'openssl_version' => defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'N/A'
        ]);
    }

    /**
     * Download file using cURL with file_get_contents fallback
     *
     * @param string $url The URL to download
     * @return array{success: bool, content: string|null, error: string|null, method: string}
     */
    private function downloadFile(string $url): array
    {
        // Try cURL first (preferred for reliability)
        if (extension_loaded('curl')) {
            $this->debugLog('DEBUG', 'Attempting download with cURL', ['url' => $url]);

            // SECURITY: token scoped to the API host only (see isApiUrl) —
            // asset downloads redirect to CDN hosts and must stay anonymous.
            $withAuth = $this->githubToken() !== '' && $this->isApiUrl($url);

            do {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 10,
                    CURLOPT_TIMEOUT => 300,
                    CURLOPT_CONNECTTIMEOUT => 30,
                    CURLOPT_USERAGENT => 'Cimaise-Updater/1.0',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_BUFFERSIZE => 1024 * 1024,  // 1MB buffer
                    CURLOPT_HTTPHEADER => $this->githubHeaders('application/octet-stream', $withAuth),
                ]);

                $content = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = curl_error($ch);
                $errno = curl_errno($ch);
                curl_close($ch);

                if ($content !== false && $httpCode >= 200 && $httpCode < 400) {
                    $this->debugLog('INFO', 'cURL download successful', [
                        'http_code' => $httpCode,
                        'size_bytes' => strlen($content)
                    ]);
                    return [
                        'success' => true,
                        'content' => $content,
                        'error' => null,
                        'method' => 'curl'
                    ];
                }

                // Invalid/expired token must not break public downloads:
                // retry once without Authorization on 401/403.
                if ($withAuth && in_array($httpCode, [401, 403], true)) {
                    $this->debugLog('WARNING', 'Download auth failed, retrying without token', [
                        'http_code' => $httpCode
                    ]);
                    $withAuth = false;
                    continue;
                }

                break;
            } while (true);

            // SECURITY: no insecure TLS fallback on download. A certificate
            // failure here would allow a MITM to replace the update archive
            // (full code execution on install), so we never disable verification.

            $this->debugLog('WARNING', 'cURL download failed, trying file_get_contents fallback', [
                'http_code' => $httpCode,
                'error' => $error,
                'errno' => $errno
            ]);
        }

        // Fallback to file_get_contents
        if (!ini_get('allow_url_fopen')) {
            return [
                'success' => false,
                'content' => null,
                'error' => 'Neither cURL nor allow_url_fopen is available for downloads',
                'method' => 'none'
            ];
        }

        $this->debugLog('DEBUG', 'Attempting download with file_get_contents', ['url' => $url]);

        // SECURITY: token scoped to the API host only (see isApiUrl).
        $withAuth = $this->githubToken() !== '' && $this->isApiUrl($url);

        do {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => $this->githubHeaders('application/octet-stream', $withAuth),
                    'timeout' => 300,
                    'follow_location' => true,
                    'ignore_errors' => true
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ]
            ]);

            $http_response_header = []; // stays so when the connection cannot be opened
            $content = @file_get_contents($url, false, $context);
            $responseHeaders = $http_response_header;

            $statusCode = 0;
            if (!empty($responseHeaders[0]) && preg_match('/HTTP\/\d(?:\.\d)?\s+(\d+)/', $responseHeaders[0], $matches)) {
                $statusCode = (int)$matches[1];
            }

            if ($withAuth && in_array($statusCode, [401, 403], true)) {
                $this->debugLog('WARNING', 'Download auth failed (file_get_contents), retrying without token', [
                    'status' => $statusCode
                ]);
                $withAuth = false;
                continue;
            }

            break;
        } while (true);

        // SECURITY: no insecure TLS fallback (see httpGet). A failed
        // certificate check fails the download rather than trusting a MITM.

        if ($content === false || $statusCode >= 400) {
            $error = error_get_last();
            return [
                'success' => false,
                'content' => null,
                'error' => $statusCode >= 400
                    ? "Download failed with HTTP status {$statusCode}"
                    : ($error['message'] ?? 'Unknown download error'),
                'method' => 'file_get_contents'
            ];
        }

        $this->debugLog('INFO', 'file_get_contents download successful', [
            'size_bytes' => strlen($content)
        ]);

        return [
            'success' => true,
            'content' => $content,
            'error' => null,
            'method' => 'file_get_contents'
        ];
    }

    /**
     * Get all releases for display
     * @return array<array>
     */
    public function getAllReleases(int $limit = 10): array
    {
        $url = $this->apiBase() . "/repos/{$this->repoSlug()}/releases?per_page={$limit}";

        $this->debugLog('INFO', 'Fetching all releases', ['url' => $url, 'limit' => $limit]);

        // SECURITY: no insecure TLS fallback (see httpGet).
        $result = $this->httpGet($url);

        if ($result['body'] === false || $result['status'] >= 400) {
            $this->debugLog('ERROR', 'Cannot fetch releases', [
                'status' => $result['status'],
                'error' => error_get_last()
            ]);
            return [];
        }

        $releases = json_decode($result['body'], true);
        if (!is_array($releases)) {
            $releases = [];
        }

        // Stable channel: prereleases are invisible (update check AND changelog).
        // The env-gated RC channel re-enables them (Pinakes parity).
        if (!$this->prereleaseChannelEnabled()) {
            $releases = array_values(array_filter(
                $releases,
                fn ($r) => is_array($r) && empty($r['prerelease'])
            ));
        }

        $this->debugLog('INFO', 'Releases fetched', [
            'count' => count($releases),
            'versions' => array_map(fn ($r) => $r['tag_name'] ?? 'unknown', $releases)
        ]);

        return $releases;
    }

    /**
     * Download and extract update package
     * @return array{success: bool, path: string|null, error: string|null}
     */
    public function downloadUpdate(string $version): array
    {
        $this->debugLog('INFO', '=== STARTING UPDATE DOWNLOAD ===', ['target_version' => $version]);

        try {
            $this->debugLog('DEBUG', 'Fetching release info for version', ['version' => $version]);
            $release = $this->getReleaseByVersion($version);

            if ($release === null) {
                $this->debugLog('ERROR', 'Release not found', ['version' => $version]);
                throw new Exception('Version not found');
            }

            $this->debugLog('INFO', 'Release found', [
                'tag' => $release['tag_name'],
                'name' => $release['name'] ?? 'N/A',
                'assets' => array_map(fn ($a) => $a['name'], $release['assets'] ?? [])
            ]);

            // The packaged asset (cimaise-vX.Y.Z.zip, built and verified by the
            // release workflow) is REQUIRED. The GitHub zipball is just the git
            // tree: it contains neither vendor/ (production composer deps) nor
            // the built frontend assets — installing it would brick the app.
            // Therefore there is deliberately NO zipball fallback.
            $packageAsset = $this->findPackageAsset($release);

            if ($packageAsset === null) {
                $this->debugLog('ERROR', 'Release has no installable package asset', [
                    'release' => $release['tag_name'],
                    'assets' => array_map(fn ($a) => $a['name'], $release['assets'] ?? [])
                ]);
                throw new \RuntimeException(sprintf(
                    'Release %s has no installable package asset (cimaise-*.zip) — the release workflow may have failed. Update aborted.',
                    $release['tag_name']
                ));
            }

            $downloadUrl = $packageAsset['browser_download_url'];
            $expectedDigest = $packageAsset['digest'] ?? null; // e.g. "sha256:abc..."

            $this->debugLog('INFO', 'Package asset selected', [
                'name' => $packageAsset['name'],
                'url' => $downloadUrl,
                'digest' => $expectedDigest
            ]);

            // Create temp directory
            if (!is_dir($this->tempPath) && (!mkdir($this->tempPath, 0755, true) && !is_dir($this->tempPath))) {
                throw new Exception('Cannot create temporary directory');
            }

            $zipPath = $this->tempPath . '/update.zip';

            // Download the file using cURL with file_get_contents fallback
            $this->debugLog('INFO', 'Starting file download...', ['url' => $downloadUrl]);

            $startTime = microtime(true);
            $downloadResult = $this->downloadFile($downloadUrl);
            $downloadTime = round(microtime(true) - $startTime, 2);

            if (!$downloadResult['success']) {
                throw new Exception('Download failed: ' . $downloadResult['error']);
            }

            $fileContent = $downloadResult['content'];
            $fileSize = strlen((string) $fileContent);
            $this->debugLog('INFO', 'Download completed', [
                'size_bytes' => $fileSize,
                'size_mb' => round($fileSize / 1024 / 1024, 2),
                'time_seconds' => $downloadTime,
                'method' => $downloadResult['method']
            ]);

            if ($fileSize < 1000) {
                throw new Exception('Update file invalid (too small)');
            }

            // SECURITY: integrity verification is MANDATORY. The downloaded bytes
            // must match a published sha256 before we ever extract/install — this
            // is the supply-chain guard that TLS alone does not provide (e.g. a
            // tampered release artifact). Sources, in order of preference:
            //   1) the GitHub asset "digest" field ("sha256:<hex>")
            //   2) the companion "<asset>.sha256" sidecar asset
            // If NEITHER is available the update is refused.
            $expectedHash = null;

            if (is_string($expectedDigest) && str_starts_with($expectedDigest, 'sha256:')) {
                $expectedHash = strtolower(substr($expectedDigest, strlen('sha256:')));
                $this->debugLog('INFO', 'Using GitHub asset digest for integrity check');
            } else {
                $this->debugLog('WARNING', 'No digest field on asset, trying .sha256 sidecar', [
                    'version' => $version
                ]);
                $expectedHash = $this->fetchSidecarChecksum($release, $packageAsset['name']);
            }

            if ($expectedHash === null) {
                $this->debugLog('ERROR', 'No integrity source available for update asset', [
                    'version' => $version,
                    'asset' => $packageAsset['name']
                ]);
                throw new \RuntimeException(
                    'Update integrity check impossible: the release publishes neither a digest nor a .sha256 sidecar. Refusing to install an unverified package.'
                );
            }

            $actualHash = hash('sha256', (string) $fileContent);
            if (!hash_equals($expectedHash, $actualHash)) {
                $this->debugLog('ERROR', 'Update archive digest mismatch', [
                    'expected' => $expectedHash,
                    'actual' => $actualHash
                ]);
                throw new Exception('Update integrity check failed: archive digest mismatch');
            }
            $this->debugLog('INFO', 'Update archive digest verified (sha256)', []);

            // SECURITY: the digest above comes from the SAME GitHub release as
            // the archive, so whoever can replace the asset can replace the
            // digest/sidecar too. The publisher signature is the real trust
            // anchor: it is made with the project's offline key over
            // (version, sha256) and checked against the public key shipped with
            // THIS install, before anything is written or extracted.
            $this->assertPackageSignature(
                $version,
                $actualHash,
                $this->fetchPackageSignature($release, (string) $packageAsset['name'])
            );

            // Save file
            $bytesWritten = file_put_contents($zipPath, $fileContent);
            if ($bytesWritten === false) {
                throw new Exception('Cannot save update file');
            }

            // Verify it's a valid zip and extract with retry mechanism
            $extractPath = $this->tempPath . '/extracted';
            $maxRetries = 3;
            $extractionSuccess = false;
            $lastError = 'Unknown error';

            $zipErrors = [
                ZipArchive::ER_EXISTS => 'File already exists',
                ZipArchive::ER_INCONS => 'Zip archive inconsistent',
                ZipArchive::ER_INVAL => 'Invalid argument',
                ZipArchive::ER_MEMORY => 'Malloc failure',
                ZipArchive::ER_NOENT => 'No such file',
                ZipArchive::ER_NOZIP => 'Not a zip archive',
                ZipArchive::ER_OPEN => 'Can\'t open file',
                ZipArchive::ER_READ => 'Read error',
                ZipArchive::ER_SEEK => 'Seek error',
            ];

            for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
                $this->debugLog('DEBUG', 'ZIP extraction attempt', [
                    'attempt' => $attempt,
                    'max_retries' => $maxRetries,
                    'memory_limit' => ini_get('memory_limit')
                ]);

                $zip = new ZipArchive();
                $zipOpenResult = $zip->open($zipPath);

                if ($zipOpenResult !== true) {
                    $lastError = 'Invalid update file: ' . ($zipErrors[$zipOpenResult] ?? 'Unknown error');
                    $this->debugLog('WARNING', 'ZIP open failed', [
                        'attempt' => $attempt,
                        'error' => $lastError
                    ]);
                } else {
                    $this->debugLog('INFO', 'ZIP valid', [
                        'num_files' => $zip->numFiles,
                        'status' => $zip->status
                    ]);

                    // Ensure extract directory exists
                    if (!is_dir($extractPath)) {
                        mkdir($extractPath, 0755, true);
                    }

                    if ($zip->extractTo($extractPath)) {
                        $zip->close();
                        $extractionSuccess = true;
                        $this->debugLog('INFO', 'ZIP extraction successful', ['attempt' => $attempt]);
                        break;
                    }

                    $lastError = 'Package extraction failed';
                    $zip->close();
                    $this->debugLog('WARNING', 'ZIP extraction failed', [
                        'attempt' => $attempt,
                        'error' => $lastError
                    ]);
                }

                // If not last attempt, increase memory and retry
                if ($attempt < $maxRetries) {
                    $currentLimit = ini_get('memory_limit');
                    if ($currentLimit !== '-1') {
                        $currentBytes = $this->parseMemoryLimit($currentLimit);
                        $newLimit = (int)($currentBytes / 1024 / 1024) * 2;
                        @ini_set('memory_limit', $newLimit . 'M');
                        $this->debugLog('DEBUG', 'Increased memory limit', [
                            'from' => $currentLimit,
                            'to' => $newLimit . 'M'
                        ]);
                    }
                    // Small delay before retry
                    sleep(2);
                }
            }

            if (!$extractionSuccess) {
                throw new Exception($lastError);
            }

            // Find the actual content directory (GitHub adds a prefix)
            $dirs = glob($extractPath . '/*', GLOB_ONLYDIR);
            $contentPath = count($dirs) === 1 ? $dirs[0] : $extractPath;

            // Verify package structure
            $requiredFiles = ['version.json', 'app', 'public'];
            $missingFiles = [];

            foreach ($requiredFiles as $required) {
                if (!file_exists($contentPath . '/' . $required)) {
                    $missingFiles[] = $required;
                }
            }

            if ($missingFiles !== []) {
                $this->debugLog('ERROR', 'Incomplete package - missing required files', ['missing' => $missingFiles]);
                throw new Exception('Invalid update package: missing ' . implode(', ', $missingFiles));
            }

            // Defense in depth: the package's own version.json must match the
            // requested version. The release workflow already gates tag ==
            // version.json at build time, but a wrong asset uploaded under a
            // tag would otherwise install silently while logging/migrations
            // stay keyed to $version.
            $this->assertPackageVersion($contentPath, $version);

            return [
                'success' => true,
                'path' => $contentPath,
                'error' => null
            ];

        } catch (Exception $e) {
            $this->debugLog('ERROR', 'Download/extraction error', [
                'message' => $e->getMessage()
            ]);
            return [
                'success' => false,
                'path' => null,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Get release by version tag
     */
    private function getReleaseByVersion(string $version): ?array
    {
        $tag = str_starts_with($version, 'v') ? $version : 'v' . $version;
        $url = $this->apiBase() . "/repos/{$this->repoSlug()}/releases/tags/{$tag}";

        try {
            return $this->makeGitHubRequest($url);
        } catch (Exception $e) {
            $this->debugLog('ERROR', 'Error fetching release by version', [
                'version' => $version,
                'error' => $e->getMessage(),
                'code' => $e->getCode(),
            ]);

            // A transient GitHub outage (5xx/429/connection drop) must NOT be
            // collapsed into null here — that would surface downstream as the
            // misleading "Version not found". Re-throw so the caller reports the
            // real cause ("GitHub temporarily unavailable, retry shortly").
            // A genuine 404 (tag really absent) still falls through to null.
            if ($e->getCode() === self::ERR_GITHUB_UNAVAILABLE) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Reject an extracted package whose own version.json does not declare the
     * requested version. Migrations and update_logs are keyed to the requested
     * version, so installing a mismatched tree would silently desync them.
     *
     * @throws Exception on unreadable/invalid version.json or version mismatch
     */
    private function assertPackageVersion(string $contentPath, string $expectedVersion): void
    {
        $raw = @file_get_contents($contentPath . '/version.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $found = is_array($data) && isset($data['version']) && is_string($data['version'])
            ? $data['version']
            : null;

        if ($found === null) {
            $this->debugLog('ERROR', 'Package version.json unreadable or missing version field', [
                'expected' => $expectedVersion,
            ]);
            throw new Exception('Invalid update package: version.json is unreadable or has no version field');
        }

        // Normalize a leading 'v' (tags are vX.Y.Z, version.json is X.Y.Z) —
        // same convention as checkForUpdates()'s ltrim on tag_name.
        if (ltrim($found, 'v') !== ltrim($expectedVersion, 'v')) {
            $this->debugLog('ERROR', 'Package version mismatch', [
                'expected' => $expectedVersion,
                'found' => $found,
            ]);
            throw new Exception(sprintf(
                'Update package version mismatch: requested %s but the package declares %s — refusing to install',
                $expectedVersion,
                $found
            ));
        }
    }

    /**
     * Find the installable package asset (cimaise-*.zip) in a release payload.
     * Excludes the ".zip.sha256" sidecar by matching on the ".zip" suffix.
     *
     * @param array<string, mixed>|null $release Release payload from the GitHub API
     * @return array<string, mixed>|null The matching asset entry, or null when absent
     */
    private function findPackageAsset(?array $release): ?array
    {
        if ($release === null) {
            return null;
        }

        foreach ($release['assets'] ?? [] as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            if (!isset($asset['name'], $asset['browser_download_url'])) {
                continue;
            }
            if (preg_match('/cimaise.*\.zip$/i', (string)$asset['name'])) {
                return $asset;
            }
        }

        return null;
    }

    /**
     * Fetch and parse the "<asset>.sha256" sidecar asset of a release.
     * The sidecar uses the shasum format: "<hex>  <filename>".
     *
     * @param array<string, mixed> $release Release payload from the GitHub API
     * @return string|null Lowercase sha256 hex, or null when unavailable/invalid
     */
    private function fetchSidecarChecksum(array $release, string $assetName): ?string
    {
        $sidecarName = $assetName . '.sha256';

        foreach ($release['assets'] ?? [] as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            if (($asset['name'] ?? '') !== $sidecarName) {
                continue;
            }
            $url = $asset['browser_download_url'] ?? '';
            if ($url === '') {
                return null;
            }

            $result = $this->downloadFile($url);
            if (!$result['success'] || !is_string($result['content'])) {
                $this->debugLog('WARNING', 'Cannot download .sha256 sidecar', [
                    'sidecar' => $sidecarName,
                    'error' => $result['error']
                ]);
                return null;
            }

            // First 64-char hex token in the file is the checksum
            if (preg_match('/\b([a-f0-9]{64})\b/i', $result['content'], $matches)) {
                $this->debugLog('INFO', 'Sidecar checksum parsed', ['sidecar' => $sidecarName]);
                return strtolower($matches[1]);
            }

            $this->debugLog('WARNING', 'Sidecar has no parseable sha256 token', [
                'sidecar' => $sidecarName
            ]);
            return null;
        }

        $this->debugLog('WARNING', 'No .sha256 sidecar asset on release', ['sidecar' => $sidecarName]);
        return null;
    }

    /**
     * Whether installing $targetVersion requires a valid publisher signature.
     * See PACKAGE_SIGNATURE_REQUIRED_FROM for the staged-rollout rules.
     */
    private function packageSignatureRequired(string $targetVersion): bool
    {
        // Compare the numeric core only: version_compare() orders unknown
        // pre-release labels (e.g. "-test.1") BELOW "-dev", which would let a
        // 1.4.30-test.1 target skip the signature. Unparseable => required.
        $signedEra = static function (string $v): bool {
            // Full validation (same grammar as PluginSignature::normalizeVersion):
            // anything else, e.g. "1.4.29junk", is treated as signed-era.
            if (preg_match('/^v?(\d+)\.(\d+)\.(\d+)(?:-[0-9A-Za-z.-]+)?\z/', trim($v), $m) !== 1) {
                return true;
            }
            return version_compare($m[1] . '.' . $m[2] . '.' . $m[3], self::PACKAGE_SIGNATURE_REQUIRED_FROM, '>=');
        };

        return $signedEra($targetVersion) || $signedEra($this->getCurrentVersion());
    }

    /**
     * Download the "<asset>.sig" publisher signature of a release package.
     *
     * Returns null ONLY when the release has no such asset (pre-signature
     * releases); whether that is acceptable is decided by
     * assertPackageSignature(). An asset that exists but cannot be fetched, or
     * is implausibly large, throws — a signature we cannot read is never
     * treated as "not signed".
     *
     * @param array<string, mixed> $release Release payload from the GitHub API
     * @throws \RuntimeException
     */
    private function fetchPackageSignature(array $release, string $packageName): ?string
    {
        $sigName = $packageName . '.sig';

        foreach ($release['assets'] ?? [] as $asset) {
            if (!is_array($asset) || ($asset['name'] ?? '') !== $sigName) {
                continue;
            }
            $url = $asset['browser_download_url'] ?? '';
            if (!is_string($url) || $url === '') {
                throw new \RuntimeException('Package signature asset has no download URL. Update aborted.');
            }

            $result = $this->downloadFile($url);
            if (!$result['success'] || !is_string($result['content'])) {
                throw new \RuntimeException('Cannot download the package signature (' . $sigName . '): '
                    . ($result['error'] ?? 'unknown error') . '. Update aborted.');
            }
            if (strlen($result['content']) > self::MAX_SIGNATURE_BYTES) {
                throw new \RuntimeException('Package signature asset is not a signature (too large). Update aborted.');
            }

            return trim($result['content']);
        }

        return null;
    }

    /**
     * Enforce the publisher-signature policy for a downloaded package whose
     * sha256 is $sha256. Throws (update aborted, nothing extracted) unless:
     *  - a signature is present and verifies against the shipped public key
     *    for exactly (version, sha256) in the "package" domain; or
     *  - the target is a pre-signature release on a pre-signature install
     *    (legacy, digest-only — see PACKAGE_SIGNATURE_REQUIRED_FROM) and no
     *    signature was published for it.
     * A signature that IS published is always checked when a public key is
     * available, even for a legacy target: an invalid one is never ignored.
     *
     * @throws \RuntimeException
     */
    private function assertPackageSignature(string $version, string $sha256, ?string $signature): void
    {
        $required = $this->packageSignatureRequired($version);
        $keyAvailable = \App\Support\PluginSignature::isEnabled();

        if ($signature === null || $signature === '') {
            if ($required) {
                $this->debugLog('ERROR', 'Release package has no publisher signature — refusing to install', [
                    'version' => $version,
                    'required_from' => self::PACKAGE_SIGNATURE_REQUIRED_FROM,
                ]);
                throw new \RuntimeException(sprintf(
                    'Update refused: release %s has no publisher signature (.sig). Packages from %s on must be signed by the project key.',
                    $version,
                    self::PACKAGE_SIGNATURE_REQUIRED_FROM
                ));
            }
            $this->debugLog('WARNING', 'Pre-signature release: installing on the release digest only (legacy path)', [
                'version' => $version,
                'required_from' => self::PACKAGE_SIGNATURE_REQUIRED_FROM,
            ]);
            return;
        }

        if (!$keyAvailable) {
            if ($required) {
                throw new \RuntimeException(
                    'Update refused: no publisher public key is configured (resources/keys/plugin-signing.pub), so the package signature cannot be verified.'
                );
            }
            $this->debugLog('WARNING', 'Package signature present but no public key configured; legacy target, digest only', [
                'version' => $version,
            ]);
            return;
        }

        if (!\App\Support\PluginSignature::verifyPackage($version, $sha256, $signature)) {
            $this->debugLog('ERROR', 'Release package signature verification FAILED — refusing to install', [
                'version' => $version,
                'sha256' => $sha256,
            ]);
            throw new \RuntimeException('Update integrity check failed: invalid publisher signature on the release package.');
        }

        $this->debugLog('INFO', 'Release package publisher signature verified (Ed25519)', [
            'version' => $version,
        ]);
    }

    /**
     * Create backup before update
     * @return array{success: bool, path: string|null, error: string|null}
     */
    public function createBackup(): array
    {
        $logId = null;
        $backupDir = null;

        $this->debugLog('INFO', '=== STARTING BACKUP ===');

        try {
            $timestamp = date('Y-m-d_His');
            $backupDir = $this->backupPath . '/update_' . $timestamp;

            // A dump holds every password hash and secret in the database:
            // owner-only, never readable by other local users. .htaccess is
            // not the only thing standing between it and the web.
            if (!is_dir($this->backupPath) && !mkdir($this->backupPath, 0700, true) && !is_dir($this->backupPath)) {
                throw new Exception('Cannot create backup directory');
            }
            @chmod($this->backupPath, 0700);
            if (!@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
                throw new Exception('Cannot create backup directory');
            }
            @chmod($backupDir, 0700);

            // Log the backup start
            $logId = $this->logUpdateStart($this->getCurrentVersion(), 'backup', $backupDir);

            // Backup database. The file is created 0600 before anything is
            // written, so the dump is never world-readable even for a moment
            // (fopen 'w' keeps the mode of an existing file).
            $this->debugLog('INFO', 'Starting database backup');
            $dumpFile = $backupDir . '/database.sql';
            if (@touch($dumpFile)) {
                @chmod($dumpFile, 0600);
            }
            $dbBackupResult = $this->backupDatabase($dumpFile);

            if (!$dbBackupResult['success']) {
                throw new Exception($dbBackupResult['error']);
            }
            @chmod($dumpFile, 0600);

            // Mark backup as complete
            $this->logUpdateComplete($logId, true);

            // Keep only the most recent dumps: they used to pile up forever.
            $this->pruneBackups(self::BACKUPS_TO_KEEP, $backupDir);

            $this->debugLog('INFO', 'Backup completed successfully', [
                'path' => $backupDir
            ]);

            return [
                'success' => true,
                'path' => $backupDir,
                'error' => null
            ];

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Backup error', [
                'message' => $e->getMessage()
            ]);

            if ($logId !== null) {
                $this->logUpdateComplete($logId, false, $e->getMessage());
            }

            // A failed attempt must not linger as an update_* directory: it
            // would look like a backup and take a retention slot.
            if ($backupDir !== null && is_dir($backupDir)) {
                $this->deleteBackup(basename($backupDir));
            }

            return [
                'success' => false,
                'path' => null,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Get list of available backups
     * @return array<array{name: string, path: string, size: int, date: string}>
     */
    public function getBackupList(): array
    {
        $backups = [];

        if (!is_dir($this->backupPath)) {
            return $backups;
        }

        $dirs = glob($this->backupPath . '/update_*', GLOB_ONLYDIR);

        foreach ($dirs as $dir) {
            $name = basename($dir);
            $dbFile = $dir . '/database.sql';
            $size = file_exists($dbFile) ? filesize($dbFile) : 0;

            $dateStr = str_replace('update_', '', $name);
            $dateStr = str_replace('_', ' ', $dateStr);

            $backups[] = [
                'name' => $name,
                'path' => $dir,
                'size' => $size,
                'date' => $dateStr,
                'created_at' => filemtime($dir)
            ];
        }

        usort($backups, fn ($a, $b) => $b['created_at'] - $a['created_at']);

        return $backups;
    }

    /**
     * Delete a backup
     * @return array{success: bool, error: string|null}
     */
    /**
     * Backup directory names are created as update_<Y-m-d_His>. Accept only a
     * single plain path segment (no dots, no separators) so a name can never
     * resolve to the backups directory itself or escape it.
     */
    public static function isValidBackupName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}\z/', $name) === 1;
    }

    /** @return array{success: bool, error: string|null} */
    public function deleteBackup(string $backupName): array
    {
        // Only names the updater creates (no dots, no separators): '.' would
        // otherwise resolve to the backups directory itself.
        if (!self::isValidBackupName($backupName)) {
            return ['success' => false, 'error' => 'Invalid backup name'];
        }

        $backupPath = $this->backupPath . '/' . $backupName;

        if (!is_dir($backupPath)) {
            return ['success' => false, 'error' => 'Backup not found'];
        }

        $realBackupPath = realpath($backupPath);
        $realBackupDir = realpath($this->backupPath);

        if ($realBackupPath === false || $realBackupDir === false ||
            !str_starts_with($realBackupPath, $realBackupDir . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'error' => 'Invalid backup path'];
        }

        try {
            $this->deleteDirectory($backupPath);
            return ['success' => true, 'error' => null];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Delete all but the $keep most recent update_* backups. $protect (the
     * backup just written, used for a rollback of the running update) is
     * never removed, whatever its mtime says.
     *
     * @return int number of backups deleted
     */
    public function pruneBackups(int $keep, ?string $protect = null): int
    {
        $keep = max(1, $keep);
        $protectReal = $protect !== null ? realpath($protect) : false;
        $isProtected = static fn (array $b): bool => $protectReal !== false && realpath($b['path']) === $protectReal;
        // Only completed backups (with a dump) count and are rotated; an
        // incomplete directory must never push a good restore point out.
        $backups = array_values(array_filter(
            $this->getBackupList(),
            static fn (array $b): bool => $isProtected($b) || is_file($b['path'] . '/database.sql')
        ));

        // $keep is the total left on disk, the protected backup included.
        $slots = $keep;
        foreach ($backups as $backup) {
            if ($isProtected($backup)) {
                $slots--;
                break;
            }
        }

        $deleted = 0;
        foreach ($backups as $backup) {
            if ($isProtected($backup)) {
                continue;
            }
            if ($slots > 0) {
                $slots--;
                continue;
            }
            if ($this->deleteBackup($backup['name'])['success']) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Get backup file path for download
     * @return array{success: bool, path: string|null, filename: string|null, error: string|null}
     */
    public function getBackupDownloadPath(string $backupName): array
    {
        // Only names the updater creates (no dots, no separators): '.' would
        // otherwise resolve to the backups directory itself.
        if (!self::isValidBackupName($backupName)) {
            return ['success' => false, 'path' => null, 'filename' => null, 'error' => 'Invalid backup name'];
        }

        $backupPath = $this->backupPath . '/' . $backupName;
        $dbFile = $backupPath . '/database.sql';

        if (!file_exists($dbFile)) {
            return ['success' => false, 'path' => null, 'filename' => null, 'error' => 'Backup file not found'];
        }

        $realDbFile = realpath($dbFile);
        $realBackupDir = realpath($this->backupPath);

        if ($realDbFile === false || $realBackupDir === false ||
            !str_starts_with($realDbFile, $realBackupDir . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'path' => null, 'filename' => null, 'error' => 'Invalid backup path'];
        }

        return [
            'success' => true,
            'path' => $realDbFile,
            'filename' => $backupName . '.sql',
            'error' => null
        ];
    }

    /**
     * Backup database to file - supports both SQLite and MySQL
     * @return array{success: bool, error: string|null}
     */
    private function backupDatabase(string $filepath): array
    {
        try {
            $this->debugLog('INFO', 'Starting database backup', [
                'filepath' => $filepath,
                'type' => $this->db->isSqlite() ? 'sqlite' : 'mysql'
            ]);

            if ($this->db->isSqlite()) {
                return $this->backupSqliteDatabase($filepath);
            }
            return $this->backupMysqlDatabase($filepath);

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Database backup error', ['error' => $e->getMessage()]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Backup SQLite database
     */
    /**
     * Write to a dump and fail loudly: fwrite() reports a full disk or quota
     * with false or a short count, not an exception, and a truncated dump must
     * never be recorded as a good restore point.
     *
     * @param resource $handle
     */
    private function dumpWrite($handle, string $data): void
    {
        $written = fwrite($handle, $data);
        if ($written === false || $written !== strlen($data)) {
            throw new Exception('Database backup write failed (disk full or quota exceeded?)');
        }
    }

    /**
     * @param resource $handle
     * @param-out null $handle
     */
    private function dumpClose(&$handle): void
    {
        $ok = fflush($handle) && fclose($handle);
        $handle = null;
        if (!$ok) {
            throw new Exception('Database backup could not be flushed to disk');
        }
    }

    private function backupSqliteDatabase(string $filepath): array
    {
        $handle = @fopen($filepath, 'w'); // failure is reported by the exception below
        if ($handle === false) {
            throw new Exception('Cannot open backup file for writing');
        }

        try {
            $pdo = $this->db->pdo();

            $this->dumpWrite($handle, "-- Cimaise SQLite Database Backup\n");
            $this->dumpWrite($handle, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
            $this->dumpWrite($handle, "-- Version: " . $this->getCurrentVersion() . "\n\n");

            // Restoring is all or nothing, and in any table order.
            $this->dumpWrite($handle, "PRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n\n");

            $objects = $pdo->query("SELECT type, name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
            $byType = ['table' => [], 'index' => [], 'view' => [], 'trigger' => []];
            foreach ($objects as $object) {
                $byType[$object['type']][(string) $object['name']] = (string) $object['sql'];
            }

            // A virtual table (full-text search) creates its own storage tables.
            $isVirtual = static fn (string $sql): bool => preg_match('/^\s*CREATE\s+VIRTUAL\s+TABLE\b/i', $sql) === 1;
            $tables = $byType['table'];
            foreach (array_keys(array_filter($byType['table'], $isVirtual)) as $virtual) {
                foreach (['data', 'idx', 'content', 'docsize', 'config', 'segments', 'segdir', 'stat'] as $suffix) {
                    unset($tables[$virtual . '_' . $suffix]);
                }
            }

            $rebuild = '';
            foreach ($tables as $table => $createStmt) {
                $table = str_replace('`', '``', (string) $table);
                $this->dumpWrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
                $this->dumpWrite($handle, $createStmt . ";\n\n");

                if ($isVirtual($createStmt) && preg_match('/\bcontent\s*=\s*[\'"]?\w/i', $createStmt) === 1) {
                    // The text lives in another table: index it again from there.
                    $rebuild .= "INSERT INTO `{$table}`(`{$table}`) VALUES('rebuild');\n";
                    continue;
                }

                // Let SQLite serialize its own storage types, including binary
                // values. quote() keeps text readable; only text holding a NUL
                // byte (which quote() would truncate) is written as hex.
                $columns = $pdo->query("PRAGMA table_info(`{$table}`)")->fetchAll(PDO::FETCH_COLUMN, 1);
                $quotedColumns = array_map(static fn ($column) => '"' . str_replace('"', '""', (string) $column) . '"', $columns);
                $expressions = array_map(static fn ($column) =>
                    "CASE WHEN typeof({$column}) = 'text' AND instr(CAST({$column} AS BLOB), X'00') > 0"
                    . " THEN 'CAST(X''' || hex({$column}) || ''' AS TEXT)' ELSE quote({$column}) END",
                    $quotedColumns);
                $rows = $pdo->query('SELECT ' . implode(', ', $expressions) . " FROM `{$table}`");
                while ($values = $rows->fetch(PDO::FETCH_NUM)) {
                    $this->dumpWrite($handle, "INSERT INTO `{$table}` (" . implode(', ', $quotedColumns) . ") VALUES (" . implode(', ', $values) . ");\n");
                }
                $this->dumpWrite($handle, "\n");
            }

            if ($pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'sqlite_sequence'")->fetchColumn() !== false) {
                $this->dumpWrite($handle, "DELETE FROM sqlite_sequence;\n");
                $rows = $pdo->query('SELECT quote(name), quote(seq) FROM sqlite_sequence');
                while ($values = $rows->fetch(PDO::FETCH_NUM)) {
                    $this->dumpWrite($handle, "INSERT INTO sqlite_sequence (name, seq) VALUES ({$values[0]}, {$values[1]});\n");
                }
            }

            // Indexes and triggers last: rows are neither indexed one by one
            // nor changed by a trigger while they are loaded.
            foreach ($byType['index'] as $sql) {
                $this->dumpWrite($handle, $sql . ";\n");
            }
            $this->dumpWrite($handle, $rebuild);
            foreach ($byType['view'] as $view => $sql) {
                $this->dumpWrite($handle, 'DROP VIEW IF EXISTS `' . str_replace('`', '``', (string) $view) . "`;\n{$sql};\n");
            }
            foreach ($byType['trigger'] as $sql) {
                $this->dumpWrite($handle, $sql . ";\n");
            }
            $this->dumpWrite($handle, "\nCOMMIT;\n");

            $this->dumpClose($handle);

            $this->debugLog('INFO', 'SQLite backup completed', [
                'filepath' => $filepath,
                'tables' => count($tables)
            ]);

            return ['success' => true, 'error' => null];

        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (file_exists($filepath)) {
                $this->safeUnlink($filepath);
            }
            throw $e;
        }
    }

    /**
     * Backup MySQL database
     */
    private function backupMysqlDatabase(string $filepath): array
    {
        $handle = @fopen($filepath, 'w'); // failure is reported by the exception below
        if ($handle === false) {
            throw new Exception('Cannot open backup file for writing');
        }

        try {
            $pdo = $this->db->pdo();

            $this->dumpWrite($handle, "-- Cimaise MySQL Database Backup\n");
            $this->dumpWrite($handle, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
            $this->dumpWrite($handle, "-- Version: " . $this->getCurrentVersion() . "\n\n");
            $this->dumpWrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");

            // Get all tables
            $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

            foreach ($tables as $table) {
                // Validate table name (alphanumeric and underscore only)
                if (!preg_match('/^[a-zA-Z_]\w*$/', (string) $table)) {
                    $this->debugLog('WARNING', 'Skipping table with invalid name', ['table' => $table]);
                    continue;
                }

                // Get CREATE TABLE statement (table name validated above)
                $createStmt = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch();
                $this->dumpWrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
                $this->dumpWrite($handle, $createStmt['Create Table'] . ";\n\n");

                // Get data (table name validated above)
                $stmt = $pdo->query("SELECT * FROM `{$table}`");
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $values = array_map(function ($val) use ($pdo) {
                        if ($val === null) {
                            return 'NULL';
                        }
                        return $pdo->quote((string)$val);
                    }, $row);

                    $this->dumpWrite($handle, "INSERT INTO `{$table}` VALUES (" . implode(', ', $values) . ");\n");
                }
                $this->dumpWrite($handle, "\n");
            }

            $this->dumpWrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
            $this->dumpClose($handle);

            $this->debugLog('INFO', 'MySQL backup completed', [
                'filepath' => $filepath,
                'tables' => count($tables)
            ]);

            return ['success' => true, 'error' => null];

        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (file_exists($filepath)) {
                $this->safeUnlink($filepath);
            }
            throw $e;
        }
    }

    /**
     * Install update from extracted path
     *
     * @param string|null $dbBackupPath Path of the pre-update DB backup
     *                    (from createBackup()), recorded in update_logs.
     * @return array{success: bool, error: string|null}
     */
    public function installUpdate(string $sourcePath, string $targetVersion, ?string $dbBackupPath = null): array
    {
        if ($this->dockerDeployment) {
            return ['success' => false, 'error' => DockerEnvironment::UPDATE_MESSAGE];
        }
        $appBackupPath = null;
        $logId = null;

        $this->debugLog('INFO', '=== STARTING UPDATE INSTALLATION ===', [
            'source' => $sourcePath,
            'target_version' => $targetVersion
        ]);

        try {
            $currentVersion = $this->getCurrentVersion();

            // Verify source exists
            if (!is_dir($sourcePath)) {
                throw new Exception('Source directory not found');
            }

            // Verify it's a valid package
            $requiredPaths = ['version.json', 'app', 'public', 'database/migrations'];
            foreach ($requiredPaths as $required) {
                if (!file_exists($sourcePath . '/' . $required)) {
                    throw new Exception(sprintf('Invalid update package: missing %s', $required));
                }
            }

            $schema = new MigrationSchema($this->db);
            $schema->assertAvailable($targetVersion, $sourcePath . '/database/migrations');

            // Log update start (with the real DB backup path when available)
            $logId = $this->logUpdateStart($currentVersion, $targetVersion, $dbBackupPath);

            // Backup current app files
            $this->debugLog('INFO', 'Backing up application files for rollback');
            $appBackupPath = $this->backupAppFiles($sourcePath);

            // Copy files
            $this->debugLog('INFO', 'Copying update files');
            $this->copyDirectory($sourcePath, $this->rootPath);

            // Merge new default translation keys into the preserved translation
            // files. storage/translations is in $preservePaths (so admin edits
            // survive updates), but that also meant keys ADDED in newer versions
            // never reached existing installs — leaving raw "admin.x.y" labels in
            // the UI. Merge adds only the missing keys; existing values win.
            $this->debugLog('INFO', 'Merging new translation keys');
            $this->mergeTranslations($sourcePath);

            // Clean up orphan files
            $this->debugLog('INFO', 'Cleaning orphan files');
            $this->cleanupOrphanFiles($sourcePath);
            $exposed = $this->removePublicPluginCode();
            if ($exposed !== []) {
                throw new Exception(sprintf('Cannot remove old plugin code from the web root: %s. Delete it, then run the update again.', $exposed[0]));
            }

            // Run database migrations
            $this->debugLog('INFO', 'Running database migrations', [
                'from' => $currentVersion,
                'to' => $targetVersion
            ]);
            $migrationResult = $this->runMigrations(
                $this->migrationStartVersion($currentVersion),
                $targetVersion,
                $sourcePath . '/database/migrations'
            );

            if (!$migrationResult['success']) {
                throw new Exception($migrationResult['error']);
            }
            $schema->assertCurrent($targetVersion);

            // Clear compiled/render caches so the new templates and content are
            // served immediately. Without this the install keeps serving the
            // STALE compiled Twig templates (inline <style>/markup changes) and
            // cached pages until they expire.
            $this->debugLog('INFO', 'Clearing render caches');
            $this->clearRenderCaches();

            // Fix file permissions
            $this->debugLog('INFO', 'Fixing file permissions');
            $this->fixPermissions();

            // Last of all: until here the site still declares the old version,
            // so an interrupted update is simply run again.
            $this->installVersionFile($sourcePath);

            // Mark update as complete
            $this->logUpdateComplete($logId, true);

            // Cleanup
            $this->cleanup();
            if (is_dir($appBackupPath)) {
                $this->deleteDirectory($appBackupPath);
            }

            $this->debugLog('INFO', '=== INSTALLATION COMPLETED SUCCESSFULLY ===');

            return [
                'success' => true,
                'error' => null
            ];

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Installation error', [
                'message' => $e->getMessage()
            ]);

            $error = $e->getMessage();

            // Attempt rollback. The database is not reverted: migrations only
            // add, are recorded one by one and are skipped by the next attempt.
            if ($appBackupPath !== null && is_dir($appBackupPath)) {
                $this->debugLog('WARNING', 'Attempting rollback', ['backup' => $appBackupPath]);
                try {
                    $failures = $this->restoreAppFiles($appBackupPath);
                } catch (\Throwable $rollbackError) {
                    $failures = [$rollbackError->getMessage()];
                }
                if ($failures === []) {
                    $this->debugLog('INFO', 'Rollback completed');
                    $this->deleteDirectory($appBackupPath);
                } else {
                    $kept = $this->keepAppBackup($appBackupPath);
                    $this->debugLog('ERROR', 'Rollback incomplete', ['backup' => $kept, 'failures' => $failures]);
                    $error .= sprintf(
                        ' The previous files could not all be restored (%d errors, first: %s). They are kept in %s.',
                        count($failures),
                        $failures[0],
                        $kept
                    );
                    if ($kept === $appBackupPath) {
                        $error .= ' That folder is temporary and is deleted after an hour: copy it elsewhere now.';
                    }
                }
            }

            if ($logId !== null) {
                $this->logUpdateComplete($logId, false, $error);
            }

            return [
                'success' => false,
                'error' => $error
            ];
        }
    }

    /**
     * Move the saved files out of reach of cleanupOldTempDirs(). When
     * storage/backups does not take them (another filesystem, not writable), a
     * name the cleanup ignores protects them where they are.
     */
    private function keepAppBackup(string $appBackupPath): string
    {
        $name = '/app_files_' . date('Y-m-d_His') . '_' . bin2hex(random_bytes(4));
        foreach ([$this->backupPath, dirname($appBackupPath)] as $dir) {
            if (@rename($appBackupPath, $dir . $name)) {
                return $dir . $name;
            }
        }
        return $appBackupPath;
    }

    /**
     * Merge new default translation keys from the update package into the
     * install's preserved translation files.
     *
     * storage/translations/*.json is preserved across updates so admin edits
     * (made via the "Texts" UI) survive. The side effect was that keys ADDED in
     * newer releases never reached existing installs, surfacing raw dotted keys
     * (e.g. "admin.dashboard.quick_actions") in the UI. This merges only the
     * keys MISSING from the install; existing values are always kept (never
     * clobbering an edit). Files the install lacks were already created verbatim
     * by copyDirectory(), so they need no merge.
     *
     * Structure: { "_meta": {...}, "<group>": { "<dotted.key>": "value", ... } }
     */
    private function mergeTranslations(string $sourcePath): void
    {
        $srcDir = $sourcePath . '/storage/translations';
        $dstDir = $this->rootPath . '/storage/translations';
        if (!is_dir($srcDir) || !is_dir($dstDir)) {
            return;
        }

        $packageFiles = glob($srcDir . '/*.json');
        if (!is_array($packageFiles)) {
            return;
        }

        foreach ($packageFiles as $srcFile) {
            $dstFile = $dstDir . '/' . basename($srcFile);
            // Missing locally → copyDirectory() already wrote the package copy.
            if (!is_file($dstFile)) {
                continue;
            }

            $pkg = json_decode((string) @file_get_contents($srcFile), true);
            $cur = json_decode((string) @file_get_contents($dstFile), true);
            if (!is_array($pkg) || !is_array($cur)) {
                continue;
            }

            [$merged, $added] = self::mergeTranslationData($pkg, $cur);

            if ($added > 0) {
                $json = json_encode(
                    $merged,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
                if ($json !== false) {
                    @file_put_contents($dstFile, $json);
                    $this->debugLog('INFO', 'Merged new translation keys', [
                        'file' => basename($dstFile),
                        'added' => $added,
                    ]);
                }
            }
        }
    }

    /**
     * Pure merge of a package translation payload into the current one.
     *
     * Adds keys present in $package but missing from $current; never overwrites
     * an existing value (admin edits win). The "_meta" block and any non-array
     * group are left as-is from $current.
     *
     * @param array<string,mixed> $package
     * @param array<string,mixed> $current
     * @return array{0: array<string,mixed>, 1: int} [merged, addedCount]
     */
    public static function mergeTranslationData(array $package, array $current): array
    {
        $added = 0;
        foreach ($package as $group => $entries) {
            if ($group === '_meta' || !is_array($entries)) {
                continue;
            }
            if (!isset($current[$group]) || !is_array($current[$group])) {
                $current[$group] = $entries;
                $added += count($entries);
                continue;
            }
            foreach ($entries as $key => $val) {
                if (!array_key_exists($key, $current[$group])) {
                    $current[$group][$key] = $val;
                    $added++;
                }
            }
        }

        return [$current, $added];
    }

    /**
     * Clear compiled-template and page caches after an update so the freshly
     * copied templates/content are served immediately (not the stale compiled
     * Twig from before the update). Best-effort: failures are logged, never fatal.
     */
    private function clearRenderCaches(): void
    {
        $dirs = [
            $this->rootPath . '/storage/cache/twig',
            $this->rootPath . '/storage/cache/pages',
            $this->rootPath . '/storage/tmp/query_cache',
        ];
        foreach ($dirs as $dir) {
            try {
                // No-ops when $dir is absent; recursive + confined to storage/.
                $this->deleteDirectory($dir);
            } catch (\Throwable $e) {
                $this->debugLog('WARNING', 'Cache clear failed', [
                    'dir' => $dir,
                    'error' => $e->getMessage(),
                ]);
            }
            // Recreate the cache dir so the app can write to it (no-op if present).
            @mkdir($dir, 0775, true);
        }

        // DB-backed page cache (table absent on older installs — ignore failures).
        try {
            $this->db->pdo()->exec('DELETE FROM page_cache');
        } catch (\Throwable $e) {
            // no page_cache table / DB unavailable — nothing to clear
        }
    }

    /**
     * Everything the package may write, as relative path => item, with the
     * skip and preserve rules applied. Shared by the copy and by the backup, so
     * no file can be replaced without having been saved first.
     *
     * @return \Generator<string, \SplFileInfo>
     */
    private function packageEntries(string $source): \Generator
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $relativePath = substr($item->getPathname(), strlen($source) + 1);

            if (str_contains($relativePath, '..') || str_contains($relativePath, "\0")) {
                throw new Exception(sprintf('Invalid path in package: %s', $relativePath));
            }

            // version.json is written by installVersionFile(), after everything else.
            if ($item->isLink() || $relativePath === 'version.json') {
                continue;
            }

            foreach ($this->skipPaths as $skipPath) {
                if (str_starts_with($relativePath, $skipPath)) {
                    continue 2;
                }
            }

            foreach ($this->preservePaths as $preservePath) {
                if (str_starts_with($relativePath, $preservePath) && file_exists($this->rootPath . '/' . $relativePath)) {
                    continue 2;
                }
            }

            yield $relativePath => $item;
        }
    }

    /**
     * Save every file the update may replace, change or remove. Any failure
     * aborts the update before the first file is touched.
     */
    private function backupAppFiles(string $packagePath): string
    {
        // Use storage/tmp instead of sys_get_temp_dir() for shared hosting compatibility
        $backupPath = $this->rootPath . '/storage/tmp/cimaise_app_backup_' . date('Y-m-d_His') . '_' . bin2hex(random_bytes(4));
        if (!@mkdir($backupPath, 0700, true)) {
            throw new Exception('Cannot create application backup directory');
        }
        $this->createdPaths = [];

        try {
            // Whole trees: cleanupOrphanFiles() deletes from these.
            foreach (['app', 'public/assets'] as $dir) {
                if (is_dir($this->rootPath . '/' . $dir)) {
                    $this->backupPathTo($backupPath, $dir);
                }
            }
            foreach ($this->publicPluginCode() as $relativePath) {
                $this->backupPathTo($backupPath, $relativePath);
            }
            foreach ($this->packageEntries($packagePath) as $relativePath => $item) {
                $current = $this->rootPath . '/' . $relativePath;
                if (!$item->isDir() && (is_link($current) || file_exists($current))) {
                    $this->backupPathTo($backupPath, $relativePath);
                }
            }
            // Preserved, but mergeTranslations() adds keys to them.
            foreach (glob($packagePath . '/storage/translations/*.json') ?: [] as $file) {
                $relativePath = 'storage/translations/' . basename($file);
                if (is_file($this->rootPath . '/' . $relativePath)) {
                    $this->backupPathTo($backupPath, $relativePath);
                }
            }
            if (is_file($this->rootPath . '/version.json')) {
                $this->backupPathTo($backupPath, 'version.json');
            }
        } catch (\Throwable $e) {
            $this->deleteDirectory($backupPath);
            throw $e;
        }

        return $backupPath;
    }

    private function backupPathTo(string $backupPath, string $relativePath): void
    {
        $target = $backupPath . '/' . $relativePath;
        if (is_link($target) || is_file($target)) {
            return; // already saved with its tree
        }
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
            throw new Exception(sprintf('Cannot back up %s: directory not created', $relativePath));
        }

        $source = $this->rootPath . '/' . $relativePath;
        if (is_dir($source)) {
            // The top level may itself be a link to a directory: save the content.
            if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                throw new Exception(sprintf('Cannot back up %s: directory not created', $relativePath));
            }
            foreach ($this->treeEntries($source) as $entry => $item) {
                $this->copyEntry($item->getPathname(), $target . '/' . $entry);
            }
            return;
        }
        $this->copyEntry($source, $target);
    }

    /**
     * Put the saved files back and remove the files this update created.
     * Nothing else is deleted, and one failure does not stop the others.
     *
     * @return list<string> What could not be restored.
     */
    private function restoreAppFiles(string $backupPath): array
    {
        $failures = [];

        foreach (array_reverse($this->createdPaths) as $path) {
            if (is_dir($path) && !is_link($path)) {
                @rmdir($path); // only when empty: someone else may have written there
            } elseif (!$this->safeUnlink($path)) {
                $failures[] = 'cannot remove ' . $path;
            }
        }

        foreach ($this->treeEntries($backupPath) as $relativePath => $item) {
            $target = $this->rootPath . '/' . $relativePath;
            try {
                if (!$item->isLink() && $item->isFile() && !is_link($target) && is_file($target)
                    && filesize($target) === $item->getSize()
                    && @md5_file($target) === md5_file($item->getPathname())) {
                    continue; // not changed by the update
                }
                $this->copyEntry($item->getPathname(), $target);
            } catch (\Throwable $e) {
                $failures[] = $e->getMessage();
            }
        }

        return $failures;
    }

    /** @return \Generator<string, \SplFileInfo> Parents first; links are not followed. */
    private function treeEntries(string $dir): \Generator
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            yield substr($item->getPathname(), strlen($dir) + 1) => $item;
        }
    }

    /** Copy one file, link or (empty) directory, or throw. */
    private function copyEntry(string $source, string $target): void
    {
        clearstatcache();
        if (is_link($source)) {
            $link = readlink($source);
            if (is_link($target) && readlink($target) === $link) {
                return;
            }
            if ((is_link($target) || is_file($target)) && !$this->safeUnlink($target)) {
                throw new Exception('Cannot replace ' . $target);
            }
            if ($link === false || !@symlink($link, $target)) {
                throw new Exception('Cannot copy link ' . $source);
            }
            return;
        }
        if (is_dir($source)) {
            if (is_file($target) && !$this->safeUnlink($target)) {
                throw new Exception('Cannot replace ' . $target);
            }
            if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                throw new Exception('Cannot create directory ' . $target);
            }
            return;
        }
        if (is_link($target) && !$this->safeUnlink($target)) {
            throw new Exception('Cannot replace ' . $target);
        }
        $isNew = !file_exists($target);
        if (!@copy($source, $target) || filesize($source) !== $this->freshSize($target)) {
            throw new Exception(sprintf('Cannot copy %s to %s', $source, $target));
        }
        if ($isNew) {
            @chmod($target, fileperms($source) & 0777);
        }
    }

    private function freshSize(string $path): int|false
    {
        clearstatcache(true, $path);
        return @filesize($path);
    }

    /** Replace version.json in one step, so it is never read half written. */
    private function installVersionFile(string $sourcePath): void
    {
        $target = $this->rootPath . '/version.json';
        $temporary = $target . '.new';
        if (!@copy($sourcePath . '/version.json', $temporary)
            || $this->freshSize($temporary) !== filesize($sourcePath . '/version.json')
            || !@rename($temporary, $target)) {
            $this->safeUnlink($temporary);
            throw new Exception('Error copying file: version.json');
        }
        @chmod($target, 0644);
    }

    /**
     * Clean up orphan files
     */
    private function cleanupOrphanFiles(string $newSourcePath): void
    {
        $dirsToCheck = ['app', 'public/assets'];

        foreach ($dirsToCheck as $dir) {
            $currentDir = $this->rootPath . '/' . $dir;
            $newDir = $newSourcePath . '/' . $dir;
            if (!is_dir($currentDir)) {
                continue;
            }
            if (!is_dir($newDir)) {
                continue;
            }

            $this->removeOrphansInDirectory($currentDir, $newDir, $dir);
        }
    }

    /**
     * Remove files in current directory that don't exist in new directory
     */
    private function removeOrphansInDirectory(string $currentDir, string $newDir, string $basePath): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($currentDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $relativePath = str_replace($currentDir . '/', '', $item->getPathname());
            $newPath = $newDir . '/' . $relativePath;
            $fullRelativePath = $basePath . '/' . $relativePath;

            foreach ($this->preservePaths as $preservePath) {
                if (str_starts_with($fullRelativePath, $preservePath)) {
                    continue 2;
                }
            }

            if (!file_exists($newPath)) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    $this->safeUnlink($item->getPathname());
                    $this->debugLog('DEBUG', 'Removed orphan file', ['path' => $fullRelativePath]);
                }
            }
        }
    }

    /**
     * Releases up to 1.5.1 shipped a full copy of a plugin, PHP included, under
     * public/plugins. Everything there that is not a static file is such a
     * leftover: published templates only contain the types listed here. Links
     * (a git checkout, the Docker image) are neither followed nor reported.
     *
     * @return list<string> Paths relative to the application root
     */
    private function publicPluginCode(): array
    {
        $static = ['css', 'js', 'map', 'jpg', 'jpeg', 'png', 'svg', 'gif', 'webp', 'avif', 'ico', 'woff', 'woff2', 'ttf', 'otf'];
        $base = $this->rootPath . '/public/plugins';
        if (is_link($base) || !is_dir($base)) {
            return [];
        }
        $code = [];
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $slug = basename($dir);
            if (is_link($dir) || (!is_file($dir . '/plugin.php') && !is_dir($this->rootPath . '/plugins/' . $slug))) {
                continue;
            }
            foreach ($this->treeEntries($dir) as $relativePath => $item) {
                if (!$item->isLink() && $item->isFile() && !in_array(strtolower($item->getExtension()), $static, true)) {
                    $code[] = 'public/plugins/' . $slug . '/' . $relativePath;
                }
            }
        }
        return $code;
    }

    /** @return list<string> What could not be removed, relative to the application root */
    private function removePublicPluginCode(): array
    {
        $failed = [];
        foreach ($this->publicPluginCode() as $relativePath) {
            if (!$this->safeUnlink($this->rootPath . '/' . $relativePath)) {
                $failed[] = $relativePath;
            }
        }
        return $failed;
    }

    /**
     * Copy directory contents, respecting preserve and skip lists
     */
    private function copyDirectory(string $source, string $dest): void
    {
        $realDest = realpath($dest);
        foreach ($this->packageEntries($source) as $relativePath => $item) {
            $targetPath = $dest . '/' . $relativePath;

            $parentTarget = realpath(dirname($targetPath));
            if ($parentTarget !== false && $realDest !== false && !str_starts_with($parentTarget, $realDest)) {
                throw new Exception(sprintf('Invalid path in package: %s', $relativePath));
            }
            // Noted before writing, so a half-written file is removed as well.
            if (!file_exists($targetPath) && !is_link($targetPath)) {
                $this->createdPaths[] = $targetPath;
            }

            if ($item->isDir()) {
                if (!is_dir($targetPath) && (!mkdir($targetPath, 0755, true) && !is_dir($targetPath))) {
                    throw new Exception(sprintf('Cannot create directory: %s', $relativePath));
                }
            } else {
                $parentDir = dirname($targetPath);
                if (!is_dir($parentDir) && (!mkdir($parentDir, 0755, true) && !is_dir($parentDir))) {
                    throw new Exception(sprintf('Cannot create directory: %s', dirname($relativePath)));
                }
                // Replace a link itself, never what it points to
                if (is_link($targetPath)) {
                    $this->debugLog('WARNING', 'Removing symlink to replace with file', ['path' => $relativePath]);
                    $this->safeUnlink($targetPath);
                    clearstatcache(true, $targetPath);
                }
                // If target is an existing directory, remove it first (file replacing dir)
                if (is_dir($targetPath)) {
                    $this->debugLog('WARNING', 'Removing directory to replace with file', ['path' => $relativePath]);
                    $this->deleteDirectory($targetPath);
                    // PHP caches filesystem stats, so deleteDirectory's effect
                    // is invisible to is_dir() until we evict the cache.
                    clearstatcache(true, $targetPath);
                    // Verify directory was actually deleted
                    if (is_dir($targetPath)) {
                        $this->debugLog('ERROR', 'Failed to delete directory, attempting force removal', ['path' => $relativePath]);
                        // Force removal in pure PHP (no shell): relax permissions
                        // recursively, then retry the normal recursive delete.
                        $this->forceDeleteDirectory($targetPath);
                        // Final check
                        clearstatcache(true, $targetPath);
                        if (is_dir($targetPath)) {
                            throw new Exception(sprintf('Cannot remove directory to replace with file: %s', $relativePath));
                        }
                    }
                }
                if (!copy($item->getPathname(), $targetPath)) {
                    throw new Exception(sprintf('Error copying file: %s', $relativePath));
                }
            }
        }
    }

    /**
     * Run database migrations between versions
     * @return array{success: bool, executed: array<string>, error: string|null}
     */
    public function runMigrations(string $fromVersion, string $toVersion, ?string $migrationsPath = null): array
    {
        // Prerelease images ship the schema of their numeric release. Do not
        // silently skip migrate_1.4.24 when installing 1.4.24-test.2.
        $schemaVersion = static fn (string $version): string =>
            preg_match('/^(\d+\.\d+\.\d+)(?:-[0-9A-Za-z]+(?:[.-][0-9A-Za-z]+)*)?$/D', $version, $parts)
                ? $parts[1] : $version;
        $fromVersion = $schemaVersion($fromVersion);
        $toVersion = $schemaVersion($toVersion);
        $executed = [];
        $inTransaction = false;

        $this->debugLog('INFO', 'Starting migrations', [
            'from' => $fromVersion,
            'to' => $toVersion
        ]);

        try {
            $migrationsPath ??= $this->rootPath . '/database/migrations';

            if (!is_dir($migrationsPath)) {
                throw new Exception('Migrations directory not found');
            }

            // Determine which migration files to use based on database type
            $dbType = $this->db->isSqlite() ? 'sqlite' : 'mysql';
            $files = glob($migrationsPath . "/migrate_*_{$dbType}.sql");
            if ($files === false || $files === []) {
                throw new Exception("No migration files found for $dbType");
            }

            // SEMANTIC version ordering. A lexicographic sort() would run
            // migrate_1.10.0 BEFORE migrate_1.2.0 — version_compare is the
            // same comparator the gating below uses, so order stays coherent.
            usort($files, function (string $a, string $b): int {
                $extract = function (string $file): string {
                    $name = basename($file);
                    return preg_match('/^migrate_(.+)_(?:sqlite|mysql)\.sql$/', $name, $m) ? $m[1] : $name;
                };
                return version_compare($extract($a), $extract($b)) ?: strcmp($a, $b);
            });

            $this->debugLog('DEBUG', 'Migration files found', [
                'count' => count($files),
                'files' => array_map(basename(...), $files)
            ]);

            foreach ($files as $file) {
                $filename = basename($file);

                // Extract version from filename: migrate_X.X.X_sqlite.sql or migrate_X.X.X_mysql.sql
                if (preg_match('/migrate_(.+)_(?:sqlite|mysql)\.sql$/', $filename, $matches)) {
                    $migrationVersion = $matches[1];

                    if (version_compare($migrationVersion, $fromVersion, '>') &&
                        version_compare($migrationVersion, $toVersion, '<=')) {

                        if ($this->isMigrationExecuted($migrationVersion)) {
                            $this->debugLog('DEBUG', 'Migration already executed, skip', ['version' => $migrationVersion]);
                            continue;
                        }

                        $this->debugLog('INFO', 'Executing migration', ['file' => $filename]);

                        $sql = @file_get_contents($file);
                        if ($sql === false || trim($sql) === '') {
                            throw new Exception(sprintf('Cannot read migration or file is empty: %s', $filename));
                        }

                        $inTransaction = $this->beginMigration($sql);

                        if (trim($sql) !== '') {
                            // Migrations carrying triggers/stored routines use
                            // DELIMITER directives and BEGIN...END bodies with
                            // inner ';' — the naive explode(';') splitter would
                            // shred them. Pick the DELIMITER-aware parser for
                            // those; the standard quote-aware splitter otherwise.
                            if ($this->migrationNeedsDelimiterParser($sql)) {
                                $statements = $this->splitSqlWithDelimiters($sql);
                            } else {
                                $statements = $this->splitSqlStatements($sql);
                            }

                            foreach ($statements as $statement) {
                                if (!empty(trim($statement))) {
                                    try {
                                        $this->db->pdo()->exec($statement);
                                    } catch (\PDOException $e) {
                                        $msg = $e->getMessage();
                                        // Ignore certain errors (table exists, column exists, etc.)
                                        $ignorablePatterns = [
                                            '/table.*already exists/i',
                                            '/duplicate column/i',
                                            '/column.*already exists/i'
                                        ];
                                        $isIgnorable = false;
                                        foreach ($ignorablePatterns as $pattern) {
                                            if (preg_match($pattern, $msg)) {
                                                $isIgnorable = true;
                                                break;
                                            }
                                        }
                                        // A fresh Docker database already has the
                                        // schema's indexes but no migration history.
                                        // MySQL has no CREATE INDEX IF NOT EXISTS.
                                        if (!$isIgnorable
                                            && preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $statement)
                                            && preg_match('/duplicate key name/i', $msg)) {
                                            $isIgnorable = true;
                                        }
                                        // CREATE/DROP TRIGGER: tolerate ONLY idempotency
                                        // collisions (a trigger SearchIndexer also
                                        // creates/drops at runtime, present on re-run).
                                        // A genuine failure — missing table, syntax
                                        // error — must still abort, so the migration is
                                        // not falsely recorded as applied. SQLite and
                                        // MySQL phrase the collision differently.
                                        if (!$isIgnorable
                                            && preg_match('/^\s*(CREATE|DROP)\s+TRIGGER\b/i', $statement)) {
                                            // Trigger-SPECIFIC collision phrases only — a bare
                                            // "duplicate" (e.g. duplicate column/key) must NOT
                                            // mark a broken trigger migration as applied.
                                            $triggerCollisionPatterns = [
                                                '/\btrigger\b.*\balready exists\b/i',
                                                '/\balready exists\b.*\btrigger\b/i',
                                                '/\bduplicate trigger\b/i',
                                                '/\bno such trigger\b/i',
                                                '/\bunknown trigger\b/i',
                                                '/\btrigger\b.*\bdoes not exist\b/i',
                                            ];
                                            foreach ($triggerCollisionPatterns as $pattern) {
                                                if (preg_match($pattern, $msg)) {
                                                    $isIgnorable = true;
                                                    break;
                                                }
                                            }
                                        }
                                        if (!$isIgnorable) {
                                            throw $e;
                                        }
                                        $this->debugLog('WARNING', 'Ignorable SQL error', [
                                            'error' => $e->getMessage()
                                        ]);
                                    }
                                }
                            }
                        }

                        $this->recordMigration($migrationVersion, $filename);
                        if ($inTransaction) {
                            $this->db->pdo()->exec('COMMIT');
                            $this->db->pdo()->exec('PRAGMA foreign_keys = ON');
                            $inTransaction = false;
                        }
                        $executed[] = $filename;
                        $this->debugLog('INFO', 'Migration completed', ['file' => $filename]);
                    }
                }
            }

            return [
                'success' => true,
                'executed' => $executed,
                'error' => null
            ];

        } catch (\Throwable $e) {
            if ($inTransaction) {
                try {
                    $this->db->pdo()->exec('ROLLBACK');
                } catch (\Throwable) {
                    // SQLite already rolled back on its own
                }
            }
            $this->debugLog('ERROR', 'Migration error', [
                'error' => $e->getMessage(),
                'executed_so_far' => $executed
            ]);
            return [
                'success' => false,
                'executed' => $executed,
                'error' => $e->getMessage()
            ];
        } finally {
            // On every way out, a BEGIN that never got its lock included: the
            // request that repairs a site goes on with this connection.
            if ($this->db->isSqlite()) {
                $this->db->pdo()->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /**
     * Make a SQLite migration atomic together with its record. MySQL commits at
     * every DDL statement, so there a migration must be safe to run again.
     */
    private function beginMigration(string $sql): bool
    {
        if (!$this->db->isSqlite() || $this->db->pdo()->inTransaction()
            || preg_match('/^\s*(?:BEGIN(?:\s+\w+)*|COMMIT|SAVEPOINT\b.*)\s*;/im', $sql) === 1) {
            return false;
        }
        // Ignored inside a transaction, so a table rebuild needs it set before.
        if (preg_match('/^\s*PRAGMA\s+foreign_keys\s*=\s*(?:OFF|0)\s*;/im', $sql) === 1) {
            $this->db->pdo()->exec('PRAGMA foreign_keys = OFF');
        }
        $this->db->pdo()->exec('BEGIN IMMEDIATE');
        return true;
    }

    /**
     * The version migrations start from. version.json alone is not enough: an
     * interrupted update could leave the new one in place without its
     * migrations, so go back to where the oldest unfinished update began.
     * Also cover hand-copied releases using the last verified version and
     * schema checks. A fresh install has the full schema and no history.
     *
     * @throws \PDOException when the log exists but cannot be read: that is not
     *                       the same as having nothing to repair
     */
    private function migrationStartVersion(string $currentVersion, ?string $previous = null): string
    {
        $start = (new MigrationSchema($this->db))->startVersion($currentVersion);
        try {
            $rows = $this->db->pdo()->query(
                "SELECT DISTINCT from_version FROM update_logs WHERE status <> 'completed' AND to_version <> 'backup'"
            )->fetchAll(PDO::FETCH_COLUMN);
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table')) {
                throw $e;
            }
            $rows = [];
        }
        if ($previous !== null) {
            $rows[] = $previous;
        }
        foreach ($rows as $version) {
            if (preg_match('/^[1-9]\d*\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/D', (string) $version) === 1
                && version_compare((string) $version, $start, '<')) {
                $start = (string) $version;
            }
        }
        return $start;
    }

    /** The previous successful check also provides a baseline for manual upgrades. */
    public static function migrationFingerprint(Database $db, string $root): string
    {
        $raw = (string) @file_get_contents($root . '/version.json');
        return json_encode([
            'database' => hash('sha256', $db->identity()),
            'version' => json_decode($raw, true)['version'] ?? null,
            'release' => hash('sha256', $raw),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Run the migrations an interrupted update left behind, on installs that
     * already declare the new version, and take plugin code left by earlier
     * releases out of the web root. Called by public/index.php, at most once
     * per content of version.json; never throws.
     */
    public static function repairMissedMigrations(Database $db, string $rootPath, string $marker, string $fingerprint): void
    {
        if (DockerEnvironment::detected()) {
            return; // the container runs its own migrations at start
        }
        $failed = $marker . '.failed';
        if (is_file($failed) && time() - (int) @filemtime($failed) < 600) {
            return;
        }
        $lockFile = $rootPath . '/storage/cache/update.lock';
        @mkdir(dirname($lockFile), 0755, true);
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            return;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return; // an update is running
            }
            $updater = new self($db);
            // The update to this version ran on the code of the previous one.
            $exposed = $updater->removePublicPluginCode();
            if ($exposed !== []) {
                error_log('[Updater] Cannot remove old plugin code from the web root: ' . implode(', ', $exposed));
            }
            $current = $updater->getCurrentVersion();
            $old = json_decode((string) @file_get_contents($marker), true);
            $previous = ($old['database'] ?? null) === hash('sha256', $db->identity()) ? ($old['version'] ?? null) : null;
            $start = $updater->migrationStartVersion($current, is_string($previous) ? $previous : null);
            $result = ['success' => true, 'executed' => [], 'error' => null];
            if ($start !== $current) {
                $schema = new MigrationSchema($db);
                $schema->assertAvailable($current, $rootPath . '/database/migrations');
                $result = $updater->runMigrations($start, $current);
                if ($result['success']) {
                    $schema->assertCurrent($current);
                }
                if ($result['executed'] !== []) {
                    $updater->clearRenderCaches();
                }
            }
            if ($result['success'] && $exposed === []) {
                @file_put_contents($marker, $fingerprint, LOCK_EX);
                if (is_file($failed)) {
                    $updater->safeUnlink($failed);
                }
            } else {
                @touch($failed);
            }
        } catch (\Throwable $e) {
            @touch($failed);
            error_log('[Updater] Missed migrations check failed: ' . $e->getMessage());
        } finally {
            fclose($lock);
        }
    }

    /**
     * Decide whether a migration script needs the DELIMITER/BEGIN-END-aware
     * parser (triggers, stored routines) rather than the plain quote-aware
     * splitter. True when it carries a DELIMITER directive (MySQL) or any
     * CREATE TRIGGER (both dialects).
     */
    private function migrationNeedsDelimiterParser(string $sql): bool
    {
        // Anchor CREATE TRIGGER to a statement start (line-leading) so the word
        // appearing inside a seed string literal doesn't route a plain
        // migration to the delimiter parser (which would change how it splits).
        return (bool) preg_match('/^\s*DELIMITER\b/im', $sql)
            || (bool) preg_match('/^\s*CREATE\s+(?:DEFINER\s*=\S+(?:\s+\S+)*\s+)?TRIGGER\b/im', $sql);
    }

    /**
     * Split a SQL script into statements on top-level semicolons, ignoring
     * semicolons inside single-quoted string literals (so a ';' in a CSS
     * blob, a default value, or seeded text doesn't split a statement).
     * Comment-only lines (leading `--`) are dropped.
     *
     * @return string[] Trimmed, non-empty statements.
     */
    private function splitSqlStatements(string $sql): array
    {
        // Strip full-line comments first (keeps `--` inside string literals,
        // which is rare in our migrations, out of scope — matches the prior
        // behavior this method replaces).
        $sqlLines = explode("\n", $sql);
        $sqlLines = array_filter($sqlLines, fn ($line) => !preg_match('/^\s*--/', (string) $line));
        $sql = implode("\n", $sqlLines);

        $statements = [];
        $current = '';
        $inString = false;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($char === "'") {
                // Escaped quote ('') inside a string literal: keep both, skip next.
                if ($inString && $i + 1 < $length && $sql[$i + 1] === "'") {
                    $current .= "''";
                    $i++;
                    continue;
                }
                $inString = !$inString;
                $current .= $char;
                continue;
            }

            if ($char === ';' && !$inString) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
                continue;
            }

            $current .= $char;
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    /**
     * Split a SQL script that uses DELIMITER directives (MySQL) and/or
     * multi-statement CREATE TRIGGER ... BEGIN ... END bodies (whose inner ';'
     * must not split the statement). Handles BOTH dialects:
     *   - MySQL: an explicit `DELIMITER $$` block switches the terminator;
     *   - SQLite: no DELIMITER directive — instead a BEGIN...END depth counter
     *     suppresses the inner ';' so `CREATE TRIGGER ... BEGIN ...; ...; END;`
     *     stays a single statement.
     * Normalizes `CREATE DEFINER=...@... TRIGGER` to plain `CREATE TRIGGER` so
     * trigger SQL applies regardless of the creating DB user.
     *
     * Note: BEGIN/END depth is matched on word boundaries. `END IF` / `END WHILE`
     * inside stored routines would mis-count, but Cimaise's migrations only use
     * plain trigger bodies; MySQL routines should use an explicit DELIMITER.
     *
     * @return string[] Trimmed, non-empty statements (delimiter stripped).
     */
    private function splitSqlWithDelimiters(string $sql): array
    {
        $sql = preg_replace('/CREATE\s+DEFINER=`[^`]+`@`[^`]+`\s+TRIGGER/i', 'CREATE TRIGGER', $sql) ?? $sql;

        $statements = [];
        $buffer = '';
        $delimiter = ';';
        $blockDepth = 0;
        $inTrigger = false;

        foreach (explode("\n", $sql) as $line) {
            $trimmed = trim($line);

            // Skip blank / comment-only lines while not mid-statement.
            if ($buffer === '' && ($trimmed === '' || str_starts_with($trimmed, '--'))) {
                continue;
            }

            // DELIMITER directive: switch terminator, do not emit the line.
            if ($blockDepth === 0 && preg_match('/^DELIMITER\s+(\S+)/i', $trimmed, $m)) {
                $delimiter = $m[1];
                continue;
            }

            $buffer .= $line . "\n";

            // Only a CREATE TRIGGER statement carries a BEGIN...END body whose
            // inner ';' must be suppressed. Detect it from the statement start
            // so a transactional `BEGIN TRANSACTION; ... COMMIT;` (which has no
            // matching END) does not leave blockDepth stuck above zero and
            // swallow the rest of the file.
            if (!$inTrigger && $blockDepth === 0) {
                $inTrigger = (bool) preg_match('/^\s*CREATE\s+TRIGGER\b/i', $buffer);
            }

            if ($inTrigger) {
                // Count BEGIN...END nesting on a "code only" view of the line:
                // strip single-quoted literals and a trailing comment, and
                // exclude `END IF`/`END WHILE`/`END LOOP`/`END CASE`/`END REPEAT`
                // (those close an IF/loop, not the outer BEGIN block).
                $code = preg_replace("/'(?:[^']|'')*'/", '', $line) ?? $line;
                $code = preg_replace('/--.*$/', '', $code) ?? $code;
                $blockDepth += preg_match_all('/\bBEGIN\b/i', $code);
                $blockDepth -= preg_match_all('/\bEND\b(?!\s+(?:IF|WHILE|LOOP|CASE|REPEAT)\b)/i', $code);
                if ($blockDepth < 0) {
                    $blockDepth = 0;
                }
            }

            // A statement terminates only at depth 0, when the line (minus any
            // trailing line comment) ends with the active delimiter.
            $codeTrimmed = rtrim(preg_replace('/--.*$/', '', $trimmed) ?? $trimmed);
            if ($blockDepth === 0 && $codeTrimmed !== '' && str_ends_with($codeTrimmed, $delimiter)) {
                // Drop a trailing line comment from the buffer before slicing
                // off the delimiter, so `END; -- note` flushes cleanly.
                $stmt = rtrim(preg_replace('/--[^\n]*$/', '', rtrim($buffer)) ?? $buffer);
                $stmt = substr($stmt, 0, strlen($stmt) - strlen($delimiter));
                $stmt = trim($stmt);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
                $inTrigger = false;
            }
        }

        $tail = trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    /**
     * Check if migrations table exists
     */
    private function migrationsTableExists(): bool
    {
        try {
            if ($this->db->isSqlite()) {
                $result = $this->db->pdo()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='migrations'");
                return $result->fetch() !== false;
            }
            $result = $this->db->pdo()->query("SHOW TABLES LIKE 'migrations'");
            return $result->rowCount() > 0;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * Check if migration was already executed
     */
    private function isMigrationExecuted(string $version): bool
    {
        if (!$this->migrationsTableExists()) {
            return false;
        }

        $stmt = $this->db->pdo()->prepare("SELECT id FROM migrations WHERE version = ?");
        $stmt->execute([$version]);
        return $stmt->fetch() !== false;
    }

    /**
     * Record migration as executed
     */
    private function recordMigration(string $version, string $filename): void
    {
        if (!$this->migrationsTableExists()) {
            $this->createMigrationsTable();
        }

        $stmt = $this->db->pdo()->prepare("SELECT MAX(batch) as max_batch FROM migrations");
        $stmt->execute();
        $row = $stmt->fetch();
        $batch = ($row['max_batch'] ?? 0) + 1;

        $stmt = $this->db->pdo()->prepare("INSERT INTO migrations (version, filename, batch) VALUES (?, ?, ?)");
        $stmt->execute([$version, $filename, $batch]);
    }

    /**
     * Create migrations table if it doesn't exist
     */
    private function createMigrationsTable(): void
    {
        if ($this->db->isSqlite()) {
            $sql = "CREATE TABLE IF NOT EXISTS migrations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                version TEXT NOT NULL UNIQUE,
                filename TEXT NOT NULL,
                batch INTEGER NOT NULL DEFAULT 1,
                executed_at TEXT DEFAULT (datetime('now'))
            )";
        } else {
            $sql = "CREATE TABLE IF NOT EXISTS `migrations` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `version` VARCHAR(20) NOT NULL,
                `filename` VARCHAR(255) NOT NULL,
                `batch` INT NOT NULL DEFAULT 1,
                `executed_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unique_version` (`version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        }

        $this->db->pdo()->exec($sql);
    }

    /**
     * Log update start
     */
    private function logUpdateStart(string $fromVersion, string $toVersion, ?string $backupPath): int
    {
        try {
            $this->ensureUpdateLogsTableExists();

            $userId = (isset($_SESSION) && isset($_SESSION['user']['id']))
                ? (int) $_SESSION['user']['id']
                : null;

            $stmt = $this->db->pdo()->prepare("
                INSERT INTO update_logs (from_version, to_version, status, backup_path, executed_by)
                VALUES (?, ?, 'started', ?, ?)
            ");
            $stmt->execute([$fromVersion, $toVersion, $backupPath, $userId]);

            return (int) $this->db->pdo()->lastInsertId();
        } catch (\Throwable $e) {
            $this->debugLog('WARNING', 'Log update start failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * Log update completion
     */
    private function logUpdateComplete(int $logId, bool $success, ?string $error = null): void
    {
        if ($logId <= 0) {
            return;
        }

        try {
            $status = $success ? 'completed' : 'failed';
            $now = $this->db->isSqlite() ? "datetime('now')" : 'NOW()';

            $stmt = $this->db->pdo()->prepare("
                UPDATE update_logs
                SET status = ?, error_message = ?, completed_at = {$now}
                WHERE id = ?
            ");
            $stmt->execute([$status, $error, $logId]);
        } catch (\Throwable $e) {
            $this->debugLog('WARNING', 'Log update complete failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Ensure update_logs table exists
     */
    private function ensureUpdateLogsTableExists(): void
    {
        if ($this->db->isSqlite()) {
            $sql = "CREATE TABLE IF NOT EXISTS update_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                from_version TEXT NOT NULL,
                to_version TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'started',
                backup_path TEXT,
                error_message TEXT,
                started_at TEXT DEFAULT (datetime('now')),
                completed_at TEXT,
                executed_by INTEGER
            )";
        } else {
            $sql = "CREATE TABLE IF NOT EXISTS `update_logs` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `from_version` VARCHAR(20) NOT NULL,
                `to_version` VARCHAR(20) NOT NULL,
                `status` ENUM('started','completed','failed','rolled_back') NOT NULL DEFAULT 'started',
                `backup_path` VARCHAR(500) DEFAULT NULL,
                `error_message` TEXT,
                `started_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `completed_at` DATETIME DEFAULT NULL,
                `executed_by` INT DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        }

        $this->db->pdo()->exec($sql);
    }

    /**
     * Get update history
     * @return array<array>
     */
    public function getUpdateHistory(int $limit = 20): array
    {
        try {
            $this->ensureUpdateLogsTableExists();

            // The users table stores first_name/last_name (there is no `name`
            // column). Build the display name in SQL, but portably: MySQL's `||`
            // is logical-OR, not string concat, so SQLite must use `||` while
            // MySQL must use CONCAT(). Without this the query failed with
            // "unknown column name" on BOTH engines and the catch below silently
            // returned an empty history.
            $nameExpr = $this->db->isSqlite()
                ? "TRIM(COALESCE(u.first_name, '') || ' ' || COALESCE(u.last_name, ''))"
                : "TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')))";

            $stmt = $this->db->pdo()->prepare("
                SELECT ul.*, {$nameExpr} as executed_by_name
                FROM update_logs ul
                LEFT JOIN users u ON ul.executed_by = u.id
                ORDER BY ul.started_at DESC
                LIMIT ?
            ");
            $stmt->execute([$limit]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [];
        }
    }

    /**
     * Cleanup temporary files
     */
    public function cleanup(): void
    {
        if (is_dir($this->tempPath)) {
            $this->deleteDirectory($this->tempPath);
        }

        $this->disableMaintenanceMode();

        if (function_exists('opcache_reset')) {
            opcache_reset();
        }
    }

    /**
     * Enable maintenance mode
     */
    private function enableMaintenanceMode(): void
    {
        $maintenanceFile = $this->rootPath . '/storage/.maintenance';
        file_put_contents($maintenanceFile, json_encode([
            'time' => time(),
            'message' => 'Update in progress. Please try again in a few minutes.'
        ]));
    }

    /**
     * Disable maintenance mode
     */
    private function disableMaintenanceMode(): void
    {
        $maintenanceFile = $this->rootPath . '/storage/.maintenance';
        if (file_exists($maintenanceFile)) {
            $this->safeUnlink($maintenanceFile);
        }
    }

    /**
     * Recursively delete directory
     */
    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = @scandir($dir);
        if ($files === false) {
            return;
        }
        $files = array_diff($files, ['.', '..']);

        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            // A link is removed as a link: its target is not ours to empty.
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                $this->safeUnlink($path);
            }
        }

        @rmdir($dir);
    }

    /**
     * Fix file and directory permissions
     */
    private function fixPermissions(): void
    {
        $writableDirs = [
            'storage',
            'storage/backups',
            'storage/cache',
            'storage/logs',
            'storage/originals',
            'storage/tmp',
            'storage/translations',
            'public/media',
        ];

        // Database dumps stay owner-only (see createBackup()); the generic
        // 0755/0644 pass over storage/ must not widen them again.
        $privateDir = $this->rootPath . '/storage/backups';
        $isPrivate = static fn (string $path): bool => $path === $privateDir || str_starts_with($path, $privateDir . '/');

        foreach ($writableDirs as $dir) {
            $fullPath = $this->rootPath . '/' . $dir;
            if (is_dir($fullPath)) {
                chmod($fullPath, $isPrivate($fullPath) ? 0700 : 0755);

                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($fullPath, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                );

                foreach ($iterator as $item) {
                    $private = $isPrivate($item->getPathname());
                    if ($item->isDir()) {
                        @chmod($item->getPathname(), $private ? 0700 : 0755);
                    } else {
                        @chmod($item->getPathname(), $private ? 0600 : 0644);
                    }
                }
            }
        }

        $envFile = $this->rootPath . '/.env';
        if (file_exists($envFile)) {
            chmod($envFile, 0600);
        }

        $appDirs = ['app', 'vendor'];
        foreach ($appDirs as $dir) {
            $fullPath = $this->rootPath . '/' . $dir;
            if (is_dir($fullPath)) {
                $this->setReadOnlyPermissions($fullPath);
            }
        }
    }

    /**
     * Set read-only permissions recursively
     */
    private function setReadOnlyPermissions(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        chmod($dir, 0755);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @chmod($item->getPathname(), 0755);
            } else {
                @chmod($item->getPathname(), 0644);
            }
        }
    }

    /**
     * Check system requirements
     * @return array{met: bool, requirements: array<array>}
     */
    public function checkRequirements(): array
    {
        $requirements = [];
        $allMet = true;

        $phpVersion = PHP_VERSION;
        $phpMet = version_compare($phpVersion, '8.2.0', '>=');
        $requirements[] = [
            'name' => 'PHP',
            'required' => '8.2+',
            'current' => $phpVersion,
            'met' => $phpMet
        ];
        if (!$phpMet) {
            $allMet = false;
        }

        $zipMet = class_exists('ZipArchive');
        $requirements[] = [
            'name' => 'ZipArchive',
            'required' => 'Required',
            'current' => $zipMet ? 'Installed' : 'Not installed',
            'met' => $zipMet
        ];
        if (!$zipMet) {
            $allMet = false;
        }

        // Check download capability (cURL preferred, allow_url_fopen as fallback)
        $curlAvailable = extension_loaded('curl');
        $urlFopenEnabled = (bool)ini_get('allow_url_fopen');
        $downloadMet = $curlAvailable || $urlFopenEnabled;
        $downloadStatus = [];
        if ($curlAvailable) {
            $downloadStatus[] = 'cURL';
        }
        if ($urlFopenEnabled) {
            $downloadStatus[] = 'allow_url_fopen';
        }
        $requirements[] = [
            'name' => 'Download capability',
            'required' => 'cURL or allow_url_fopen',
            'current' => $downloadMet ? implode(' + ', $downloadStatus) : 'Not available',
            'met' => $downloadMet
        ];
        if (!$downloadMet) {
            $allMet = false;
        }

        $writablePaths = [
            $this->rootPath,
            $this->backupPath,
            $this->rootPath . '/storage',
            $this->rootPath . '/storage/tmp',  // Required for update extraction
        ];

        foreach ($writablePaths as $path) {
            $writable = is_writable($path);
            $requirements[] = [
                'name' => 'Write: ' . basename($path),
                'required' => 'Writable',
                'current' => $writable ? 'Writable' : 'Not writable',
                'met' => $writable
            ];
            if (!$writable) {
                $allMet = false;
            }
        }

        $freeSpace = disk_free_space($this->rootPath);
        if ($freeSpace === false) {
            $freeSpace = 0;
        }
        $minSpace = 200 * 1024 * 1024;
        $spaceMet = $freeSpace >= $minSpace;
        $requirements[] = [
            'name' => 'Free space',
            'required' => '200MB',
            'current' => $freeSpace > 0 ? $this->formatBytes($freeSpace) : 'Not available',
            'met' => $spaceMet
        ];
        if (!$spaceMet) {
            $allMet = false;
        }

        return [
            'met' => $allMet,
            'requirements' => $requirements
        ];
    }

    /**
     * Format bytes to human readable
     */
    private function formatBytes(float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 2) . ' ' . $units[$i];
    }

    /**
     * Get changelog between versions
     */
    public function getChangelog(string $fromVersion): array
    {
        $changelog = [];
        $releases = $this->getAllReleases(20);

        foreach ($releases as $release) {
            $releaseVersion = ltrim((string) $release['tag_name'], 'v');

            if (version_compare($releaseVersion, $fromVersion, '>')) {
                $changelog[] = [
                    'version' => $releaseVersion,
                    'name' => $release['name'] ?? $release['tag_name'],
                    'body' => $release['body'] ?? '',
                    'published_at' => $release['published_at'] ?? null,
                    'prerelease' => $release['prerelease'] ?? false
                ];
            }
        }

        return $changelog;
    }

    /**
     * Perform full update process
     * @return array{success: bool, error: string|null, backup_path: string|null}
     */
    public function performUpdate(string $targetVersion): array
    {
        if ($this->dockerDeployment) {
            return ['success' => false, 'error' => DockerEnvironment::UPDATE_MESSAGE, 'backup_path' => null];
        }
        $lockFile = $this->rootPath . '/storage/cache/update.lock';
        $lockHandle = null;

        $this->debugLog('INFO', '========================================');
        $this->debugLog('INFO', '=== PERFORM UPDATE - STARTING PROCESS ===');
        $this->debugLog('INFO', '========================================', [
            'current_version' => $this->getCurrentVersion(),
            'target_version' => $targetVersion,
            'php_version' => PHP_VERSION
        ]);

        if (self::isDowngrade($targetVersion, $this->getCurrentVersion())) {
            $this->debugLog('ERROR', 'Refusing a downgrade', [
                'current_version' => $this->getCurrentVersion(),
                'target_version' => $targetVersion,
            ]);
            return [
                'success' => false,
                'error' => sprintf('Refusing to install %s over %s: downgrades are not allowed', $targetVersion, $this->getCurrentVersion()),
                'backup_path' => null
            ];
        }

        $maintenanceFile = $this->rootPath . '/storage/.maintenance';
        register_shutdown_function(function () use ($maintenanceFile, $lockFile) {
            $error = error_get_last();
            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                error_log("[Updater] FATAL ERROR during update: " . json_encode($error));

                if (file_exists($maintenanceFile)) {
                    $this->safeUnlink($maintenanceFile);
                }

                if (file_exists($lockFile)) {
                    $this->safeUnlink($lockFile);
                }
            }
        });

        set_time_limit(0);

        $currentMemory = ini_get('memory_limit');
        if ($currentMemory !== '-1') {
            $memoryBytes = $this->parseMemoryLimit($currentMemory);
            $minMemory = 256 * 1024 * 1024;
            if ($memoryBytes < $minMemory) {
                @ini_set('memory_limit', '256M');
            }
        }

        // Acquire lock
        $lockDir = dirname($lockFile);
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }

        $lockHandle = @fopen($lockFile, 'c');
        if (!$lockHandle) {
            return [
                'success' => false,
                'error' => 'Cannot create lock file for update',
                'backup_path' => null
            ];
        }

        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return [
                'success' => false,
                'error' => 'Another update is already in progress. Please try again later.',
                'backup_path' => null
            ];
        }

        // Check again under the lock: another update may have installed a
        // newer version between the early check and acquiring the lock, and
        // getCurrentVersion() reads version.json from disk.
        $installedNow = $this->getCurrentVersion();
        if (self::isDowngrade($targetVersion, $installedNow)) {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
            return [
                'success' => false,
                'error' => sprintf('Refusing to install %s over %s: downgrades are not allowed', $targetVersion, $installedNow),
                'backup_path' => null
            ];
        }

        ftruncate($lockHandle, 0);
        fwrite($lockHandle, (string)getmypid());
        fflush($lockHandle);

        $this->enableMaintenanceMode();

        $backupResult = ['path' => null, 'success' => false, 'error' => null];
        $result = null;

        try {
            // Step 1: Backup
            $this->debugLog('INFO', '>>> STEP 1: Creating backup <<<');
            $backupResult = $this->createBackup();
            if (!$backupResult['success']) {
                throw new Exception('Backup failed: ' . $backupResult['error']);
            }

            // Step 2: Download
            $this->debugLog('INFO', '>>> STEP 2: Downloading update <<<');
            $downloadResult = $this->downloadUpdate($targetVersion);
            if (!$downloadResult['success']) {
                throw new Exception('Download failed: ' . $downloadResult['error']);
            }

            // Step 2.5: Pre-update patch (optional, signed, NON-FATAL).
            $this->debugLog('INFO', '>>> STEP 2.5: Pre-update patch <<<');
            $this->applyPreUpdatePatch($targetVersion);

            // Step 3: Install
            $this->debugLog('INFO', '>>> STEP 3: Installing update <<<');
            $installResult = $this->installUpdate($downloadResult['path'], $targetVersion, $backupResult['path']);
            if (!$installResult['success']) {
                throw new Exception('Installation failed: ' . $installResult['error']);
            }

            // Step 4: Post-install patch (optional, signed, NON-FATAL). The
            // update is already complete; a patch failure must not undo it.
            $this->debugLog('INFO', '>>> STEP 4: Post-install patch <<<');
            $this->applyPostInstallPatch($targetVersion);

            $result = [
                'success' => true,
                'error' => null,
                'backup_path' => $backupResult['path']
            ];

            $this->debugLog('INFO', '========================================');
            $this->debugLog('INFO', '=== UPDATE COMPLETED SUCCESSFULLY ===');
            $this->debugLog('INFO', '========================================');

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'UPDATE FAILED', [
                'message' => $e->getMessage()
            ]);

            $result = [
                'success' => false,
                'error' => $e->getMessage(),
                'backup_path' => $backupResult['path'] ?? null
            ];
        } finally {
            $this->cleanup();

            if (\is_resource($lockHandle)) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }

            if (file_exists($lockFile)) {
                $this->safeUnlink($lockFile);
            }
        }

        return $result;
    }

    /**
     * Fetch a release asset and its detached Ed25519 signature sibling
     * (<asset>.sig), verifying the signature before returning the bytes.
     *
     * FAIL-CLOSED on every uncertain path: if no signing public key is
     * configured (PluginSignature disabled), if the asset has no .sig sibling,
     * or if the signature does not verify, returns null and nothing is
     * executed. The patch download is anonymous (no bearer token to the CDN),
     * inheriting downloadFile()'s host scoping.
     *
     * This is STRONGER than the upstream (Pinakes) sha256-from-digest scheme:
     * a remote PHP patch must carry a valid signature from the project's
     * offline signing key, not merely match a hash published alongside it.
     */
    private function fetchSignedReleaseAsset(string $version, string $assetName): ?string
    {
        if (!\App\Support\PluginSignature::isEnabled()) {
            $this->debugLog('INFO', 'Remote patch skipped: no signing public key configured (fail-closed)', [
                'asset' => $assetName,
            ]);
            return null;
        }

        $release = $this->getReleaseByVersion($version);
        if (!is_array($release)) {
            return null;
        }

        $assetUrl = null;
        $sigUrl = null;
        foreach ($release['assets'] ?? [] as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = $asset['name'] ?? '';
            if ($name === $assetName) {
                $assetUrl = $asset['browser_download_url'] ?? null;
            } elseif ($name === $assetName . '.sig') {
                $sigUrl = $asset['browser_download_url'] ?? null;
            }
        }

        // No patch asset on this release is the normal case — silently skip.
        if (!is_string($assetUrl) || $assetUrl === '') {
            return null;
        }
        // Patch present but unsigned: refuse (fail-closed).
        if (!is_string($sigUrl) || $sigUrl === '') {
            $this->debugLog('WARNING', 'Patch asset has no .sig sibling — refusing to execute', [
                'asset' => $assetName,
            ]);
            return null;
        }

        $patch = $this->downloadFile($assetUrl);
        if (!($patch['success'] ?? false) || !is_string($patch['content'])) {
            return null;
        }
        $sig = $this->downloadFile($sigUrl);
        if (!($sig['success'] ?? false) || !is_string($sig['content'])) {
            return null;
        }

        // Domain-separated: the signature must have been made for THIS patch
        // file name on THIS release — a plugin or package signature, or a patch
        // signed for another release, never verifies here.
        if (!\App\Support\PluginSignature::verifyPatch($assetName, $version, $patch['content'], trim($sig['content']))) {
            $this->debugLog('ERROR', 'Patch signature verification FAILED — refusing to execute', [
                'asset' => $assetName,
            ]);
            return null;
        }

        $this->debugLog('INFO', 'Patch asset downloaded and Ed25519 signature verified', [
            'asset' => $assetName,
        ]);
        return $patch['content'];
    }

    /**
     * Load a verified patch definition (a PHP file that returns an array) from
     * a signed release asset, writing it to a random temp file, requiring it,
     * and removing it immediately. Returns the array, or null on any failure.
     *
     * @return array<string, mixed>|null
     */
    private function loadVerifiedPatch(string $version, string $assetName): ?array
    {
        $content = $this->fetchSignedReleaseAsset($version, $assetName);
        if ($content === null) {
            return null;
        }

        $tmp = $this->rootPath . '/storage/tmp/' . pathinfo($assetName, PATHINFO_FILENAME)
            . '-' . bin2hex(random_bytes(16)) . '.php';
        if (!is_dir(dirname($tmp))) {
            @mkdir(dirname($tmp), 0775, true);
        }
        if (@file_put_contents($tmp, $content) === false) {
            return null;
        }
        try {
            $definition = require $tmp;
        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Patch file failed to load', ['error' => $e->getMessage()]);
            $definition = null;
        } finally {
            $this->safeUnlink($tmp);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($tmp, true);
            }
        }

        return is_array($definition) ? $definition : null;
    }

    /**
     * Apply the optional pre-update patch (signed `pre-update-patch.php`).
     * Runs BEFORE new files land, against the current version. NON-FATAL.
     *
     * @return array{success: bool, applied: bool, patches: array<int, mixed>, error: string|null}
     */
    public function applyPreUpdatePatch(string $targetVersion): array
    {
        $result = ['success' => true, 'applied' => false, 'patches' => [], 'error' => null];
        try {
            $def = $this->loadVerifiedPatch($targetVersion, 'pre-update-patch.php');
            if ($def === null) {
                return $result;
            }
            // Gate on the source version, when the patch declares targets.
            $targets = $def['target_versions'] ?? null;
            if (is_array($targets) && !in_array($this->getCurrentVersion(), $targets, true)) {
                return $result;
            }
            $applied = [];
            foreach ($def['patches'] ?? [] as $patch) {
                if (is_array($patch) && $this->applySinglePatch($patch)['success']) {
                    $applied[] = $patch['file'] ?? 'unknown';
                }
            }
            $result['patches'] = $applied;
            $result['applied'] = $applied !== [];
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage(); // success stays true — non-fatal
        }
        return $result;
    }

    /**
     * Apply the optional post-install patch (signed `post-install-patch.php`).
     * Runs AFTER the update is complete. NON-FATAL. Supports file
     * search-replace, file deletion (protected-path guarded), and SQL.
     *
     * @return array{success: bool, applied: bool, patches: array<int, mixed>, cleanup: array<int, mixed>, sql: array<int, mixed>, error: string|null}
     */
    public function applyPostInstallPatch(string $targetVersion): array
    {
        $result = ['success' => true, 'applied' => false, 'patches' => [], 'cleanup' => [], 'sql' => [], 'error' => null];
        try {
            $def = $this->loadVerifiedPatch($targetVersion, 'post-install-patch.php');
            if ($def === null) {
                return $result;
            }
            $any = false;

            foreach ($def['patches'] ?? [] as $patch) {
                if (is_array($patch) && $this->applySinglePatch($patch)['success']) {
                    $result['patches'][] = $patch['file'] ?? 'unknown';
                    $any = true;
                }
            }
            foreach ($def['cleanup'] ?? [] as $rel) {
                if (is_string($rel) && $this->cleanupPatchFile($rel)['success']) {
                    $result['cleanup'][] = $rel;
                    $any = true;
                }
            }
            foreach ($def['sql'] ?? [] as $sql) {
                if (is_string($sql) && $this->executePostInstallSql($sql)['success']) {
                    $result['sql'][] = substr($sql, 0, 80);
                    $any = true;
                }
            }
            $result['applied'] = $any;
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
        }
        return $result;
    }

    /**
     * Apply one search-replace patch to a file inside the app root. The search
     * string must occur exactly once (no ambiguous / already-applied edits),
     * and the resolved path must stay within the root.
     *
     * @param array<string, mixed> $patch  Requires file, search, replace
     * @return array{success: bool, error: string|null}
     */
    private function applySinglePatch(array $patch): array
    {
        if (!isset($patch['file'], $patch['search'], $patch['replace'])
            || !is_string($patch['file']) || !is_string($patch['search']) || !is_string($patch['replace'])) {
            return ['success' => false, 'error' => 'Invalid patch definition'];
        }

        $real = realpath($this->rootPath . '/' . $patch['file']);
        $root = realpath($this->rootPath);
        if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'error' => 'Invalid file path'];
        }

        $content = @file_get_contents($real);
        if ($content === false) {
            return ['success' => false, 'error' => 'Cannot read file'];
        }
        $occurrences = substr_count($content, $patch['search']);
        if ($occurrences !== 1) {
            return ['success' => false, 'error' => "Search string not unique ({$occurrences})"];
        }
        $patched = str_replace($patch['search'], $patch['replace'], $content);
        if (@file_put_contents($real, $patched) === false) {
            return ['success' => false, 'error' => 'Cannot write file'];
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($real, true);
        }
        return ['success' => true, 'error' => null];
    }

    /**
     * Delete a file relative to the app root, refusing protected paths and any
     * path escaping the root. Idempotent (missing file = success).
     *
     * @return array{success: bool, error: string|null}
     */
    private function cleanupPatchFile(string $relativePath): array
    {
        $protected = ['.env', 'version.json', 'composer.json', 'public/index.php', 'database/database.sqlite'];
        $base = basename($relativePath);
        foreach ($protected as $p) {
            if ($relativePath === $p || str_starts_with($relativePath, $p . '/') || $base === basename($p)) {
                return ['success' => false, 'error' => 'Cannot delete protected file'];
            }
        }

        $real = realpath($this->rootPath . '/' . $relativePath);
        $root = realpath($this->rootPath);
        if ($real === false) {
            return ['success' => true, 'error' => null]; // already gone
        }
        if ($root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'error' => 'Invalid file path'];
        }
        if (is_file($real) && $this->safeUnlink($real)) {
            return ['success' => true, 'error' => null];
        }
        return ['success' => false, 'error' => 'Cannot delete file'];
    }

    /**
     * Execute a single SQL statement from a post-install patch, refusing a
     * blocklist of catastrophic operations. Runs on whichever engine is
     * active (PDO). Idempotent errors are tolerated.
     *
     * @return array{success: bool, error: string|null}
     */
    private function executePostInstallSql(string $sql): array
    {
        $sql = trim($sql);
        if ($sql === '') {
            return ['success' => true, 'error' => null];
        }
        $dangerous = [
            '/\bDROP\s+DATABASE\b/i',
            '/\bTRUNCATE\s+(?:TABLE\s+)?`?users`?\b/i',
            '/\bDELETE\s+FROM\s+`?users`?(?:\s*;|\s*$|\s+WHERE\s+(?:1|true|1\s*=\s*1)\b)/i',
        ];
        foreach ($dangerous as $p) {
            if (preg_match($p, $sql)) {
                return ['success' => false, 'error' => 'Dangerous SQL blocked'];
            }
        }
        try {
            $this->db->pdo()->exec($sql);
            return ['success' => true, 'error' => null];
        } catch (\PDOException $e) {
            foreach (['/already exists/i', '/duplicate column/i', '/duplicate key/i'] as $p) {
                if (preg_match($p, $e->getMessage())) {
                    return ['success' => true, 'error' => null];
                }
            }
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Parse PHP memory limit string to bytes
     */
    private function parseMemoryLimit(string $limit): int
    {
        $limit = trim($limit);
        $last = strtolower($limit[strlen($limit) - 1]);
        $value = (int) $limit;

        switch ($last) {
            case 'g':
                $value *= 1024 * 1024 * 1024;
                break;
            case 'm':
                $value *= 1024 * 1024;
                break;
            case 'k':
                $value *= 1024;
                break;
        }

        return $value;
    }

    /**
     * Check and remove stale maintenance file
     */
    public static function checkStaleMaintenanceMode(): void
    {
        $maintenanceFile = dirname(__DIR__, 2) . '/storage/.maintenance';

        if (!file_exists($maintenanceFile)) {
            return;
        }

        $content = @file_get_contents($maintenanceFile);
        if ($content === false) {
            return;
        }

        $data = json_decode($content, true);
        if (!is_array($data) || !isset($data['time'])) {
            return;
        }

        $maxAge = 30 * 60;
        if ((time() - $data['time']) > $maxAge) {
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- static method: $maintenanceFile is the constant install-relative path dirname(__DIR__, 2).'/storage/.maintenance', no external input. safeUnlink() is unavailable here (no $this).
            @unlink($maintenanceFile);
            Logger::warning('[Updater] Maintenance mode automatically removed (expired)', [
                'started' => date('Y-m-d H:i:s', $data['time']),
                'age_minutes' => round((time() - $data['time']) / 60)
            ], 'updater');
        }
    }
}
