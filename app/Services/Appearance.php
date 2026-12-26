<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\AdminSession;

/** Read-only, request-scoped appearance resolver shared by Twig, AJAX and warmers. */
final class Appearance
{
    public const MODELS = [
        'home' => [
            'classic'=>'height lanes direction speed motion perAlbum',
            'modern'=>'side columns intensity filters',
            'parallax'=>'height intensity alternate',
            'masonry'=>'columns',
            'snap'=>'height snap side description',
            'gallery'=>'direction height intro',
            'editorial'=>'feature rhythm ratio',
            'justified'=>'height lastRow',
            'slideshow'=>'motion interval transition dots arrows ratio',
            'split'=>'side proportion thumbnails interaction',
            'bento'=>'feature firstTitle ratio',
            'filmstrip'=>'height batch peek progress arrows perforations restart',
        ],
        'archive'=>[
            'classic'=>'columns ratio excerpt tags',
            'editorial-index'=>'thumbHeight line excerpt',
            'mosaic'=>'feature rhythm contrast ratio',
            'filmstrip'=>'grouping count cardWidth arrows single',
            'split-showcase'=>'side proportion interaction thumbnails',
            'contact-sheet'=>'columns frame surface',
            'chronicle'=>'grouping dateSource dateFormat excerpt line proportion',
            'panorama'=>'height contrast ratio',
            'bento'=>'feature contrast ratio',
            'polaroid'=>'frame tilt shadow columns',
            'index-minimal'=>'thumbHeight line thumbnails',
        ],
        'page'=>[
            'classic'=>'align measure order',
            'hero'=>'height ratio contrast align',
            'magazine'=>'measure intro',
            'atlas-editorial'=>'proportion intro order',
            'cover-rail'=>'side proportion arrows',
            'minimal-album-page'=>'align measure',
            'panel-notes'=>'measure order line',
            'quiet-stack'=>'measure align',
            'signal-stack'=>'numbers title',
            'split-story'=>'side proportion mobileOrder sticky',
        ],
        'photo'=>[
            'grid-classica'=>'columns ratio',
            'masonry-portfolio'=>'columns boxed balance',
            'magazine-split'=>'side proportion motion',
            'masonry-full'=>'columns',
            'grid-compatta'=>'cell height adaptive',
            'grid-ampia'=>'rhythm tooltip',
            'gallery-wall-scroll'=>'wide tall divider columns rhythm arrows',
            'caption-rail'=>'measure',
            'drift-scape'=>'alternate rhythm',
            'edge-tiles'=>'columns ratio frame',
            'mono-grid'=>'columns ratio',
            'polaroid-gallery'=>'frame tilt shadow columns',
            'prism-weave'=>'rhythm ratio mobileOrder',
            'quiet-masonry'=>'columns',
            'strip-grid'=>'height alternate',
        ],
        'section'=>[
            'category'=>'columns ratio subcategories category tags excerpt', 'tag'=>'columns ratio category tags excerpt', 'search'=>'columns ratio category tags excerpt',
            'collection'=>'columns ratio caption lightboxCounter lightboxTitle lightboxCaption', 'about'=>'measure', 'privacy'=>'measure',
            'cookie'=>'measure', 'license'=>'measure', 'navigation'=>'',
        ],
    ];

    private const SHARED = 'spacing edge width top bottom lead gap rowGap legendGap';
    private const CAPTION = 'title touch source position align lines numbers counter arrow count year effect focus';
    private const FIELDS = [
        'home'=>'heading subtitle kicker more content limit sort',
        'archive'=>'heading subtitle category',
        'page'=>'heading subtitle description category tags date location equipment sharing breadcrumbs counter',
        'photo'=>'caption download lightboxCounter lightboxTitle lightboxCaption lightboxEquipment exif',
        'section'=>'heading subtitle breadcrumbs',
    ];
    public const RESPONSIVE = ['edge','width','top','bottom','lead','gap','rowGap','legendGap','columns','height','thumbHeight','cardWidth','cell','measure','proportion','lanes','frame'];
    public const RANGE = [
        'edge'=>[0,180], 'width'=>[480,2800], 'top'=>[0,300], 'bottom'=>[0,300], 'lead'=>[0,240],
        'gap'=>[0,100], 'rowGap'=>[0,220], 'legendGap'=>[0,100], 'lines'=>[1,8], 'height'=>[120,1400],
        'lanes'=>[1,6], 'speed'=>[10,240], 'perAlbum'=>[0,100], 'columns'=>[1,8], 'intensity'=>[0,100],
        'rhythm'=>[2,12], 'interval'=>[2,60], 'proportion'=>[25,75], 'batch'=>[1,30], 'peek'=>[0,40],
        'thumbHeight'=>[32,250], 'contrast'=>[0,90], 'cardWidth'=>[18,100], 'frame'=>[0,48],
        'tilt'=>[0,12], 'measure'=>[20,110], 'cell'=>[90,620], 'wide'=>[100,260], 'tall'=>[30,100],
        'divider'=>[0,40], 'limit'=>[0,5000],
    ];
    public const OPTIONS = [
        'title'=>'always hover off', 'touch'=>'always off', 'source'=>'album photo caption',
        'position'=>'below overlay', 'align'=>'left center right', 'numbers'=>'off index total',
        'spacing'=>'compact normal wide', 'effect'=>'none zoom fade', 'focus'=>'center top bottom left right',
        'motion'=>'manual auto', 'direction'=>'vertical horizontal', 'side'=>'left right',
        'feature'=>'regular large', 'ratio'=>'original 1/1 3/2 4/3 16/9 2/3 3/4',
        'lastRow'=>'fill left', 'transition'=>'none fade slide', 'interaction'=>'hover click',
        'surface'=>'light dark', 'grouping'=>'category year none', 'single'=>'wide card',
        'dateSource'=>'shoot published', 'dateFormat'=>'year month full', 'order'=>'first last', 'mobileOrder'=>'first last',
        'balance'=>'balance auto', 'caption'=>'always hover off', 'content'=>'albums photos',
        'sort'=>'default latest oldest name', 'profile'=>'legacy modern',
    ];

