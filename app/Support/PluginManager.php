<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Plugin Manager - Sistema di gestione plugin e hooks per Cimaise
 *
 * Permette di registrare hooks e eseguire callbacks dei plugin in punti strategici dell'applicazione.
 * Supporta priorità, passaggio dati, filtri e azioni.
 */
class PluginManager
{
    private static ?self $instance = null;

    /**
     * Hooks registrati
     * @var array<string, array<array{callback: callable, priority: int, plugin: string}>>
     */
    private array $hooks = [];

    /**
     * Plugin caricati
     * @var array<string, array{name: string, version: string, enabled: bool, path: string, description: string, author: string}>
     */
    private array $plugins = [];

    /**
     * Cache risultati filtri
     * @var array<string, mixed>
     */
    private array $filterCache = [];

    /**
     * In-memory cache of plugin statuses, loaded once per request.
     * Avoids one DB query per plugin during loadPlugins().
     * @var array<string, array{is_installed: bool, is_active: bool, installed_at: string|null, version: string|null}>|null
     */
    private ?array $statusCache = null;

    /**
     * Database connection
     */
    private ?Database $db = null;

    private function __construct()
    {
        // Singleton pattern
    }

    public static function getInstance(): self
    {
        if (!self::$instance instanceof \App\Support\PluginManager) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Imposta la connessione al database
     */
    public function setDatabase(Database $db): void
    {
        $this->db = $db;

        // The table ships with the schema; the CREATE TABLE IF NOT EXISTS is
        // only a safety net for old installs, so run it once a day per install
        // instead of on every request.
        $cache = QueryCache::getInstance();
        $flag = self::tableFlagKey($db);
        if ($cache->get($flag) !== true) {
            if ($this->ensurePluginTable()) {
                $cache->set($flag, true, 86400);
            }
        }
    }

    private static function tableFlagKey(Database $db): string
    {
        return 'plugin_status_table_' . md5(dirname(__DIR__, 2) . '|' . $db->identity());
    }

    /**
     * Verifica e crea la tabella plugin se non esiste
     */
    private function ensurePluginTable(): bool
    {
        if (!$this->db) {
            return false;
        }

        try {
            if ($this->db->isSqlite()) {
                $sql = "CREATE TABLE IF NOT EXISTS plugin_status (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    slug TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    version TEXT NOT NULL,
                    description TEXT,
                    author TEXT,
                    path TEXT NOT NULL,
                    is_active INTEGER DEFAULT 1,
                    is_installed INTEGER DEFAULT 1,
                    installed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                )";
                $this->db->pdo()->exec($sql);
                $this->db->pdo()->exec("CREATE INDEX IF NOT EXISTS idx_plugin_status_active ON plugin_status(is_active)");
            } else {
                $sql = "CREATE TABLE IF NOT EXISTS plugin_status (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    slug VARCHAR(190) NOT NULL,
                    name VARCHAR(190) NOT NULL,
                    version VARCHAR(50) NOT NULL,
                    description TEXT NULL,
                    author VARCHAR(120) NULL,
                    path VARCHAR(255) NOT NULL,
                    is_active TINYINT(1) DEFAULT 1,
                    is_installed TINYINT(1) DEFAULT 1,
                    installed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY idx_plugin_status_slug (slug),
                    KEY idx_plugin_status_active (is_active)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
                $this->db->pdo()->exec($sql);
            }
            return true;
        } catch (\Throwable $e) {
            Logger::error('PluginManager: Error creating plugin_status table', ['error' => $e->getMessage()], 'plugin');
            return false;
        }
    }

    /**
     * Registra un plugin
     */
    public function registerPlugin(string $name, string $version, string $path, array $metadata = []): void
    {
        $slug = basename($path);

        $this->plugins[$slug] = [
            'slug' => $slug,
            'name' => $name,
            'version' => $version,
            'enabled' => true,
            'path' => $path,
            'description' => $metadata['description'] ?? '',
            'author' => $metadata['author'] ?? ''
        ];
    }

