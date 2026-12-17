<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use RuntimeException;

class Database
{
    private PDO $pdo;
    private ?string $sqliteVersionCache = null;

    public function __construct(
        private readonly ?string $host = null,
        private readonly ?int $port = null,
        private readonly ?string $database = null,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly string $charset = 'utf8mb4',
        private readonly string $collation = 'utf8mb4_unicode_ci',
        private readonly bool $isSqlite = false,
        ?string $pinnedIp = null
    ) {
        if ($this->isSqlite) {
            // SQLite mode
            $dir = dirname((string) $this->database);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $dsn = 'sqlite:' . $this->database;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            $this->pdo = new SqliteConnection($dsn, null, null, $options);
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            // Transactions and direct PDO statements are not retried by
            // SqliteRetry, so they rely on SQLite waiting for the lock itself.
            $this->pdo->exec('PRAGMA busy_timeout = 30000');
            SqliteRetry::run($this->pdo, fn () => $this->pdo->exec('PRAGMA journal_mode = WAL'));
        } else {
            // MySQL mode
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            $this->pdo = self::connectMysql(
                (string) $this->host,
                (int) $this->port,
                (string) $this->database,
                (string) $this->username,
                (string) $this->password,
                $this->charset,
                $options,
                $pinnedIp ?? self::pinnedIpFromEnvironment()
            );
            $this->pdo->exec("SET NAMES '{$this->charset}' COLLATE '{$this->collation}'");
        }
    }

    /**
     * Open a MySQL connection, resolving the host on every call so the site
     * follows a database server that changes address.
     *
     * F019: the address handed to PDO is the one checked here, never the name,
     * so a second DNS answer cannot redirect the connection to a forbidden host.
     *
     * @param array<int, mixed> $options PDO options.
     * @param (callable(string): iterable<string>)|null $resolver Test seam; null uses the system resolver.
     */
    public static function connectMysql(
        string $host,
        int $port,
        ?string $database,
        string $username,
        string $password,
        string $charset = 'utf8mb4',
        array $options = [],
        ?string $pinnedIp = null,
        ?callable $resolver = null
    ): PDO {
        $lastError = null;
        foreach (self::mysqlTargets($host, $pinnedIp, $resolver) as $target) {
            $dsn = sprintf('mysql:host=%s;port=%d;', $target, $port)
                . ($database !== null ? "dbname={$database};" : '')
                . "charset={$charset}";
            try {
                return new PDO($dsn, $username, $password, $options);
            } catch (\PDOException $e) {
                // Only an unreachable address justifies trying the next one.
                if (!in_array((int) $e->getCode(), [2002, 2003, 2005], true)) {
                    throw $e;
                }
                $lastError = $e;
            }
        }
        throw $lastError ?? new \PDOException('Cannot resolve the database host');
    }

