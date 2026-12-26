<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\TranslationService;
use App\Support\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

class TextsController extends BaseController
{
    private readonly TranslationService $translations;

    public function __construct(private readonly Database $db, private readonly Twig $view)
    {
        parent::__construct();
        $this->translations = new TranslationService($this->db);
    }

    /** @param array<mixed> $params */
    private static function scope(array $params): string
    {
        return ($params['scope'] ?? '') === 'admin' ? 'admin' : 'frontend';
    }

    private static function belongsTo(string $key, string $scope): bool
    {
        return str_starts_with(strtolower($key), 'admin.') === ($scope === 'admin');
    }

    /**
     * Only carry known filters across edits. Never redirect to a submitted URL.
     *
     * @param array<mixed> $params
     */
    private function listUrl(array $params, string $scope): string
    {
        return $this->redirect('/admin/texts?' . http_build_query(['scope' => $scope] +
            array_intersect_key($params, array_flip(['search', 'context', 'page', 'source']))));
    }

    public function index(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $scope = self::scope($params);
        $search = trim((string)($params['search'] ?? ''));
        $context = trim((string)($params['context'] ?? ''));
        $source = in_array($params['source'] ?? '', ['file', 'database'], true) ? $params['source'] : '';
        $catalog = $this->catalog($scope);
        $contexts = array_unique(array_column($catalog, 'context'));
        sort($contexts);
        $rows = array_filter($catalog, static function (array $row) use ($context, $search, $source): bool {
            return ($context === '' || $context === $row['context'])
                && ($source === '' || ($source === 'database') === isset($row['id']))
                && ($search === '' || mb_stripos(implode("\n", [$row['text_key'], $row['text_value'], $row['description']]), $search) !== false);
        });
        $perPage = 30;
        $pages = max(1, (int)ceil(count($rows) / $perPage));
        $page = min($pages, max(1, (int)($params['page'] ?? 1)));
        return $this->view->render($response, 'admin/texts/index.twig', [
            'rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => count($rows),
            'pages' => $pages,
            'filters' => compact('scope', 'search', 'context', 'source', 'page'),
            'contexts' => $contexts,
            'language' => $this->activeLanguage($scope),
            'csrf' => $_SESSION['csrf'] ?? '',
            'languages' => $this->translations->getAvailableLanguages($scope),
        ]);
    }

    private function activeLanguage(string $scope): string
    {
        $key = $scope === 'admin' ? 'admin.language' : 'site.language';
        $code = self::sanitizeLanguageCode((string)(new \App\Services\SettingsService($this->db))->get($key, 'en')) ?? 'en';
        $suffix = $scope === 'admin' ? '_admin.json' : '.json';
        return is_file(dirname(__DIR__, 3) . '/storage/translations/' . $code . $suffix) ? $code : 'en';
    }

    /**
     * File values are defaults. A stored value takes precedence in every language.
     *
     * @return array<string, array<string, mixed>>
     */
    private function catalog(string $scope): array
    {
        $file = $this->activeLanguage($scope) . ($scope === 'admin' ? '_admin.json' : '.json');
        $groups = json_decode((string)@file_get_contents(dirname(__DIR__, 3) . '/storage/translations/' . $file), true);
        $rows = [];
        foreach ((array)$groups as $context => $group) {
            if (is_string($group)) {
                $group = [$context => $group];
                $context = 'general';
            }
            if ($context === '_meta' || !is_array($group)) {
                continue;
            }
            foreach ($group as $key => $value) {
                if (is_string($key) && is_string($value) && self::belongsTo($key, $scope)) {
                    $rows[$key] = ['text_key' => $key, 'text_value' => $value, 'context' => (string)$context, 'description' => ''];
                }
            }
        }
        foreach ($this->translations->allGrouped() as $group) {
            foreach ($group as $row) {
                $key = $row['text_key'];
                if (self::belongsTo($key, $scope)) {
                    $row['context'] = $row['context'] ?: 'general';
                    $row['has_default'] = isset($rows[$key]);
                    $rows[$key] = $row;
                }
            }
        }
        ksort($rows);
        return $rows;
    }