    /** @return array<string, list<int|string>> Allowed values, or the two ends of a numeric range. */
    public static function fields(string $family, string $model): array
    {
        $base = ($family === 'site' ? 'profile hideNumbers hideCounters ' : '') . self::SHARED . ' ';
        if ($family === 'site') {
            $base .= self::CAPTION . ' breadcrumbs lightboxCounter lightboxTitle lightboxCaption lightboxEquipment exif';
        } else {
            if (!isset(self::FIELDS[$family])) return [];
            $base .= self::FIELDS[$family] . ' ';
            if ($family !== 'page' && ($family !== 'section' || in_array($model, ['category','tag','search','collection'], true))) {
                $base .= self::CAPTION . ' ';
            }
            $base .= self::MODELS[$family][$model] ?? '';
        }
        if ($family === 'section' && $model === 'navigation') $base = 'edge width top bottom gap';
        $names = array_unique(explode(' ', trim($base)));
        // The text is the navigable link on list layouts. Do not offer to hide it.
        $skip = match ($family) {
            'photo' => ['title','year','count'],
            'archive' => ['counter'],
            'home' => ['year','count','counter','kicker'],
            'section' => ['source','counter','arrow','numbers'],
            default => [],
        };
        if ($family === 'home') {
            if ($model === 'snap') $skip = array_merge($skip,['content','source','title','position','touch','more','kicker','heading','subtitle']);
            if ($model === 'snap') $skip = array_merge($skip,['width','top','bottom','lead','gap','rowGap','legendGap','lines','arrow','effect']);
            if ($model === 'slideshow') $skip = array_merge($skip,['width','top','bottom','lead','gap','rowGap','legendGap','position','arrow','effect']);
            if ($model === 'gallery') $skip = array_merge($skip,['width','top','bottom','lead','rowGap','legendGap','lines','arrow','effect']);
            if ($model === 'split') $skip = array_merge($skip,['title','touch','position']);
            if (in_array($model,['editorial','filmstrip','all'],true)) $skip = array_diff($skip,['kicker']);
            if (in_array($model,['classic','all'],true)) $skip = array_diff($skip,['count']);
            if (in_array($model,['snap','all'],true)) $skip = array_diff($skip,['year']);
            if (in_array($model,['classic','slideshow','gallery','all'],true)) $skip = array_diff($skip,['counter']);
        }
        if ($family === 'section' && in_array($model,['category','tag','search','collection'],true)) {
            $skip = array_diff($skip,['year']);
        }
        if ($family === 'archive' && in_array($model,['index-minimal','editorial-index','split-showcase'],true)) {
            $skip = array_merge($skip,['title','touch','position']);
        }
        // Beside or over the photo there is no gap between photo and text.
        if ($family === 'archive' && !in_array($model,['classic','contact-sheet','polaroid','all'],true)) $skip[] = 'legendGap';
        if ($family === 'photo' && !in_array($model,['gallery-wall-scroll','all'],true)) $skip[] = 'counter';
        $out = [];
        foreach (array_diff($names,$skip) as $key) {
            if ($key === '') continue;
            $out[$key] = self::RANGE[$key] ?? explode(' ', self::OPTIONS[$key] ?? 'on off');
            if ($family === 'archive' && $key === 'source') $out[$key] = ['album','caption'];
            if ($key === 'grouping') $out[$key] = [$model === 'chronicle' ? 'year' : 'category','none'];
            if (in_array($key, self::RESPONSIVE, true)) {
                foreach (['Tablet','Mobile'] as $suffix) $out[$key . $suffix] = $out[$key];
            }
        }
        return $out;
    }