    /**
     * Addresses to try for a MySQL host, in order and already checked.
     *
     * $pinnedIp is the DB_HOST_PINNED_IP written by older installers: it is used
     * only when the name does not resolve, and for "localhost", which those
     * installs reach over TCP rather than through the socket.
     *
     * @param (callable(string): iterable<string>)|null $resolver
     * @return \Generator<int, string>
     */
    public static function mysqlTargets(string $host, ?string $pinnedIp = null, ?callable $resolver = null): \Generator
    {
        $host = trim($host, " \t[]");
        if ($pinnedIp !== null
            && (filter_var($pinnedIp, FILTER_VALIDATE_IP) === false || self::isForbiddenAddress($pinnedIp))) {
            $pinnedIp = null;
        }

        if (strcasecmp($host, 'localhost') === 0) {
            yield $pinnedIp !== null && (str_starts_with($pinnedIp, '127.') || $pinnedIp === '::1')
                ? $pinnedIp : 'localhost';
            return;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : ($resolver ?? self::resolveHost(...))($host);
        $usable = false;
        $forbidden = false;
        foreach ($addresses as $address) {
            if (self::isForbiddenAddress($address)) {
                $forbidden = true;
                continue;
            }
            $usable = true;
            yield $address;
        }
        if ($usable) {
            return;
        }
        if ($forbidden) {
            throw new \PDOException('The database host points to a forbidden address');
        }
        if ($pinnedIp === null) {
            throw new \PDOException('Cannot resolve the database host');
        }
        yield $pinnedIp;
    }

    /**
     * Cloud metadata and link-local addresses, in any IPv4 or IPv6 spelling:
     * 169.254.0.0/16, 100.100.100.200, fe80::/10 and the AWS range that holds
     * fd00:ec2::254. Private ranges are normal for a database and stay allowed.
     */
    public static function isForbiddenAddress(string $address): bool
    {
        $packed = @inet_pton(explode('%', $address, 2)[0]);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16) {
            if ((ord($packed[0]) === 0xfe && (ord($packed[1]) & 0xc0) === 0x80)
                || str_starts_with($packed, "\xfd\x00\x0e\xc2")) {
                return true;
            }
            // IPv4 carried inside IPv6: ::ffff:a.b.c.d, ::a.b.c.d, 64:ff9b::a.b.c.d
            $embedded = [
                str_repeat("\0", 10) . "\xff\xff",
                str_repeat("\0", 12),
                "\x00\x64\xff\x9b" . str_repeat("\0", 8),
            ];
            if (!in_array(substr($packed, 0, 12), $embedded, true)) {
                return false;
            }
            $packed = substr($packed, 12);
        }
        return str_starts_with($packed, "\xa9\xfe") || $packed === "\x64\x64\x64\xc8";
    }

