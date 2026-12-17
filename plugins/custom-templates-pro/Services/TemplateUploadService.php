<?php
declare(strict_types=1);

namespace CustomTemplatesPro\Services;

use App\Support\Database;
use ZipArchive;
use CustomTemplatesPro\Services\PluginTranslationService;

class TemplateUploadService
{
    private string $pluginDir;

    public function __construct(
        private Database $db,
        private TemplateValidationService $validator,
        private PluginTranslationService $translator
    ) {
        $this->pluginDir = dirname(__DIR__);
    }

    private function t(string $key, array $params = []): string
    {
        return (string) $this->translator->get($key, $params);
    }

    /**
     * Processa upload di un template ZIP (singolo o multiplo)
     */
    public function processUpload(array $uploadedFile, string $type): array
    {
        // Verifica errori upload
        if ($uploadedFile['error'] !== UPLOAD_ERR_OK) {
            return [
                'success' => false,
                'error' => $this->getUploadErrorMessage($uploadedFile['error'])
            ];
        }

        $tmpPath = $uploadedFile['tmp_name'];

        // Validazione ZIP base
        if (!$this->validator->validateZip($tmpPath, $type)) {
            return [
                'success' => false,
                'error' => $this->validator->getFirstError()
            ];
        }

        // Controlla se è un ZIP multi-template
        $templateFolders = $this->detectTemplateFolders($tmpPath);

        if (count($templateFolders) > 1) {
            // Multi-template ZIP
            return $this->processMultiTemplateZip($tmpPath, $type, $templateFolders);
        }

        if (count($templateFolders) === 1 && $templateFolders[0] !== '') {
            return $this->processSingleTemplateFromFolder($tmpPath, $type, $templateFolders[0]);
        }

        // Single template ZIP (comportamento originale)
        return $this->processSingleTemplate($tmpPath, $type);
    }

    /**
     * Rileva le cartelle template nel ZIP
     * Cerca cartelle che contengono metadata.json
     */
    private function detectTemplateFolders(string $zipPath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return [];
        }

        $folders = [];
        $hasRootMetadata = false;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            // metadata.json alla root = singolo template
            if ($name === 'metadata.json') {
                $hasRootMetadata = true;
                break;
            }