    /**
     * Registra un hook (action o filter)
     *
     * @param string $hookName Nome dell'hook
     * @param callable $callback Funzione da eseguire
     * @param int $priority Priorità (default 10, più basso = eseguito prima)
     * @param string $plugin Nome del plugin che registra l'hook
     */
    public function addHook(string $hookName, callable $callback, int $priority = 10, string $plugin = 'core'): void
    {
        if (!isset($this->hooks[$hookName])) {
            $this->hooks[$hookName] = [];
        }

        $this->hooks[$hookName][] = [
            'callback' => $callback,
            'priority' => $priority,
            'plugin' => $plugin
        ];
        $this->filterCache = [];

        // Ordina per priorità
        usort($this->hooks[$hookName], fn ($a, $b) => $a['priority'] <=> $b['priority']);
    }

    /**
     * Alias per addHook - per actions (senza valore di ritorno)
     */
    public function addAction(string $actionName, callable $callback, int $priority = 10, string $plugin = 'core'): void
    {
        $this->addHook($actionName, $callback, $priority, $plugin);
    }

    /**
     * Alias per addHook - per filters (con valore di ritorno)
     */
    public function addFilter(string $filterName, callable $callback, int $priority = 10, string $plugin = 'core'): void
    {
        $this->addHook($filterName, $callback, $priority, $plugin);
    }

    /**
     * Esegue un'azione (hook senza valore di ritorno)
     *
     * @param string $actionName Nome dell'action
     * @param mixed ...$args Argomenti da passare ai callback
     */
    public function doAction(string $actionName, ...$args): void
    {
        if (!isset($this->hooks[$actionName])) {
            return;
        }

        foreach ($this->hooks[$actionName] as $hook) {
            try {
                call_user_func_array($hook['callback'], $args);
            } catch (\Throwable $e) {
                Logger::error("PluginManager: Error in hook '{$actionName}'", ['error' => $e->getMessage(), 'plugin' => $hook['plugin']], 'plugin');
            }
        }
    }

    /**
     * Applica un filtro (hook con valore di ritorno)
     *
     * @param string $filterName Nome del filter
     * @param mixed $value Valore da filtrare
     * @param mixed ...$args Argomenti aggiuntivi
     * @return mixed Valore filtrato
     */
    public function applyFilter(string $filterName, $value, ...$args): mixed
    {
        if (!isset($this->hooks[$filterName])) {
            return $value;
        }

        // Closures, PDO handles, requests... cannot be serialized: those calls
        // simply run without the cache.
        try {
            $cacheKey = $filterName . '_' . serialize([$value, ...$args]);
        } catch (\Throwable) {
            $cacheKey = null;
        }
        if ($cacheKey !== null && array_key_exists($cacheKey, $this->filterCache)) {
            return $this->filterCache[$cacheKey];
        }

        $filteredValue = $value;

        foreach ($this->hooks[$filterName] as $hook) {
            try {
                $filteredValue = call_user_func_array($hook['callback'], [$filteredValue, ...$args]);
            } catch (\Throwable $e) {
                Logger::error("PluginManager: Error in filter '{$filterName}'", ['error' => $e->getMessage(), 'plugin' => $hook['plugin']], 'plugin');
            }
        }

        if ($cacheKey !== null) {
            $this->filterCache[$cacheKey] = $filteredValue;
        }

        return $filteredValue;
    }

    /**
     * Rimuove un hook
     */
    public function removeHook(string $hookName, callable $callback): bool
    {
        if (!isset($this->hooks[$hookName])) {
            return false;
        }

        foreach ($this->hooks[$hookName] as $index => $hook) {
            if ($hook['callback'] === $callback) {
                unset($this->hooks[$hookName][$index]);
                $this->hooks[$hookName] = array_values($this->hooks[$hookName]);
                $this->filterCache = [];
                return true;
            }
        }

        return false;
    }