    /** @return \Generator<int, string> IPv4 first; IPv6 is looked up only when needed. */
    private static function resolveHost(string $host): \Generator
    {
        foreach (@gethostbynamel($host) ?: [] as $address) {
            yield $address;
        }
        if (function_exists('socket_addrinfo_lookup')) {
            // Unlike dns_get_record() this also honours /etc/hosts.
            $hints = ['ai_family' => AF_INET6, 'ai_socktype' => SOCK_STREAM];
            foreach (@socket_addrinfo_lookup($host, null, $hints) ?: [] as $info) {
                $address = socket_addrinfo_explain($info)['ai_addr']['sin6_addr'] ?? null;
                if (is_string($address)) {
                    yield $address;
                }
            }
        } elseif (function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                if (!empty($record['ipv6'])) {
                    yield (string) $record['ipv6'];
                }
            }
        }
    }

    private static function pinnedIpFromEnvironment(): ?string
    {
        $value = $_ENV['DB_HOST_PINNED_IP'] ?? $_SERVER['DB_HOST_PINNED_IP'] ?? getenv('DB_HOST_PINNED_IP');
        return is_string($value) && $value !== '' ? $value : null;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Stable identity of the configured database (no credentials), for cache
     * keys that must not survive switching to another database.
     */
    public function identity(): string
    {
        return $this->isSqlite
            ? 'sqlite:' . (string) $this->database
            : 'mysql:' . (string) $this->host . ':' . (string) $this->port . '/' . (string) $this->database;
    }

    /**
     * Run $work with a shorter wait for locks held by other connections, then
     * restore the previous one. For optional work that can be tried again later.
     * MySQL waits whole seconds, at least one.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function withLockTimeout(PDO $pdo, int $milliseconds, callable $work): mixed
    {
        [$read, $write, $value] = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? ['PRAGMA busy_timeout', 'PRAGMA busy_timeout = ', max(0, $milliseconds)]
            : ['SELECT @@SESSION.innodb_lock_wait_timeout', 'SET SESSION innodb_lock_wait_timeout = ', max(1, (int) ceil($milliseconds / 1000))];
        $previous = (int) $pdo->query($read)->fetchColumn();
        $pdo->exec($write . min($value, $previous));
        try {
            return $work();
        } finally {
            $pdo->exec($write . $previous);
        }
    }

    /**
     * Execute a query with optional SQL debug logging
     */
    public function query(string $sql, array $params = []): \PDOStatement
    {
        $startTime = microtime(true);

        $stmt = SqliteRetry::run($this->pdo, function () use ($sql, $params): \PDOStatement {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);
            return $statement;
        });

        // Log SQL query if DEBUG_SQL is enabled
        if (function_exists('envv') && filter_var(envv('DEBUG_SQL', false), FILTER_VALIDATE_BOOLEAN)) {
            $duration = microtime(true) - $startTime;
            Logger::sql($sql, $params, $duration);
        }

        return $stmt;
    }

    /**
     * Execute a statement (INSERT, UPDATE, DELETE) with optional SQL debug logging
     */
    public function execute(string $sql, array $params = []): int
    {
        $startTime = microtime(true);

        $stmt = SqliteRetry::run($this->pdo, function () use ($sql, $params): \PDOStatement {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);
            return $statement;
        });
        $rowCount = $stmt->rowCount();

        // Log SQL query if DEBUG_SQL is enabled
        if (function_exists('envv') && filter_var(envv('DEBUG_SQL', false), FILTER_VALIDATE_BOOLEAN)) {
            $duration = microtime(true) - $startTime;
            Logger::sql($sql, $params, $duration);
        }

        return $rowCount;
    }

    public function testConnection(): array
    {
        if ($this->isSqlite) {
            $row = $this->pdo->query('SELECT sqlite_version() AS version')->fetch();
            return [
                'driver' => 'sqlite',
                'version' => $row['version'] ?? null,
                'database' => $this->database,
                'file_size' => file_exists($this->database) ? filesize($this->database) : 0,
            ];
        }
        $row = $this->pdo->query('SELECT VERSION() AS version')->fetch();
        return [
            'driver' => 'mysql',
            'version' => $row['version'] ?? null,
            'database' => $this->database,
            'host' => $this->host,
            'port' => $this->port,
        ];
    }

    public function execSqlFile(string $path): void
    {
        $sql = @file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException("Cannot read SQL file: {$path}");
        }

        if ($this->isSqlite) {
            $this->pdo->exec($sql);
        } else {
            // MySQL: split into individual statements respecting string literals
            // (naive explode on ';' breaks when values contain semicolons)
            $statements = $this->splitSqlStatements($sql);

            foreach ($statements as $statement) {
                $this->pdo->exec($statement);
            }
        }
    }

    public function isSqlite(): bool
    {
        return $this->isSqlite;
    }

    public function sqliteVersion(): string
    {
        if ($this->sqliteVersionCache === null) {
            $this->sqliteVersionCache = $this->pdo->query('SELECT sqlite_version()')->fetchColumn();
        }
        return $this->sqliteVersionCache;
    }

    public function isMySQL(): bool
    {
        return !$this->isSqlite;
    }

    /**
     * Split SQL file content into individual statements, respecting string literals.
     * Unlike explode(';'), this won't break on semicolons inside quoted values.
     *
     * @return string[]
     */
    private function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inLineComment = false;
        $inBlockComment = false;
        $len = strlen($sql);

        for ($i = 0; $i < $len; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            // Handle line comments (-- must be followed by space, control char, or EOF per MySQL rules)
            if (!$inSingleQuote && !$inDoubleQuote && !$inBlockComment && $char === '-' && $next === '-') {
                $after = $i + 2 < $len ? $sql[$i + 2] : '';
                if (in_array($after, [' ', "\t", "\r", "\n", ''], true)) {
                    $inLineComment = true;
                    continue;
                }
            }
            if ($inLineComment) {
                if ($char === "\n") {
                    $inLineComment = false;
                    $current .= "\n";
                }
                continue;
            }

            // Handle block comments
            if (!$inSingleQuote && !$inDoubleQuote && !$inBlockComment && $char === '/' && $next === '*') {
                $inBlockComment = true;
                $i++; // skip *
                continue;
            }
            if ($inBlockComment) {
                if ($char === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++; // skip /
                }
                continue;
            }

            // Handle backslash escapes inside quoted strings
            if (($inSingleQuote || $inDoubleQuote) && $char === '\\') {
                $current .= $char . $next;
                $i++;
                continue;
            }

            // Handle single-quoted strings (with escaped quotes). The earlier
            // `if ($inBlockComment) continue;` / `if ($inLineComment) continue;`
            // branches already short-circuit those modes, so here we only need
            // to check the double-quote context.
            if ($char === "'" && !$inDoubleQuote) {
                if ($inSingleQuote) {
                    // Check for escaped quote ('')
                    if ($next === "'") {
                        $current .= "''";
                        $i++;
                        continue;
                    }
                    $inSingleQuote = false;
                } else {
                    $inSingleQuote = true;
                }
                $current .= $char;
                continue;
            }

            // Handle double-quoted strings — same rationale as single-quoted above.
            if ($char === '"' && !$inSingleQuote) {
                $inDoubleQuote = !$inDoubleQuote;
                $current .= $char;
                continue;
            }

            // Semicolon outside of quotes = statement delimiter
            if ($char === ';' && !$inSingleQuote && !$inDoubleQuote) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
                continue;
            }

            $current .= $char;
        }

        // Last statement (may not end with ;)
        $trimmed = trim($current);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    // Helper for cross-database ORDER BY with NULL handling
    public function orderByNullsLast(string $column): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $column)) {
            throw new \InvalidArgumentException('Invalid column name');
        }
        if ($this->isSqlite) {
            return "CASE WHEN {$column} IS NULL THEN 1 ELSE 0 END, {$column}";
        }
        return "{$column} IS NULL, {$column}";
    }

    // Helper keyword for portable INSERT IGNORE
    public function insertIgnoreKeyword(): string
    {
        return $this->isSqlite ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    }

    // Helper for portable current timestamp in SQL
    public function nowExpression(): string
    {
        return $this->isSqlite ? "datetime('now')" : 'NOW()';
    }

    // Helper for portable date/time interval subtraction
    public function dateSubExpression(string $interval, int $value): string
    {
        if ($this->isSqlite) {
            // SQLite doesn't support 'weeks' modifier — convert to days
            $sqliteInterval = strtolower($interval);
            if ($sqliteInterval === 'weeks' || $sqliteInterval === 'week') {
                $value *= 7;
                $sqliteInterval = 'days';
            }
            return "datetime('now', '-{$value} {$sqliteInterval}')";
        }
        $mysqlInterval = match (strtolower($interval)) {
            'hours', 'hour' => 'HOUR',
            'days', 'day' => 'DAY',
            'minutes', 'minute' => 'MINUTE',
            'seconds', 'second' => 'SECOND',
            'weeks', 'week' => 'WEEK',
            'months', 'month' => 'MONTH',
            'years', 'year' => 'YEAR',
            default => throw new \InvalidArgumentException("Unsupported interval: {$interval}"),
        };
        return "DATE_SUB(NOW(), INTERVAL {$value} {$mysqlInterval})";
    }

    // Helper for portable year extraction from date column
    public function yearExpression(string $column): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $column)) {
            throw new \InvalidArgumentException('Invalid column name');
        }
        return $this->isSqlite ? "strftime('%Y', {$column})" : "YEAR({$column})";
    }

    // Helper for INSERT OR REPLACE / REPLACE INTO
    public function replaceKeyword(): string
    {
        return $this->isSqlite ? 'INSERT OR REPLACE' : 'REPLACE';
    }

    // Helper for portable current date (without time)
    public function currentDateExpression(): string
    {
        return $this->isSqlite ? "DATE('now')" : 'CURDATE()';
    }

    /**
     * Portable date formatting.
     * Supported portable specifiers: %Y, %m, %d, %H, %M (minutes), %S.
     * %W (week number) is translated to MySQL %u (Monday-based, 00-53).
     * For ISO week numbering, use db-specific expressions directly.
     */
    public function dateFormatExpression(string $column, string $format): string
    {
        if (preg_match('/[\'";]/', $format)) {
            throw new \InvalidArgumentException('Invalid characters in date format');
        }
        // M14: Validate column name to prevent SQL injection
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $column)) {
            throw new \InvalidArgumentException('Invalid column name');
        }
        if ($this->isSqlite) {
            return "strftime('{$format}', {$column})";
        }
        // Translate SQLite format specifiers to MySQL equivalents
        // %W (week number) → %u, %M (minutes) → %i (MySQL %M = month name)
        $mysqlFormat = str_replace(['%W', '%M'], ['%u', '%i'], $format);
        return "DATE_FORMAT({$column}, '{$mysqlFormat}')";
    }
}
