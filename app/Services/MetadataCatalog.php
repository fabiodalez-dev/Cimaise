<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use PDO;

final class MetadataCatalog
{
    /** Keep identifiers and ordering independent of the request. */
    private const CATALOGS = [
        'cameras' => [['make', 'model', 'type'], 'make, model'],
        'lenses' => [['brand', 'model', 'focal_min', 'focal_max', 'aperture_min'], 'brand, model'],
        'films' => [['brand', 'name', 'iso', 'format', 'type'], 'brand, name'],
        'labs' => [['name', 'city', 'country'], 'name'],
        'developers' => [['name', 'process', 'notes'], 'name'],
        'tags' => [['name', 'slug'], 'name'],
    ];

    public function __construct(private readonly Database $db) {}

    /**
     * @param array<mixed> $params
     * @return array{page: int, pages: int, total: int, filters: array{search: string}, items: list<array<string, mixed>>}
     */
    public function page(string $catalog, array $params): array
    {
        if (!isset(self::CATALOGS[$catalog])) {
            throw new \InvalidArgumentException('Unknown catalog');
        }
        [$columns, $order] = self::CATALOGS[$catalog];
        $search = trim((string)($params['search'] ?? ''));
        $conditions = [];
        $bindings = [];
        foreach (preg_split('/\s+/u', $search, 6, PREG_SPLIT_NO_EMPTY) ?: [] as $i => $word) {
            $matches = [];
            foreach ($columns as $column) {
                $key = ":word{$i}_{$column}";
                $matches[] = "`{$column}` LIKE {$key} ESCAPE '!'";
                $bindings[$key] = '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            }
            $conditions[] = '(' . implode(' OR ', $matches) . ')';
        }
        $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $pdo = $this->db->pdo();
        $count = $pdo->prepare("SELECT COUNT(*) FROM {$catalog}{$where}");
        $count->execute($bindings);
        $total = (int)$count->fetchColumn();
        $size = 20;
        $pages = max(1, (int)ceil($total / $size));
        $page = max(1, min($pages, (int)($params['page'] ?? 1)));
        $select = $catalog === 'tags'
            ? 'id, name, slug, created_at, (SELECT COUNT(*) FROM album_tag WHERE tag_id = tags.id) AS usage_count'
            : 'id, ' . implode(', ', $columns);
        $stmt = $pdo->prepare("SELECT {$select} FROM {$catalog}{$where} ORDER BY {$order}, id LIMIT :size OFFSET :offset");
        foreach ($bindings as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':size', $size, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $size, PDO::PARAM_INT);
        $stmt->execute();
        return compact('page', 'pages', 'total') + ['filters' => compact('search'), 'items' => $stmt->fetchAll()];
    }
}