    /**
     * Verifica se un hook è stato registrato
     */
    public function hasHook(string $hookName): bool
    {
        return isset($this->hooks[$hookName]) && count($this->hooks[$hookName]) > 0;
    }

    /**
     * Ottiene tutti gli hooks registrati per un nome
     */
    public function getHooks(string $hookName): array
    {
        return $this->hooks[$hookName] ?? [];
    }

    /**
     * Ottiene tutti i plugin registrati
     */
    public function getPlugins(): array
    {
        return $this->plugins;
    }

    /**
     * Abilita/disabilita un plugin
     */
    public function togglePlugin(string $pluginName, bool $enabled): void
    {
        if (isset($this->plugins[$pluginName])) {
            $this->plugins[$pluginName]['enabled'] = $enabled;
        }
    }

    /**
     * Carica tutti i plugin dalla directory plugins/ (solo quelli attivi)
     */
    public function loadPlugins(string $pluginsDir): void
    {
        if (!is_dir($pluginsDir)) {
            return;
        }

        // Prime the status cache with one bulk SELECT, so the per-plugin loop
        // below resolves install/active state from memory (was N queries × 2).
        $this->primeStatusCache();

        $plugins = glob($pluginsDir . '/*', GLOB_ONLYDIR);

        foreach ($plugins as $pluginPath) {
            $pluginFile = $pluginPath . '/plugin.php';

            if (file_exists($pluginFile)) {
                $slug = basename($pluginPath);

                // Leggi metadata plugin
                $metadata = $this->parsePluginMetadata($pluginFile);

                // Auto-install plugin if not in database yet
                if ($this->db) {
                    $status = $this->getPluginStatus($slug);
                    if ($status === null) {
                        // Plugin exists in filesystem but not in database - auto-install it
                        $installResult = $this->installPlugin($slug, $pluginsDir);
                        if (!$installResult['success']) {
                            Logger::error("PluginManager: Auto-install failed for plugin", ['slug' => $slug, 'error' => $installResult['message']], 'plugin');
                            continue;
                        }
                        Logger::info("PluginManager: Auto-installed plugin", ['slug' => $slug], 'plugin');
                    }

                    // Verifica se il plugin è attivo nel database
                    if (!$this->isPluginActive($slug)) {
                        continue; // Skip plugin non attivi
                    }
                }

                $this->registerPlugin(
                    $metadata['name'] ?? $slug,
                    $metadata['version'] ?? '1.0.0',
                    $pluginPath,
                    $metadata
                );

                // Carica il plugin
                try {
                    require_once $pluginFile;
                } catch (\Throwable $e) {
                    Logger::error("PluginManager: Error loading plugin", ['slug' => $slug, 'error' => $e->getMessage()], 'plugin');
                }
            }
        }
    }

    /**
     * Estrae metadata da commento header del file plugin
     *
     * @return array<string, string>
     */
    private function parsePluginMetadata(string $file): array
    {
        $content = (string) @file_get_contents($file);
        $metadata = [];

        // Cerca header comment block
        if (preg_match('|Plugin Name:(.*)$|mi', $content, $match)) {
            $metadata['name'] = trim($match[1]);
        }
        if (preg_match('|Version:(.*)$|mi', $content, $match)) {
            $metadata['version'] = trim($match[1]);
        }
        if (preg_match('|Description:(.*)$|mi', $content, $match)) {
            $metadata['description'] = trim($match[1]);
        }
        if (preg_match('|Author:(.*)$|mi', $content, $match)) {
            $metadata['author'] = trim($match[1]);
        }

        return $metadata;
    }

    /**
     * Pulisce la cache dei filtri
     */
    public function clearFilterCache(): void
    {
        $this->filterCache = [];
    }