            // metadata.json in una sottocartella
            if (preg_match('#^([^/]+)/metadata\.json$#', $name, $matches)) {
                $folders[] = $matches[1];
            }
        }

        $zip->close();

        // Se c'è metadata alla root, è un singolo template
        if ($hasRootMetadata) {
            return [''];
        }

        return $folders;
    }

    /**
     * Processa ZIP con template multipli
     */
    private function processMultiTemplateZip(string $zipPath, string $type, array $folders): array
    {
        $results = [
            'success' => true,
            'templates' => [],
            'errors' => [],
            'total' => count($folders),
            'installed' => 0
        ];

        // Estrai ZIP in una directory temporanea
        $tempDir = sys_get_temp_dir() . '/ctp_multi_' . bin2hex(random_bytes(16));
        if (!mkdir($tempDir, 0700, true)) {
            return ['success' => false, 'error' => $this->t('ctp.upload.error_temp_dir')];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            rmdir($tempDir);
            return ['success' => false, 'error' => $this->t('ctp.upload.error_open_zip')];
        }
        if ($this->zipHasUnsafeEntries($zip)) {
            $zip->close();
            $this->cleanup($tempDir);
            return ['success' => false, 'error' => $this->t('ctp.upload.error_unsafe_zip')];
        }
        $zip->extractTo($tempDir);
        $zip->close();

        // Processa ogni cartella template
        foreach ($folders as $folder) {
            $folderPath = $tempDir . '/' . $folder;
            $metadataPath = $folderPath . '/metadata.json';

            if (!file_exists($metadataPath)) {
                $results['errors'][] = $this->t('ctp.upload.error_metadata_not_found', ['folder' => $folder]);
                continue;
            }

            // Same checks as a single-template ZIP: validateZip() only looks
            // at the first folder's metadata.
            $this->validator->errors = [];
            $metadataJson = (string) file_get_contents($metadataPath);
            if (!$this->validator->validateMetadata($metadataJson, $type)) {
                $results['errors'][] = $this->t('ctp.upload.error_validation_failed', [
                    'slug' => $folder,
                    'error' => $this->validator->getFirstError()
                ]);
                continue;
            }
            $metadata = (array) json_decode($metadataJson, true);

            // Verifica slug univoco
            if ($this->slugExists($metadata['slug'])) {
                $results['errors'][] = $this->t('ctp.upload.error_slug_exists_skip', ['slug' => $metadata['slug']]);
                continue;
            }

            // Valida contenuti prima che raggiungano la directory servita
            if (!$this->validateExtractedContent($folderPath, $metadata, $type)) {
                $results['errors'][] = $this->t('ctp.upload.error_validation_failed', [
                    'slug' => $metadata['slug'],
                    'error' => $this->validator->getFirstError()
                ]);
                continue;
            }

            // Copia nella directory di destinazione
            $extractPath = $this->getExtractPath($type, $metadata['slug']);
            if (!$this->copyDirectory($folderPath, $extractPath)) {
                $this->cleanup($extractPath);
                $results['errors'][] = $this->t('ctp.upload.error_copy_failed', ['slug' => $metadata['slug']]);
                continue;
            }

            // Salva nel database: un errore non deve fermare gli altri template
            try {
                $templateId = $this->saveTemplateWithTransaction($metadata, $type, $extractPath);
            } catch (\Throwable $e) {
                error_log('Custom Templates Pro: cannot save template ' . $metadata['slug'] . ': ' . $e->getMessage());
                $templateId = null;
            }
            if (!$templateId) {
                $this->cleanup($extractPath);
                $results['errors'][] = $this->t('ctp.upload.error_db_save_failed', ['slug' => $metadata['slug']]);
                continue;
            }

            $results['templates'][] = [
                'id' => $templateId,
                'name' => $metadata['name'],
                'slug' => $metadata['slug']
            ];
            $results['installed']++;
        }

        // Pulizia directory temporanea
        $this->cleanup($tempDir);

        // Se nessun template installato, segnala errore
        if ($results['installed'] === 0) {
            $results['success'] = false;
            $results['error'] = $this->t('ctp.upload.error_none_installed', [
                'errors' => implode('; ', $results['errors'])
            ]);
        }

        return $results;
    }

    /**
     * Processa ZIP singolo con cartella root
     */
    private function processSingleTemplateFromFolder(string $zipPath, string $type, string $folder): array
    {
        $tempDir = sys_get_temp_dir() . '/ctp_single_' . bin2hex(random_bytes(16));
        if (!mkdir($tempDir, 0700, true)) {
            return ['success' => false, 'error' => $this->t('ctp.upload.error_temp_dir')];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $this->cleanup($tempDir);
            return ['success' => false, 'error' => $this->t('ctp.upload.error_open_zip')];
        }
        if ($this->zipHasUnsafeEntries($zip)) {
            $zip->close();
            $this->cleanup($tempDir);
            return ['success' => false, 'error' => $this->t('ctp.upload.error_unsafe_zip')];
        }
        $zip->extractTo($tempDir);
        $zip->close();

        $metadata = $this->extractMetadata($zipPath);
        if (!$metadata) {
            $this->cleanup($tempDir);
            return ['success' => false, 'error' => $this->t('ctp.upload.error_metadata_missing_invalid')];
        }

        $metadataJson = json_encode($metadata);
        if ($metadataJson === false || !$this->validator->validateMetadata($metadataJson, $type)) {
            $this->cleanup($tempDir);
            return ['success' => false, 'error' => $this->validator->getFirstError()];
        }

        if ($this->slugExists($metadata['slug'])) {
            $this->cleanup($tempDir);
            return [
                'success' => false,
                'error_code' => 'slug_exists',
                'slug' => $metadata['slug']
            ];
        }

        $folderPath = $tempDir . '/' . $folder;
        if (!is_dir($folderPath)) {
            $this->cleanup($tempDir);
            return ['success' => false, 'error' => $this->t('ctp.upload.error_template_folder_missing')];
        }

        $extractPath = $this->getExtractPath($type, $metadata['slug']);
        if (!$this->copyDirectory($folderPath, $extractPath)) {
            $this->cleanup($tempDir);
            $this->cleanup($extractPath);
            return ['success' => false, 'error' => $this->t('ctp.upload.error_template_copy_failed')];
        }

        if (!$this->validateExtractedContent($extractPath, $metadata, $type)) {
            $this->cleanup($tempDir);
            $this->cleanup($extractPath);
            return ['success' => false, 'error' => $this->validator->getFirstError()];
        }

        $templateId = $this->saveTemplateWithTransaction($metadata, $type, $extractPath);
        if (!$templateId) {
            $this->cleanup($tempDir);
            $this->cleanup($extractPath);
            return ['success' => false, 'error' => $this->t('ctp.upload.error_db_save_failed_single')];
        }

        $this->cleanup($tempDir);

        return [
            'success' => true,
            'metadata' => $metadata,
            'template_id' => $templateId
        ];
    }

    /**
     * Processa singolo template (comportamento originale)
     */
    private function processSingleTemplate(string $tmpPath, string $type): array
    {
        // Estrai metadata
        $metadata = $this->extractMetadata($tmpPath);
        if (!$metadata) {
            return [
                'success' => false,
                'error' => $this->t('ctp.upload.error_extract_metadata_failed')
            ];
        }

        // Verifica slug univoco
        if ($this->slugExists($metadata['slug'])) {
            return [
                'success' => false,
                'error_code' => 'slug_exists',
                'slug' => $metadata['slug']
            ];
        }

        // Estrai ZIP
        $extractPath = $this->getExtractPath($type, $metadata['slug']);
        if (!$this->extractZip($tmpPath, $extractPath)) {
            return [
                'success' => false,
                'error' => $this->t('ctp.upload.error_extract_zip_failed')
            ];
        }

        // Valida contenuti estratti (usa il tipo dal form, non dal metadata)
        if (!$this->validateExtractedContent($extractPath, $metadata, $type)) {
            $this->cleanup($extractPath);
            return [
                'success' => false,
                'error' => $this->validator->getFirstError()
            ];
        }

        // Salva nel database
        $templateId = $this->saveTemplateWithTransaction($metadata, $type, $extractPath);
        if (!$templateId) {
            $this->cleanup($extractPath);
            return [
                'success' => false,
                'error' => $this->t('ctp.upload.error_db_save_failed_single')
            ];
        }

        return [
            'success' => true,
            'template_id' => $templateId,
            'metadata' => $metadata
        ];
    }

    /**
     * Copia una directory ricorsivamente
     */
    private function copyDirectory(string $source, string $dest): bool
    {
        if (!is_dir($source)) {
            return false;
        }

        if (!is_dir($dest)) {
            if (!mkdir($dest, 0755, true)) {
                return false;
            }
        }

        $items = scandir($source);
        foreach ($items as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $srcPath = $source . '/' . $file;
            $destPath = $dest . '/' . $file;

            if (is_link($srcPath)) {
                return false;
            }

            if (is_dir($srcPath)) {
                if (!$this->copyDirectory($srcPath, $destPath)) {
                    return false;
                }
            } else {
                if (!copy($srcPath, $destPath)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Estrae metadata.json dal ZIP
     */
    private function extractMetadata(string $zipPath): ?array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return null;
        }

        // Cerca metadata.json alla root o dentro una cartella
        $metadataContent = $zip->getFromName('metadata.json');

        if ($metadataContent === false) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (preg_match('#^[^/]+/metadata\.json$#', $name)) {
                    $metadataContent = $zip->getFromName($name);
                    break;
                }
            }
        }

        $zip->close();

        if ($metadataContent === false) {
            return null;
        }

        try {
            return json_decode($metadataContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }
    }

    /**
     * Verifica se uno slug esiste già
     */
    private function slugExists(string $slug): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM custom_templates WHERE slug = :slug'
        );
        $stmt->execute([':slug' => $slug]);
        return $stmt->fetchColumn() > 0;
    }

    /**
     * Ottiene il path di estrazione
     */
    private function getExtractPath(string $type, string $slug): string
    {
        $typeDir = match ($type) {
            'gallery' => 'galleries',
            'album_page' => 'albums',
            'homepage' => 'homepages',
            default => throw new \InvalidArgumentException("Invalid type: {$type}")
        };

        return $this->pluginDir . "/uploads/{$typeDir}/{$slug}";
    }

    /**
     * Reject ZIPs that could escape the extraction directory.
     *
     * ZipArchive::extractTo() writes symlink entries as real symlinks and follows
     * them for subsequent entries, so a crafted archive ("evil -> /etc" + "evil/x")
     * can write outside the temp dir. Absolute paths and ".." segments are the
     * classic zip-slip vector. We scan every entry BEFORE extracting and bail if
     * any is unsafe — extractTo offers no per-entry guard of its own.
     *
     * @param ZipArchive $zip An already-opened archive.
     */
    private function zipHasUnsafeEntries(ZipArchive $zip): bool
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                return true;
            }

            // Absolute paths (Unix or Windows) and path traversal.
            if (
                str_starts_with($name, '/')
                || str_starts_with($name, '\\')
                || preg_match('#^[A-Za-z]:#', $name) === 1
                || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $name) === 1
            ) {
                return true;
            }

            // Symlink entries: the Unix file type lives in the high 16 bits of the
            // external attributes; S_IFLNK == 0xA000.
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                if ($opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0xF000) === 0xA000) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Estrae il ZIP nella directory di destinazione
     */
    private function extractZip(string $zipPath, string $extractPath): bool
    {
        // Crea directory se non esiste
        if (!is_dir($extractPath)) {
            if (!mkdir($extractPath, 0755, true)) {
                return false;
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return false;
        }

        // Reject symlink / path-traversal entries before extracting (zip-slip guard).
        if ($this->zipHasUnsafeEntries($zip)) {
            $zip->close();
            return false;
        }

        // Estrai tutti i file
        $result = $zip->extractTo($extractPath);
        $zip->close();

        return $result;
    }

    /**
     * Valida il contenuto estratto
     */
    private function validateExtractedContent(string $extractPath, array $metadata, string $type): bool
    {
        // Determina file template principale in base al tipo selezionato nel form
        $templateFile = $this->getMainTemplateFile($type);
        $templatePath = $extractPath . '/' . $templateFile;

        if (!file_exists($templatePath)) {
            $this->validator->addError($this->t('ctp.upload.error_main_template_missing', [
                'file' => $templateFile
            ]));
            return false;
        }

        // Valida template Twig
        $twigContent = file_get_contents($templatePath);
        if (!$this->validator->validateTwigSyntax($twigContent)) {
            return false;
        }

        // Validate EVERY .twig in the package, not just the entry template: any
        // .twig in the uploaded dir joins the shared Twig loader and can be
        // pulled in via {% include %}, so a malicious secondary template would
        // otherwise slip past the entry-only check (RCE).
        $twigIter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($extractPath, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($twigIter as $fileInfo) {
            if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'twig') {
                continue;
            }
            if ($fileInfo->getPathname() === $templatePath) {
                continue; // already validated above
            }
            $content = file_get_contents($fileInfo->getPathname());
            if ($content === false || !$this->validator->validateTwigSyntax($content)) {
                $this->validator->addError($this->t('ctp.upload.error_main_template_missing', [
                    'file' => $fileInfo->getFilename(),
                ]));
                return false;
            }
        }

        // Assets named in the metadata end up in <link>/<script> tags
        foreach (['css', 'js'] as $kind) {
            $assets = $metadata['assets'][$kind] ?? [];
            foreach (is_array($assets) ? $assets : [null] as $asset) {
                if (!is_string($asset) || str_contains($asset, '..')
                    || preg_match('#^[a-zA-Z0-9_][a-zA-Z0-9/_.-]*\.' . $kind . '$#i', $asset) !== 1) {
                    $this->validator->addError($this->t('ctp.upload.error_asset_path', [
                        'file' => is_string($asset) ? $asset : $kind,
                    ]));
                    return false;
                }
            }
        }

        // Every CSS/JS file becomes public, whether the metadata names it or not
        foreach ($twigIter as $fileInfo) {
            $extension = strtolower($fileInfo->getExtension());
            if (!$fileInfo->isFile() || !in_array($extension, ['css', 'js'], true)) {
                continue;
            }
            $content = (string) file_get_contents($fileInfo->getPathname());
            $valid = $extension === 'css'
                ? $this->validator->validateCSS($content)
                : $this->validator->validateJavaScript($content);
            if (!$valid) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ottiene il nome del file template principale in base al tipo
     */
    private function getMainTemplateFile(string $type): string
    {
        return match ($type) {
            'gallery' => 'template.twig',
            'album_page' => 'page.twig',
            'homepage' => 'home.twig',
            default => 'template.twig'
        };
    }

    /**
     * Salva il template nel database
     */
    private function saveToDatabase(array $metadata, string $type, string $extractPath): ?int
    {
        $templateFile = $this->getMainTemplateFile($type);
        $relativePath = str_replace($this->pluginDir . '/', '', $extractPath);

        try {
            $cssPaths = isset($metadata['assets']['css'])
                ? json_encode(array_map(fn($f) => $relativePath . '/' . $f, $metadata['assets']['css']), JSON_THROW_ON_ERROR)
                : null;

            $jsPaths = isset($metadata['assets']['js'])
                ? json_encode(array_map(fn($f) => $relativePath . '/' . $f, $metadata['assets']['js']), JSON_THROW_ON_ERROR)
                : null;
        } catch (\JsonException) {
            $this->validator->addError($this->t('ctp.upload.error_metadata_encode'));
            return null;
        }

        $previewPath = null;
        if (file_exists($extractPath . '/preview.jpg')) {
            $previewPath = $relativePath . '/preview.jpg';
        } elseif (file_exists($extractPath . '/preview.png')) {
            $previewPath = $relativePath . '/preview.png';
        }

        $now = date('Y-m-d H:i:s');

        $sql = 'INSERT INTO custom_templates
                (type, name, slug, description, version, author, metadata,
                 twig_path, css_paths, js_paths, preview_path, is_active,
                 installed_at, updated_at)
                VALUES
                (:type, :name, :slug, :description, :version, :author, :metadata,
                 :twig_path, :css_paths, :js_paths, :preview_path, 1,
                 :installed_at, :updated_at)';

        $stmt = $this->db->pdo()->prepare($sql);

        try {
            $encodedMetadata = json_encode($metadata, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->validator->addError($this->t('ctp.upload.error_metadata_encode'));
            return null;
        }

        $result = $stmt->execute([
            ':type' => $type,
            ':name' => $metadata['name'],
            ':slug' => $metadata['slug'],
            ':description' => $metadata['description'] ?? null,
            ':version' => $metadata['version'],
            ':author' => $metadata['author'] ?? null,
            ':metadata' => $encodedMetadata,
            ':twig_path' => $relativePath . '/' . $templateFile,
            ':css_paths' => $cssPaths,
            ':js_paths' => $jsPaths,
            ':preview_path' => $previewPath,
            ':installed_at' => $now,
            ':updated_at' => $now
        ]);

        if (!$result) {
            return null;
        }

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Salva il template con transazione DB per evitare stati inconsistenti
     */
    private function saveTemplateWithTransaction(array $metadata, string $type, string $extractPath): ?int
    {
        $pdo = $this->db->pdo();
        $started = false;

        if (method_exists($pdo, 'inTransaction') && !$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $started = true;
        }

        try {
            $templateId = $this->saveToDatabase($metadata, $type, $extractPath);
            if (!$templateId) {
                if ($started && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return null;
            }

            if ($started && $pdo->inTransaction()) {
                $pdo->commit();
            }
            // The admin list shows the preview; pages publish again if this fails.
            (new TemplateAssetPublisher($this->pluginDir))->publish(str_replace($this->pluginDir . '/', '', $extractPath));

            return $templateId;
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Ottiene tutti i template per tipo
     */
    public function getTemplatesByType(string $type): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM custom_templates WHERE type = :type ORDER BY name ASC'
        );
        $stmt->execute([':type' => $type]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Ottiene un template per ID
     */
    public function getTemplateById(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM custom_templates WHERE id = :id'
        );
        $stmt->execute([':id' => $id]);
        $result = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * Attiva/disattiva un template
     */
    public function toggleTemplate(int $id): bool
    {
        $template = $this->getTemplateById($id);
        if (!$template) {
            return false;
        }

        $newStatus = $template['is_active'] ? 0 : 1;
        $now = date('Y-m-d H:i:s');

        $stmt = $this->db->pdo()->prepare(
            'UPDATE custom_templates SET is_active = :status, updated_at = :updated_at WHERE id = :id'
        );

        $updated = $stmt->execute([
            ':status' => $newStatus,
            ':updated_at' => $now,
            ':id' => $id
        ]);
        $this->clearPageCache();

        return $updated;
    }

    /**
     * Elimina un template
     */
    public function deleteTemplate(int $id): bool
    {
        $template = $this->getTemplateById($id);
        if (!$template) {
            return false;
        }

        // Elimina file fisici. Il record resta finché non sono spariti tutti,
        // così l'eliminazione si può ripetere (la directory può già mancare).
        $extractPath = $this->pluginDir . '/' . dirname((string) $template['twig_path']);
        $realExtractPath = realpath($extractPath);
        $uploadsDir = realpath($this->pluginDir . '/uploads');

        // Append the separator so a sibling like "…/uploads-evil" can't pass the
        // prefix check (str_starts_with("…/uploads-evil", "…/uploads") is true).
        if ($realExtractPath && (!$uploadsDir
            || ($realExtractPath !== $uploadsDir
                && !str_starts_with($realExtractPath, $uploadsDir . DIRECTORY_SEPARATOR)))) {
            return false;
        }

        $assets = new TemplateAssetPublisher($this->pluginDir);
        $assetPath = dirname((string) $template['twig_path']);
        if (!$assets->unpublish($assetPath)) {
            return false;
        }
        if ($realExtractPath) {
            $this->cleanup($realExtractPath);
        }
        // Again: a page rendered meanwhile may have published the files.
        clearstatcache();
        if (is_dir($extractPath) || !$assets->unpublish($assetPath)) {
            $this->clearPageCache();
            return false;
        }

        // Elimina dal database
        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM custom_templates WHERE id = :id'
        );

        $deleted = $stmt->execute([':id' => $id]);
        // A template uploaded later under the same name has the same paths.
        \App\Support\TwigCache::clear(dirname($this->pluginDir, 2));
        $this->clearPageCache();

        return $deleted;
    }

    /**
     * Pages are cached with the template they were rendered with.
     */
    private function clearPageCache(): void
    {
        try {
            (new \App\Services\PageCacheService(new \App\Services\SettingsService($this->db), $this->db))->clearAll();
        } catch (\Throwable $e) {
            error_log('Custom Templates Pro: cannot clear the page cache: ' . $e->getMessage());
        }
    }

    /**
     * Pulisce una directory ricorsivamente
     */
    private function cleanup(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $realDir = realpath($dir);
        $uploadsDir = realpath($this->pluginDir . '/uploads');
        $tempDir = realpath(sys_get_temp_dir());

        $allowed = false;
        if ($realDir && $uploadsDir && str_starts_with($realDir, $uploadsDir)) {
            $allowed = true;
        }
        if ($realDir && $tempDir && str_starts_with($realDir, $tempDir)) {
            $allowed = true;
        }

        if (!$allowed) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->cleanup($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * Ottiene il messaggio di errore per errori di upload
     */
    private function getUploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => $this->t('ctp.upload.error_file_too_large'),
            UPLOAD_ERR_PARTIAL => $this->t('ctp.upload.error_partial_upload'),
            UPLOAD_ERR_NO_FILE => $this->t('ctp.upload.error_no_file'),
            UPLOAD_ERR_NO_TMP_DIR => $this->t('ctp.upload.error_no_tmp_dir'),
            UPLOAD_ERR_CANT_WRITE => $this->t('ctp.upload.error_cant_write'),
            UPLOAD_ERR_EXTENSION => $this->t('ctp.upload.error_extension'),
            default => $this->t('ctp.upload.error_unknown')
        };
    }

    /**
     * Ottiene statistiche sui template
     */
    public function getStats(): array
    {
        $stmt = $this->db->pdo()->query(
            'SELECT type, COUNT(*) as count, SUM(is_active) as active
             FROM custom_templates
             GROUP BY type'
        );

        $stats = [
            'gallery' => ['total' => 0, 'active' => 0],
            'album_page' => ['total' => 0, 'active' => 0],
            'homepage' => ['total' => 0, 'active' => 0],
        ];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $stats[$row['type']] = [
                'total' => (int) $row['count'],
                'active' => (int) $row['active']
            ];
        }

        return $stats;
    }
}