    /**
     * Edit a single text
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function edit(Request $request, Response $response, array $args): Response
    {
        $id = (int)($args['id'] ?? 0);
        $text = $this->translations->find($id);

        if (!$text) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.text_not_found')];
            return $response->withHeader('Location', $this->redirect('/admin/texts'))->withStatus(302);
        }

        $contexts = $this->translations->getContexts();

        return $this->view->render($response, 'admin/texts/edit.twig', [
            'text' => $text,
            'contexts' => $contexts,
            'filters' => array_intersect_key($request->getQueryParams(), array_flip(['scope','search','context','source','page'])),
            'csrf' => $_SESSION['csrf'] ?? ''
        ]);
    }

    /**
     * Update a text
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int)($args['id'] ?? 0);
        $data = (array)$request->getParsedBody();
        $csrf = (string)($data['csrf'] ?? '');

        if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/texts/' . $id . '/edit'))->withStatus(302);
        }

        $text = $this->translations->find($id);
        if (!$text) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.text_not_found')];
            return $response->withHeader('Location', $this->redirect('/admin/texts'))->withStatus(302);
        }

        $this->translations->update($id, [
            'text_value' => (string)($data['text_value'] ?? ''),
            'context' => (string)($data['context'] ?? 'general'),
            'description' => (string)($data['description'] ?? '')
        ]);

        $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.text_updated')];
        return $response->withHeader('Location', $this->listUrl($request->getQueryParams(), self::belongsTo($text['text_key'], 'admin') ? 'admin' : 'frontend'))->withStatus(302);
    }

    /**
     * Show create form
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function create(Request $request, Response $response): Response
    {
        $contexts = $this->translations->getContexts();

        $params = $request->getQueryParams();
        $scope = self::scope($params);
        $preset = isset($params['key']) ? $this->catalog($scope)[(string)$params['key']] ?? null : null;
        return $this->view->render($response, 'admin/texts/create.twig', [
            'preset' => $preset,
            'contexts' => $contexts,
            'filters' => array_intersect_key($request->getQueryParams(), array_flip(['scope','search','context','source','page'])),
            'csrf' => $_SESSION['csrf'] ?? ''
        ]);
    }

    /**
     * Store a new text
     */
    public function store(Request $request, Response $response): Response
    {
        $data = (array)$request->getParsedBody();
        $csrf = (string)($data['csrf'] ?? '');

        if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/texts/create'))->withStatus(302);
        }

        $key = trim((string)($data['text_key'] ?? ''));
        if ($key === '' || $key === '_meta') {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.text_key_required')];
            return $response->withHeader('Location', $this->redirect('/admin/texts/create'))->withStatus(302);
        }