    /**
     * Ottiene tutti i plugin disponibili nella directory (installati e non)
     */
    public function getAllAvailablePlugins(string $pluginsDir): array
    {
        $available = [];

        if (!is_dir($pluginsDir)) {
            return $available;
        }

        $plugins = glob($pluginsDir . '/*', GLOB_ONLYDIR);

        foreach ($plugins as $pluginPath) {
            $pluginFile = $pluginPath . '/plugin.php';

            if (file_exists($pluginFile)) {
                $slug = basename($pluginPath);
                $metadata = $this->parsePluginMetadata($pluginFile);

                // Get status from database
                $dbStatus = $this->getPluginStatus($slug);

                $available[$slug] = [
                    'slug' => $slug,
                    'name' => $metadata['name'] ?? $slug,
                    'version' => $metadata['version'] ?? '1.0.0',
                    'description' => $metadata['description'] ?? '',
                    'author' => $metadata['author'] ?? '',
                    'path' => $pluginPath,
                    'is_installed' => $dbStatus['is_installed'] ?? false,
                    'is_active' => $dbStatus['is_active'] ?? false,
                    'installed_at' => $dbStatus['installed_at'] ?? null,
                ];
            }
        }

        return $available;
    }

    /**
     * Ottiene lo stato di un plugin dal database
     */
    public function getPluginStatus(string $slug): ?array
    {
        if (!$this->db) {
            return null;
        }

        // Serve from primed cache when available (loadPlugins primes it once per request).
        // Cache miss = not in plugin_status table; an explicit null entry distinguishes
        // "queried, absent" from "never queried".
        if ($this->statusCache !== null) {
            return $this->statusCache[$slug] ?? null;
        }

        try {
            $stmt = $this->db->pdo()->prepare('SELECT * FROM plugin_status WHERE slug = ?');
            $stmt->execute([$slug]);
            $result = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($result) {
                return [
                    'is_installed' => (bool)$result['is_installed'],
                    'is_active' => (bool)$result['is_active'],
                    'installed_at' => $result['installed_at'],
                    'version' => $result['version']
                ];
            }
        } catch (\Throwable $e) {
            Logger::warning('PluginManager: Error getting plugin status', ['error' => $e->getMessage()], 'plugin');
        }

        return null;
    }

