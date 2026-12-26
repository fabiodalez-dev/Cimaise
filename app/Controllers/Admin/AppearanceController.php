<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\{Appearance, HtmlPageCache, PageCacheService, SettingsService, TemplateService, TwigGlobalsCache};
use App\Support\{Database, Hooks};
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Slim\Views\Twig;

final class AppearanceController extends BaseController
{
    public function __construct(private Database $db, private Twig $view)
    {
        parent::__construct();
    }

    public function editor(Request $request, Response $response): Response
    {
        if (($_SESSION['admin_role'] ?? '') !== 'admin') return $response->withStatus(403);
        $svc = new SettingsService($this->db);
        $args = $request->getQueryParams();
        $family = is_string($args['family'] ?? null) ? $args['family'] : 'site';
        if ($family !== 'site' && !isset(Appearance::MODELS[$family])) return $response->withStatus(404);
        $models = Appearance::MODELS;
        $photoIds = array_column((new TemplateService($this->db))->getGalleryTemplates(),'id','slug');
        $pages = array_column((array) Hooks::applyFilter('available_album_page_templates', []),'value');
        $active = [
            'home'=>$svc->get('home.template','classic'), 'archive'=>$svc->get('galleries.template','classic'),
            'page'=>preg_replace('/^custom_/', '', (string)$svc->get('gallery.page_template','classic')),
            'photo'=>array_search((int)$svc->get('gallery.default_template_id'),$photoIds,true) ?: 'grid-classica',
        ];
        $albumId = (int)($args['album'] ?? 0);
        $album = null;
        if ($albumId > 0) {
            $stmt = $this->db->pdo()->prepare('SELECT template_id, album_page_template FROM albums WHERE id = ?');
            $stmt->execute([$albumId]);
            $album = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        }
        // The link on an album names no model: start from the one that album uses.
        $own = null;
        if ($album && !empty($args['local'])) {
            $own = match ($family) {
                'page' => preg_replace('/^custom_/', '', (string) $album['album_page_template']) ?: null,
                'photo' => array_search((int) $album['template_id'], $photoIds, true) ?: null,
                default => null,
            };
        }
        $model = is_string($args['model'] ?? null) ? $args['model'] : ($own ?? $active[$family] ?? 'category');
        if ($family === 'site') $model = 'site';
        elseif ($model !== 'all' && !isset($models[$family][$model])) $model = array_key_first($models[$family]);
        $scope = $family === 'site' || $model === 'all' ? $family : "$family.$model";
        $local = $albumId > 0 && !empty($args['local']) && in_array($family,['photo','page'],true) && $model !== 'all';
        if ($local) {
            if (!$album) return $response->withStatus(404);
            $scope = "album.$albumId.$scope";
        }
        $key = "appearance.$scope";
        $values = (array)$svc->get($key, []);
        $backup = $svc->get("appearance.previous.$scope");
        $fields = Appearance::fields($family,$model);
        $activation = ['home'=>'home.template','archive'=>'galleries.template','page'=>'gallery.page_template','photo'=>'gallery.default_template_id'][$family] ?? null;
        $target = match ($family) {
            'photo'=>$photoIds[$model] ?? null,
            'page'=>in_array($model,['classic','hero','magazine'],true) ? $model : (in_array("custom_$model",$pages,true) ? "custom_$model" : null),
            default=>$model,
        };
        $canActivate = !$local && $activation && $model !== 'all' && $target !== null;
        if ($request->getMethod() === 'POST') {
            $data = (array)$request->getParsedBody();
            if (empty($_SESSION['csrf']) || !is_string($data['csrf'] ?? null) || !hash_equals($_SESSION['csrf'],$data['csrf'])) return $response->withStatus(403);
            $action = $data['action'] ?? '';
            if (!in_array($action, ['preview','publish','activate','restore','reset'],true) || ($action === 'activate' && !$canActivate)) return $response->withStatus(422);
            try {
                $next = Appearance::patch($values, (array)($data['options'] ?? []), $fields);
            } catch (\InvalidArgumentException) {
                return $response->withStatus(422);
            }
            if ($action === 'preview') {
                return $this->jsonResponse($response, ['token'=>self::draft($scope,$next)]);
            }
            if (($data['revision'] ?? '') !== self::revision($values)) return $response->withStatus(409);
            if ($action === 'restore') {
                if (!is_array($backup)) return $response->withStatus(422);
                $next = $backup;
            }
            if ($action === 'reset') $next = array_diff_key($values, $fields);
            $updates = [$key=>$next, "appearance.previous.$scope"=>$values];
            if ($action === 'activate') $updates[$activation] = $target;
            $svc->setMany($updates);
            TwigGlobalsCache::invalidate();
            $cache = new PageCacheService($svc, $this->db);
            if ($family === 'home' || $family === 'site') $cache->invalidateHome(false);
            if ($family === 'archive' || $family === 'site') $cache->invalidateGalleries();
            if ($action === 'activate' && in_array($family,['photo','page'],true)) $cache->clearAll();
            HtmlPageCache::forApp()->clear();
            return $this->jsonResponse($response, ['saved'=>true]);
        }
        // The requested album is listed even as a draft, or the picker would point at another one.
        $stmt = $this->db->pdo()->prepare('SELECT id,slug,title FROM albums WHERE is_published=1 OR id=? ORDER BY title,id');
        $stmt->execute([$albumId]);
        $albums = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $albumId = $albumId ?: (int)($albums[0]['id'] ?? 0);
        $resolved = (new Appearance($svc))->resolve($family,$model,$local ? $albumId : 0);
        $previewPaths = [];
        foreach (['about','privacy','cookie','license','galleries'] as $name) {
            $previewPaths[$name] = $svc->get($name.'.slug',['privacy'=>'privacy-policy','cookie'=>'cookie-policy'][$name] ?? $name);
        }
        foreach (['category'=>'categories','tag'=>'tags'] as $name=>$table) {
            $previewPaths[$name] = $name.'/'.rawurlencode((string)$this->db->query("SELECT slug FROM $table ORDER BY id LIMIT 1")->fetchColumn());
        }
        return $this->view->render($response->withHeader('Cache-Control','private, no-store'), 'admin/appearance.twig', [
            'family'=>$family,'model'=>$model,'models'=>$models,'fields'=>$fields,'values'=>$values,'resolved'=>$resolved,
            'albums'=>$albums,'selected'=>$albumId,'local'=>$local,'active'=>$active,'can_activate'=>$canActivate,
            'revision'=>self::revision($values),'saved_preview'=>self::draft($scope,$values),'has_backup'=>is_array($backup),'paths'=>$previewPaths,
            'photo_ids'=>$photoIds,'installed_pages'=>$pages,'profile'=>$svc->get('appearance.profile','legacy'),
        ]);
    }

    /**
     * Keep a look in the session and return the key that shows it.
     *
     * @param array<string, mixed> $values
     */
    private static function draft(string $scope, array $values): string
    {
        $token = bin2hex(random_bytes(16));
        $_SESSION['ap_previews'] = array_slice($_SESSION['ap_previews'] ?? [], -5, null, true);
        $_SESSION['ap_previews'][$token] = ['scope'=>$scope,'values'=>$values,'expires'=>time()+1800];
        return $token;
    }

    /** @param array<string, mixed> $values */
    private static function revision(array $values): string
    {
        return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
    }
}