        // Check if key already exists
        $existing = $this->translations->findByKey($key);
        if ($existing) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.text_key_exists')];
            return $response->withHeader('Location', $this->redirect('/admin/texts/create'))->withStatus(302);
        }

        $this->translations->create([
            'text_key' => $key,
            'text_value' => (string)($data['text_value'] ?? ''),
            'context' => (string)($data['context'] ?? 'general'),
            'description' => (string)($data['description'] ?? '')
        ]);

        $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.text_created')];
        return $response->withHeader('Location', $this->listUrl($request->getQueryParams(), self::belongsTo($key, 'admin') ? 'admin' : 'frontend'))->withStatus(302);
    }

    /**
     * Delete a text
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $id = (int)($args['id'] ?? 0);
        $data = (array)$request->getParsedBody();
        $csrf = (string)($data['csrf'] ?? '');

        if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/texts'))->withStatus(302);
        }

        $text = $this->translations->find($id);
        if (!$text) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.text_not_found')];
            return $response->withHeader('Location', $this->redirect('/admin/texts'))->withStatus(302);
        }

        $this->translations->delete($id);

        $_SESSION['flash'][] = ['type' => 'success', 'message' => trans('admin.flash.text_deleted')];
        return $response->withHeader('Location', $this->listUrl($request->getQueryParams(), self::belongsTo($text['text_key'], 'admin') ? 'admin' : 'frontend'))->withStatus(302);
    }

    /**
     * Inline update (AJAX)
     */
    public function inlineUpdate(Request $request, Response $response, array $args): Response
    {
        // Validate CSRF token from header
        $csrf = $request->getHeaderLine('X-CSRF-Token');
        if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
            $response->getBody()->write(json_encode(['success' => false, 'error' => trans('admin.flash.csrf_invalid')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        $id = (int)($args['id'] ?? 0);
        $data = json_decode((string)$request->getBody(), true) ?: [];

        $text = $this->translations->find($id);
        if (!$text) {
            $response->getBody()->write(json_encode(['success' => false, 'error' => trans('admin.flash.text_not_found')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        $this->translations->update($id, [
            'text_value' => (string)($data['text_value'] ?? $text['text_value']),
            'context' => $text['context'],
            'description' => $text['description']
        ]);

        $response->getBody()->write(json_encode(['success' => true]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Seed default translations
     */
    public function seed(Request $request, Response $response): Response
    {
        $data = (array)$request->getParsedBody();
        $csrf = (string)($data['csrf'] ?? '');

        if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/texts'))->withStatus(302);
        }

        $defaults = TranslationService::getDefaults();
        $siteTexts = $this->siteLanguageTexts();
        $added = 0;

        foreach ($defaults as $item) {
            [$key, $value, $context, $description] = $item;
            // A stored text wins over the language files: adding the English
            // default would switch the site back to English.
            $value = $siteTexts[$key] ?? $value;
            $existing = $this->translations->findByKey($key);
            if (!$existing) {
                $this->translations->create([
                    'text_key' => $key,
                    'text_value' => $value,
                    'context' => $context,
                    'description' => $description
                ]);
                $added++;
            }
        }

        $_SESSION['flash'][] = ['type' => 'success', 'message' => str_replace('{count}', (string)$added, trans('admin.flash.translations_seeded'))];
        return $response->withHeader('Location', $this->redirect('/admin/texts'))->withStatus(302);
    }

    /**
     * Get available language files (AJAX endpoint)
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function languages(Request $request, Response $response): Response
    {
        $languages = $this->translations->getAvailableLanguages(self::scope($request->getQueryParams()));
        $response->getBody()->write(json_encode(['languages' => $languages]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Import translations from a preset JSON file
     */
    public function import(Request $request, Response $response): Response
    {
        $data = (array)$request->getParsedBody();
        $csrf = (string)($data['csrf'] ?? '');

        if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->redirect('/admin/texts'))->withStatus(302);
        }

        $langCode = trim((string)($data['language'] ?? ''));
        $mode = (string)($data['mode'] ?? 'skip');
        $scope = trim((string)($data['scope'] ?? 'frontend'));

        // Validate scope
        if (!\in_array($scope, ['frontend', 'admin'], true)) {
            $scope = 'frontend';
        }

        if ($langCode === '') {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.language_required')];
            return $response->withHeader('Location', $this->redirect('/admin/texts?scope=' . $scope))->withStatus(302);
        }

        // Sanitize language code to prevent path traversal; a code that is
        // empty once sanitised would address the dotfile ".json".
        $langCode = self::sanitizeLanguageCode($langCode);
        if ($langCode === null || str_ends_with(strtolower($langCode), '_admin')) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.language_file_not_found')];
            return $response->withHeader('Location', $this->redirect('/admin/texts?scope=' . $scope))->withStatus(302);
        }

        // Build file path based on scope
        // Frontend: {lang}.json, Admin: {lang}_admin.json
        $filename = $scope === 'admin' ? $langCode . '_admin.json' : $langCode . '.json';
        $filePath = dirname(__DIR__, 3) . '/storage/translations/' . $filename;

        if (!file_exists($filePath)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.language_file_not_found')];
            return $response->withHeader('Location', $this->redirect('/admin/texts?scope=' . $scope))->withStatus(302);
        }

        $result = $this->importCatalog(json_decode((string)file_get_contents($filePath), true), $mode, $scope);
        if (!$result) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.json_invalid')];
            return $response->withHeader('Location', $this->listUrl([], $scope))->withStatus(302);
        }

        $importMessage = str_replace(['{added}', '{updated}'], [(string)$result['added'], (string)$result['updated']], trans('admin.flash.translations_imported'));
        $_SESSION['flash'][] = ['type' => 'success', 'message' => $importMessage];
        return $response->withHeader('Location', $this->redirect('/admin/texts?scope=' . $scope))->withStatus(302);
    }

    /**
     * Upload and import a custom JSON file
     */
    public function upload(Request $request, Response $response): Response
    {
        $data = (array)$request->getParsedBody();
        $csrf = (string)($data['csrf'] ?? '');

        if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.csrf_invalid')];
            return $response->withHeader('Location', $this->listUrl([], self::scope($data)))->withStatus(302);
        }

        $uploadedFiles = $request->getUploadedFiles();
        $uploadedFile = $uploadedFiles['json_file'] ?? null;

        if (!$uploadedFile || $uploadedFile->getError() !== UPLOAD_ERR_OK) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.json_file_required')];
            return $response->withHeader('Location', $this->listUrl([], self::scope($data)))->withStatus(302);
        }

        // Check file extension
        $filename = $uploadedFile->getClientFilename();
        if (strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION)) !== 'json') {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.json_only')];
            return $response->withHeader('Location', $this->listUrl([], self::scope($data)))->withStatus(302);
        }

        $jsonData = json_decode((string)$uploadedFile->getStream(), true);
        $scope = self::scope($data + ['scope' => $jsonData['_meta']['type'] ?? 'frontend']);
        $mode = (string)($data['mode'] ?? 'skip');
        $result = $this->importCatalog($jsonData, $mode, $scope);
        if (!$result) {
            $_SESSION['flash'][] = ['type' => 'danger', 'message' => trans('admin.flash.json_invalid')];
            return $response->withHeader('Location', $this->listUrl([], $scope))->withStatus(302);
        }

        if (!empty($data['save_file'])) {
            $code = self::sanitizeLanguageCode((string)($jsonData['_meta']['code'] ?? ''));
            $saved = false;
            // The shipped languages come with the application; every other preset may be saved again.
            if ($code !== null && !str_ends_with(strtolower($code), '_admin') && !in_array(strtolower($code), ['en', 'fr', 'it'], true)) {
                $filename = $code . ($scope === 'admin' ? '_admin.json' : '.json');
                $jsonData = $result['catalog'];
                $jsonData['_meta']['type'] = $scope;
                $jsonData['_meta']['code'] = $code;
                $path = dirname(__DIR__, 3) . '/storage/translations/' . $filename;
                $json = json_encode($jsonData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
                $saved = @file_put_contents($temporary, $json) === strlen($json) && @rename($temporary, $path);
                if (!$saved && is_file($temporary)) {
                    unlink($temporary);
                }
            }
            if (!$saved) {
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => trans('admin.texts.preset_failed')];
            }
        }

        $importMessage = str_replace(['{added}', '{updated}'], [(string)$result['added'], (string)$result['updated']], trans('admin.flash.translations_imported'));
        $_SESSION['flash'][] = ['type' => 'success', 'message' => $importMessage];
        return $response->withHeader('Location', $this->listUrl([], $scope))->withStatus(302);
    }

    /**
     * Export current translations as JSON
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function export(Request $request, Response $response): Response
    {
        $scope = self::scope($request->getQueryParams());

        $export = [
            '_meta' => [
                'language' => 'Custom',
                'code' => 'custom',
                'type' => $scope,
                'version' => '1.0.0',
                'exported_at' => date('Y-m-d H:i:s')
            ]
        ];

        foreach ($this->catalog($scope) as $text) {
            $context = $text['context'] === '_meta' ? 'general' : $text['context'];
            $export[$context][$text['text_key']] = $text['text_value'];
        }

        $json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $response->getBody()->write($json);
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Content-Disposition', 'attachment; filename="translations-' . $scope . '-' . date('Y-m-d') . '.json"');
    }

    /** @return array{added: int, updated: int, catalog: array<mixed>}|null */
    private function importCatalog(mixed $data, string $mode, string $scope): ?array
    {
        // Validate the entire input before a replace can remove existing overrides.
        if (!is_array($data) || (isset($data['_meta']) && !is_array($data['_meta'])) || ($data['_meta']['type'] ?? $scope) !== $scope) {
            return null;
        }
        foreach ($data as $key => $value) {
            if (is_string($value) && str_contains((string)$key, '.')) {
                if (isset($data['general']) && !is_array($data['general'])) {
                    return null;
                }
                $data['general'][$key] = $value;
                unset($data[$key]);
            }
        }
        $valid = false;
        foreach ($data as $context => $group) {
            if ($context === '_meta') {
                continue;
            }
            if (!is_array($group)) {
                return null;
            }
            foreach ($group as $key => $value) {
                if (!is_string($key) || trim($key) === '' || !is_string($value)) {
                    return null;
                }
                // Admin language files also include shared frontend error messages.
                // Keep both the database import and any saved preset in the selected scope.
                if (!self::belongsTo($key, $scope)) {
                    unset($data[$context][$key]);
                    continue;
                }
                $valid = true;
            }
        }
        if (!$valid) {
            return null;
        }

        // Normalize mode to valid values
        $validModes = ['merge', 'replace', 'skip'];
        if (!\in_array($mode, $validModes, true)) {
            $mode = 'skip';
        }

        $added = 0;
        $updated = 0;
        $pdo = $this->db->pdo();

        // Wrap entire operation in transaction for data consistency
        $pdo->beginTransaction();

        try {
            // Site and admin texts share this table: replacing one set must
            // leave the customised texts of the other alone.
            if ($mode === 'replace') {
                $condition = $scope === 'admin' ? "LOWER(text_key) LIKE 'admin.%'" : "LOWER(text_key) NOT LIKE 'admin.%'";
                $pdo->exec('DELETE FROM frontend_texts WHERE ' . $condition);
            }

            foreach ($data as $context => $translations) {
                if ($context === '_meta') {
                    continue;
                }

                // Sanitize context: alphanumeric, underscore, hyphen only, max 50 chars
                $context = preg_replace('/[^a-z0-9_-]/i', '', (string)$context);
                $context = mb_substr((string) $context, 0, 50);
                if ($context === '') {
                    $context = 'general';
                }

                foreach ($translations as $key => $value) {
                    $existing = $this->translations->findByKey($key);

                    if ($existing) {
                        if ($mode !== 'skip') {
                            $this->translations->update($existing['id'], [
                                'text_value' => $value,
                                'context' => $context,
                                'description' => $existing['description']
                            ]);
                            $updated++;
                        }
                    } else {
                        $this->translations->create([
                            'text_key' => $key,
                            'text_value' => $value,
                            'context' => $context,
                            'description' => ''
                        ]);
                        $added++;
                    }
                }
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        TranslationService::invalidatePersistentCache();

        return ['added' => $added, 'updated' => $updated, 'catalog' => $data];
    }

    /**
     * Frontend texts of the language the site is shown in.
     *
     * @return array<string, string>
     */
    private function siteLanguageTexts(): array
    {
        $language = self::sanitizeLanguageCode((string)(new \App\Services\SettingsService($this->db))->get('site.language', 'en'));
        $content = $language === null ? false : @file_get_contents(dirname(__DIR__, 3) . '/storage/translations/' . $language . '.json');
        $data = $content === false ? null : json_decode($content, true);
        $texts = [];
        foreach (\is_array($data) ? $data : [] as $context => $group) {
            if ($context !== '_meta') {
                $texts += array_filter(\is_array($group) ? $group : [$context => $group], \is_string(...));
            }
        }
        return $texts;
    }

    /**
     * Language code reduced to [A-Za-z0-9_-], or null when nothing usable
     * remains (empty, or longer than any real locale tag).
     */
    public static function sanitizeLanguageCode(string $code): ?string
    {
        $clean = preg_replace('/[^a-z0-9_-]/i', '', $code) ?? '';
        if ($clean === '' || strlen($clean) > 32 || !preg_match('/^[a-z0-9]/i', $clean)) {
            return null;
        }
        return $clean;
    }

}