    /**
     * Load all plugin statuses into memory with a single SELECT.
     * Idempotent: subsequent calls reuse the cached array.
     */
    private function primeStatusCache(): void
    {
        if ($this->statusCache !== null || !$this->db) {
            return;
        }

        $this->statusCache = [];
        try {
            $stmt = $this->db->pdo()->query('SELECT slug, is_installed, is_active, installed_at, version FROM plugin_status');
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $this->statusCache[$row['slug']] = [
                    'is_installed' => (bool)$row['is_installed'],
                    'is_active' => (bool)$row['is_active'],
                    'installed_at' => $row['installed_at'],
                    'version' => $row['version'],
                ];
            }
        } catch (\Throwable $e) {
            // Table may not exist yet (fresh install, or a database restored in
            // place after the daily "table exists" flag was cached): create it
            // now and forget the flag. $statusCache stays an empty array so we
            // don't keep retrying within this request.
            Logger::warning('PluginManager: Failed to prime plugin status cache', ['error' => $e->getMessage()], 'plugin');
            QueryCache::getInstance()->forget(self::tableFlagKey($this->db));
            $this->ensurePluginTable();
        }
    }

    /**
     * Invalidate the in-memory status cache after a write
     * (install/uninstall/activate/deactivate) so subsequent reads pick up the change.
     */
    private function invalidateStatusCache(): void
    {
        $this->statusCache = null;
    }

    /**
     * Cached pages keep the templates and filter results of the plugins that
     * were active when they were built, and may name a file that is now gone.
     */
    private function clearPageCache(): void
    {
        if ($this->db === null) {
            return;
        }
        try {
            (new \App\Services\PageCacheService(new \App\Services\SettingsService($this->db), $this->db))->clearAll();
        } catch (\Throwable $e) {
            Logger::warning('PluginManager: page cache not cleared', ['error' => $e->getMessage()], 'plugin');
        }
    }

    /**
     * Verifica se un plugin è attivo
     */
    public function isPluginActive(string $slug): bool
    {
        if (!$this->db) {
            return true; // Se non c'è DB, carica tutti i plugin
        }

        $status = $this->getPluginStatus($slug);
        return $status && $status['is_active'] && $status['is_installed'];
    }

    /**
     * Installa un plugin
     */
    public function installPlugin(string $slug, string $pluginsDir): array
    {
        if (!$this->db) {
            return ['success' => false, 'message' => 'Database not available'];
        }

        // Confine the slug to a single plugin directory name — no path traversal.
        $slug = basename($slug);
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
            return ['success' => false, 'message' => 'Invalid plugin slug'];
        }

        $pluginPath = $pluginsDir . '/' . $slug;
        $pluginFile = $pluginPath . '/plugin.php';

        if (!file_exists($pluginFile)) {
            return ['success' => false, 'message' => 'Plugin not found'];
        }

        try {
            // Read metadata
            $metadata = $this->parsePluginMetadata($pluginFile);

            // Check if already installed
            $existing = $this->getPluginStatus($slug);

            if ($existing && $existing['is_installed']) {
                return ['success' => false, 'message' => 'Plugin already installed'];
            }

            // Execute install hook if present
            $installHook = $pluginPath . '/install.php';
            if (file_exists($installHook)) {
                $installer = require $installHook;
                if (is_callable($installer)) {
                    $installResult = $installer($this->db);
                    if (isset($installResult['success']) && !$installResult['success']) {
                        return $installResult;
                    }
                }
            }

            // Save to database (MySQL compatible)
            $replaceKw = $this->db->replaceKeyword();
            $nowExpr = $this->db->nowExpression();
            $stmt = $this->db->pdo()->prepare("
                {$replaceKw} INTO plugin_status
                (slug, name, version, description, author, path, is_active, is_installed, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, 1, 1, {$nowExpr})
            ");

            $stmt->execute([
                $slug,
                $metadata['name'] ?? $slug,
                $metadata['version'] ?? '1.0.0',
                $metadata['description'] ?? '',
                $metadata['author'] ?? '',
                $pluginPath
            ]);

            $this->invalidateStatusCache();
            return ['success' => true, 'message' => 'Plugin installed successfully'];
        } catch (\Throwable $e) {
            Logger::error('PluginManager: Error installing plugin', ['slug' => $slug, 'error' => $e->getMessage()], 'plugin');
            return ['success' => false, 'message' => 'Error during installation: ' . $e->getMessage()];
        }
    }

    /**
     * Put an uploaded package in place: a new plugin, or a newer version of the
     * one on disk. 'from' is null for a new plugin, which the loader registers
     * on the next request.
     *
     * The caller has already verified the signature of the package.
     *
     * @return array<string, mixed>
     */
    public function deployPackage(string $slug, string $packageDir, string $pluginsDir): array
    {
        return $this->withPluginLock($slug, $pluginsDir, function () use ($slug, $packageDir, $pluginsDir): array {
            if (is_dir($pluginsDir . '/' . $slug)) {
                return $this->replaceFiles($slug, $packageDir, $pluginsDir);
            }
            PluginPackage::deploy($packageDir, $pluginsDir, $slug);
            $to = $this->parsePluginMetadata($packageDir . '/plugin.php')['version'] ?? '0';
            return ['success' => true, 'from' => null, 'to' => $to, 'message' => 'Plugin files installed'];
        });
    }

    /**
     * Replace the files of a plugin already on disk with a newer package. Data,
     * settings and the active/inactive state are kept.
     *
     * The caller has already verified the signature of the package.
     *
     * @return array<string, mixed>
     */
    public function updatePlugin(string $slug, string $packageDir, string $pluginsDir): array
    {
        return $this->withPluginLock($slug, $pluginsDir, fn (): array => $this->replaceFiles($slug, $packageDir, $pluginsDir));
    }

    /**
     * @param callable(): array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function withPluginLock(string $slug, string $pluginsDir, callable $operation): array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/iD', $slug)) {
            return ['success' => false, 'message' => 'Invalid plugin slug'];
        }
        $lock = null;
        try {
            $lock = PluginPackage::lock($pluginsDir, $slug);
            return $operation();
        } catch (\Throwable $e) {
            Logger::error('PluginManager: Error changing plugin files', ['slug' => $slug, 'error' => $e->getMessage()], 'plugin');
            return ['success' => false, 'message' => 'Error during update: ' . $e->getMessage()];
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }
    }

    /**
     * The version is compared under the lock, or a slower upload of an older
     * package could replace a newer one that was installed meanwhile.
     *
     * @return array<string, mixed>
     */
    private function replaceFiles(string $slug, string $packageDir, string $pluginsDir): array
    {
        $from = $this->parsePluginMetadata($pluginsDir . '/' . $slug . '/plugin.php')['version'] ?? '0';
        $to = $this->parsePluginMetadata($packageDir . '/plugin.php')['version'] ?? '0';
        if (version_compare($to, $from, '<=')) {
            return ['success' => false, 'reason' => 'not_newer', 'from' => $from, 'to' => $to, 'message' => 'Not a newer version'];
        }

        PluginPackage::deploy($packageDir, $pluginsDir, $slug, function () use ($slug, $packageDir, $to): void {
            if ($this->db) {
                $metadata = $this->parsePluginMetadata($packageDir . '/plugin.php');
                $this->db->execute(
                    'UPDATE plugin_status SET name = ?, version = ?, description = ?, author = ?, updated_at = CURRENT_TIMESTAMP WHERE slug = ?',
                    [$metadata['name'] ?? $slug, $to, $metadata['description'] ?? '', $metadata['author'] ?? '', $slug]
                );
            }
        });
        $this->invalidateStatusCache();
        TwigCache::clear(dirname($pluginsDir));
        $this->clearPageCache();

        return ['success' => true, 'from' => $from, 'to' => $to, 'message' => 'Plugin updated successfully'];
    }

    /**
     * Uninstall a plugin
     */
    public function uninstallPlugin(string $slug, string $pluginsDir): array
    {
        if (!$this->db) {
            return ['success' => false, 'message' => 'Database not available'];
        }

        // Confine the slug to a single plugin directory name — no path traversal.
        $slug = basename($slug);
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
            return ['success' => false, 'message' => 'Invalid plugin slug'];
        }

        $lock = null;
        try {
            $pluginPath = $pluginsDir . '/' . $slug;
            // The hook deletes uploaded files, which an update copies.
            $lock = PluginPackage::lock($pluginsDir, $slug);

            // Execute uninstall hook if present. Like install.php it is either
            // a plain script or returns a callable taking the database.
            $uninstallHook = $pluginPath . '/uninstall.php';
            if (file_exists($uninstallHook)) {
                $uninstaller = require $uninstallHook;
                if (is_callable($uninstaller)) {
                    $uninstallResult = $uninstaller($this->db);
                    if (isset($uninstallResult['success']) && !$uninstallResult['success']) {
                        // Data left behind: keep the plugin installed so the
                        // admin sees the error and can try again.
                        return $uninstallResult;
                    }
                }
                // The hook deletes its settings with SQL.
                (new \App\Services\SettingsService($this->db))->clearCache();
                \App\Services\TwigGlobalsCache::invalidate();
            }

            // Keep a tombstone instead of deleting the row: loadPlugins()
            // auto-installs (and activates) any on-disk plugin WITHOUT a row,
            // so a DELETE here would silently re-enable the plugin on the next
            // request. installPlugin() reinstalls over the tombstone.
            $stmt = $this->db->pdo()->prepare('UPDATE plugin_status SET is_installed = 0, is_active = 0, updated_at = CURRENT_TIMESTAMP WHERE slug = ?');
            $stmt->execute([$slug]);

            $this->invalidateStatusCache();
            $this->clearPageCache();
            return ['success' => true, 'message' => 'Plugin uninstalled successfully'];
        } catch (\Throwable $e) {
            Logger::error('PluginManager: Error uninstalling plugin', ['slug' => $slug, 'error' => $e->getMessage()], 'plugin');
            return ['success' => false, 'message' => 'Error during uninstallation: ' . $e->getMessage()];
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }
    }

    /**
     * Activate a plugin
     */
    public function activatePlugin(string $slug): array
    {
        if (!$this->db) {
            return ['success' => false, 'message' => 'Database not available'];
        }

        try {
            $status = $this->getPluginStatus($slug);

            if (!$status || !$status['is_installed']) {
                return ['success' => false, 'message' => 'Plugin not installed'];
            }

            $stmt = $this->db->pdo()->prepare('
                UPDATE plugin_status
                SET is_active = 1, updated_at = CURRENT_TIMESTAMP
                WHERE slug = ?
            ');
            $stmt->execute([$slug]);

            $this->invalidateStatusCache();
            $this->clearPageCache();
            return ['success' => true, 'message' => 'Plugin activated successfully'];
        } catch (\Throwable $e) {
            Logger::error('PluginManager: Error activating plugin', ['slug' => $slug, 'error' => $e->getMessage()], 'plugin');
            return ['success' => false, 'message' => 'Error during activation: ' . $e->getMessage()];
        }
    }

    /**
     * Deactivate a plugin
     */
    public function deactivatePlugin(string $slug, string $pluginsDir = ''): array
    {
        if (!$this->db) {
            return ['success' => false, 'message' => 'Database not available'];
        }

        // Confine the slug to a single plugin directory name — no path traversal
        // into an arbitrary deactivate.php: reject anything that is not already
        // a bare directory name.
        if ($slug !== basename($slug) || !preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
            return ['success' => false, 'message' => 'Invalid plugin slug'];
        }

        try {
            // Execute deactivate hook if present
            if ($pluginsDir) {
                $deactivateHook = $pluginsDir . '/' . $slug . '/deactivate.php';
                if (file_exists($deactivateHook)) {
                    require $deactivateHook;
                }
            }

            $stmt = $this->db->pdo()->prepare('
                UPDATE plugin_status
                SET is_active = 0, updated_at = CURRENT_TIMESTAMP
                WHERE slug = ?
            ');
            $stmt->execute([$slug]);

            $this->invalidateStatusCache();
            $this->clearPageCache();
            return ['success' => true, 'message' => 'Plugin deactivated successfully'];
        } catch (\Throwable $e) {
            Logger::error('PluginManager: Error deactivating plugin', ['slug' => $slug, 'error' => $e->getMessage()], 'plugin');
            return ['success' => false, 'message' => 'Error during deactivation: ' . $e->getMessage()];
        }
    }

    /**
     * Get all installed plugins
     */
    public function getInstalledPlugins(): array
    {
        if (!$this->db) {
            return [];
        }

        try {
            $stmt = $this->db->pdo()->query('
                SELECT * FROM plugin_status
                WHERE is_installed = 1
                ORDER BY name
            ');
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Logger::warning('PluginManager: Error getting installed plugins', ['error' => $e->getMessage()], 'plugin');
            return [];
        }
    }

    /**
     * Debug: Ottiene statistiche hooks
     */
    public function getStats(): array
    {
        $totalHooks = count($this->hooks);
        $totalCallbacks = array_sum(array_map(count(...), $this->hooks));

        return [
            'total_hooks' => $totalHooks,
            'total_callbacks' => $totalCallbacks,
            'hooks_list' => array_keys($this->hooks),
            'plugins_count' => count($this->plugins),
            'cache_entries' => count($this->filterCache)
        ];
    }
}