    /**
     * Absent fields are untouched. Only an explicit empty string removes an override.
     *
     * @param array<string, mixed> $current
     * @param array<array-key, mixed> $input
     * @param array<string, list<int|string>> $fields
     * @return array<string, mixed>
     */
    public static function patch(array $current, array $input, array $fields): array
    {
        foreach ($input as $key => $value) {
            if (!isset($fields[$key]) || (!is_string($value) && !is_int($value))) throw new \InvalidArgumentException('field');
            if ($value === '') {
                unset($current[$key]);
                continue;
            }
            $spec = $fields[$key];
            if (is_int($spec[0])) {
                $value = filter_var($value, FILTER_VALIDATE_INT);
                if ($value === false || $value < $spec[0] || $value > $spec[1]) throw new \InvalidArgumentException('range');
            } elseif (!in_array($value, $spec, true)) {
                throw new \InvalidArgumentException('choice');
            }
            $current[$key] = $value;
        }
        return $current;
    }

    /** @return array{scope: string, values: array<string, mixed>, expires: int}|null */
    public static function preview(): ?array
    {
        $key = $_GET['ap_preview'] ?? '';
        $draft = is_string($key) ? ($_SESSION['ap_previews'][$key] ?? null) : null;
        return $draft && $draft['expires'] >= time() && ($_SESSION['admin_role'] ?? '') === 'admin'
            && AdminSession::isCurrent() ? $draft : null;
    }

    /** @param array{scope: string, values: array<string, mixed>, expires: int}|null $preview */
    public function __construct(private SettingsService $settings, private ?array $preview = null) {}

    /** @return array<string, mixed> */
    private function read(string $scope): array
    {
        $v = ($this->preview['scope'] ?? '') === $scope ? $this->preview['values'] : $this->settings->get('appearance.' . $scope, []);
        return is_array($v) ? $v : [];
    }

    /** @return array<string, mixed> */
    public function resolve(string $family, string $model, int $album = 0): array
    {
        $site = $this->read('site');
        $profile = $site['profile'] ?? $this->settings->get('appearance.profile', 'legacy');
        $base = ['profile'=>$profile];
        if ($profile === 'modern') {
            $base['numbers'] = 'off';
            if ($family === 'home' && in_array($model, ['masonry','editorial','justified','filmstrip','bento','gallery','parallax'], true)) $base['title'] = 'hover';
        } elseif ($family === 'home') {
            if (in_array($model, ['editorial','bento','justified','filmstrip','gallery','parallax'], true)) {
                $base += ['title'=>'hover','position'=>'overlay'];
            }
            if ($model === 'filmstrip') $base += ['perforations'=>'on','restart'=>'on'];
            if (!in_array($model, ['filmstrip','split'], true)) $base['numbers'] = 'off';
        } elseif ($family === 'archive') {
            if (!in_array($model, ['contact-sheet','editorial-index','panorama','split-showcase'], true)) $base['numbers'] = 'off';
            if ($model === 'contact-sheet') $base += ['title'=>'hover','position'=>'overlay'];
        } elseif ($family === 'photo') {
            $base['numbers'] = 'off';
        }
        $scope = "$family.$model";
        $layers = [$base, $site, $this->read($family), $this->read($scope)];
        if ($album && in_array($family,['photo','page'],true)) $layers[] = $this->read("album.$album.$scope");
        $values = [];
        foreach ($layers as $layer) {
            if (isset($layer['spacing'])) {
                [$gap,$row,$pad] = match ($layer['spacing']) {
                    'compact'=>[8,14,24], 'wide'=>[36,72,88], default=>[20,36,48],
                };
                $layer += ['gap'=>$gap,'rowGap'=>$row,'top'=>$pad,'bottom'=>$pad,'lead'=>$pad,'legendGap'=>intdiv($gap,2)];
            }
            $values = array_replace($values,$layer);
        }
        if (($site['hideNumbers'] ?? '') === 'on') $values['numbers'] = 'off';
        if (($site['hideCounters'] ?? '') === 'on') $values['counter'] = $values['lightboxCounter'] = 'off';
        if ($family === 'photo' && isset($values['caption'])) $values['title'] = $values['caption'];
        if (($values['title'] ?? '') === 'hover') $values += ['touch'=>'always'];
        return $values;
    }

    /** The order of an archive nobody has sorted yet. */
    public static function archiveSort(SettingsService $settings, string $model): string
    {
        $look = (new self($settings, self::preview()))->resolve('archive', $model);
        // Year headings only make sense in the order of the date they show.
        if ($model === 'chronicle') return ($look['dateSource'] ?? '') === 'published' ? 'published_desc' : 'shoot_date_desc';
        return $look['profile'] === 'modern' ? 'series' : 'published_desc';
    }

    public static function homeMode(SettingsService $settings, string $model): string
    {
        $look = (new self($settings, self::preview()))->resolve('home',$model);
        return ($look['content'] ?? $settings->get('home.content_mode') ?? ($look['profile'] === 'modern' ? 'albums' : 'photos')) === 'photos' ? 'photos' : 'albums';
    }
}
