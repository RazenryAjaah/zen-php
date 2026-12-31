<?php

namespace App\Core;

/**
 * Reusable REST API Query Engine (Filtering, Sorting, Search, Includes, Sparse Fields, Offset & Cursor Pagination).
 *
 * Example URL:
 *   GET /api/v1/products?search=zen&filter[price_gte]=50000&sort=-price,name&fields=id,name,price&per_page=20&page=1
 *   GET /api/v1/products?pagination=cursor&per_page=20&cursor=eyJpZCI6MjB9
 */
class ApiQuery
{
    protected Model $query;
    protected Request $request;

    /** @var string[] */
    protected array $allowedFilters = [];
    /** @var string[] */
    protected array $allowedSorts = [];
    /** @var string[] */
    protected array $searchableColumns = [];
    /** @var string[] */
    protected array $allowedIncludes = [];
    /** @var string[] */
    protected array $allowedFields = [];
    protected ?string $defaultSort = null;
    protected int $defaultPerPage;
    protected int $maxPerPage;
    protected bool $applied = false;

    public function __construct(string|Model $model, ?Request $request = null)
    {
        $this->query = is_string($model) ? new $model() : $model;
        $this->request = $request ?? Request::capture();
        $this->defaultPerPage = (int) Config::get('api.default_per_page', 15);
        $this->maxPerPage = (int) Config::get('api.max_per_page', 100);
    }

    public static function for(string|Model $model, ?Request $request = null): static
    {
        return new static($model, $request);
    }

    public function allowedFilters(array $columns): static
    {
        $this->allowedFilters = $columns;
        return $this;
    }

    public function allowedSorts(array $columns): static
    {
        $this->allowedSorts = $columns;
        return $this;
    }

    public function searchable(array $columns): static
    {
        $this->searchableColumns = $columns;
        return $this;
    }

    public function allowedIncludes(array $relations): static
    {
        $this->allowedIncludes = $relations;
        return $this;
    }

    public function allowedFields(array $fields): static
    {
        $this->allowedFields = $fields;
        return $this;
    }

    public function defaultSort(string $sort): static
    {
        $this->defaultSort = $sort;
        return $this;
    }

    public function perPageLimit(int $default, int $max = 100): static
    {
        $this->defaultPerPage = max(1, $default);
        $this->maxPerPage = max($this->defaultPerPage, $max);
        return $this;
    }

    public function getQuery(): Model
    {
        if (!$this->applied) {
            $this->applyConstraints(true);
        }
        return $this->query;
    }

    protected function resolvePerPage(): int
    {
        $requested = (int) $this->request->get('per_page', $this->defaultPerPage);
        if ($requested < 1) {
            return $this->defaultPerPage;
        }
        return min($requested, $this->maxPerPage);
    }

    protected function applyConstraints(bool $applySorting = true): void
    {
        $this->applied = true;

        // 1. Search (`?search=foo` or `?q=foo`)
        $term = trim((string) ($this->request->get('search') ?? $this->request->get('q') ?? ''));
        if ($term !== '' && !empty($this->searchableColumns)) {
            $this->query->search($this->searchableColumns, $term);
        }

        // 2. Filters (`?filter[col]=val`, `?filter[price_gte]=100`, or flat `?price_gte=100`)
        if (!empty($this->allowedFilters)) {
            $rawFilters = [];
            $nested = $this->request->get('filter');
            if (is_array($nested)) {
                $rawFilters = $nested;
            }

            // Also inspect flat query params for whitelisted columns & operator suffixes
            $allQuery = $this->request->all();
            foreach ($allQuery as $k => $v) {
                if (in_array($k, ['filter', 'sort', 'search', 'q', 'fields', 'include', 'page', 'per_page', 'cursor', 'pagination'], true)) {
                    continue;
                }
                if (!array_key_exists($k, $rawFilters)) {
                    $rawFilters[$k] = $v;
                }
            }

            foreach ($rawFilters as $key => $val) {
                if ($val === '' || $val === null) {
                    continue;
                }
                $this->applySingleFilter((string) $key, $val);
            }
        }

        // 3. Eager-load Includes (`?include=category,tags`)
        $includeParam = (string) $this->request->get('include', '');
        if ($includeParam !== '' && !empty($this->allowedIncludes)) {
            $requested = array_values(array_filter(array_map('trim', explode(',', $includeParam))));
            $valid = array_values(array_intersect($requested, $this->allowedIncludes));
            if (!empty($valid)) {
                $this->query->with($valid);
            }
        }

        // 4. Sorting (`?sort=-price,name`)
        if ($applySorting) {
            $sortParam = trim((string) $this->request->get('sort', $this->defaultSort ?? ''));
            if ($sortParam !== '') {
                foreach (explode(',', $sortParam) as $part) {
                    $part = trim($part);
                    if ($part === '') {
                        continue;
                    }
                    $direction = 'ASC';
                    if (str_starts_with($part, '-')) {
                        $direction = 'DESC';
                        $part = substr($part, 1);
                    }
                    if (in_array($part, $this->allowedSorts, true)) {
                        $this->query->orderBy($part, $direction);
                    }
                }
            }
        }
    }

    protected function applySingleFilter(string $key, mixed $value): void
    {
        $suffixMap = [
            '_gte'  => '>=',
            '_lte'  => '<=',
            '_gt'   => '>',
            '_lt'   => '<',
            '_ne'   => '!=',
            '_like' => 'LIKE',
            '_in'   => 'IN',
        ];

        $column = $key;
        $operator = '=';

        foreach ($suffixMap as $suffix => $op) {
            if (str_ends_with($key, $suffix)) {
                $candidate = substr($key, 0, -strlen($suffix));
                if (in_array($candidate, $this->allowedFilters, true)) {
                    $column = $candidate;
                    $operator = $op;
                    break;
                }
            }
        }

        if (!in_array($column, $this->allowedFilters, true)) {
            return;
        }

        if ($operator === 'IN') {
            $items = is_array($value)
                ? $value
                : array_values(array_filter(array_map('trim', explode(',', (string) $value)), static fn($v) => $v !== ''));
            if (!empty($items)) {
                $this->query->whereIn($column, $items);
            }
            return;
        }

        if ($operator === 'LIKE') {
            $this->query->where($column, 'LIKE', '%' . (string) $value . '%');
            return;
        }

        $this->query->where($column, $operator, $value);
    }

    protected function requestedFields(): array
    {
        $fieldsParam = trim((string) $this->request->get('fields', ''));
        if ($fieldsParam === '' || empty($this->allowedFields)) {
            return [];
        }
        $requested = array_values(array_filter(array_map('trim', explode(',', $fieldsParam))));
        return array_values(array_intersect($requested, $this->allowedFields));
    }

    protected function formatItems(array $items, ?string $resourceClass): array
    {
        if ($resourceClass !== null && class_exists($resourceClass) && is_subclass_of($resourceClass, ApiResource::class)) {
            $formatted = $resourceClass::collection($items);
        } else {
            $formatted = array_map(
                static fn($item) => ($item instanceof Model) ? $item->toArray() : (array) $item,
                $items
            );
        }

        $fields = $this->requestedFields();
        if (!empty($fields)) {
            $allowedMap = array_flip($fields);
            $formatted = array_map(
                static fn(array $row) => array_intersect_key($row, $allowedMap),
                $formatted
            );
        }

        return $formatted;
    }

    /**
     * Execute offset-based pagination and return standard `{ data, links, pagination }`.
     */
    public function paginate(?string $resourceClass = null): array
    {
        $this->applyConstraints(true);
        $perPage = $this->resolvePerPage();
        $page = max(1, (int) $this->request->get('page', 1));

        $paginator = $this->query->paginate($perPage, 'page', $page);
        $items = $this->formatItems($paginator->items(), $resourceClass);

        return [
            'data'  => $items,
            'links' => [
                'first' => $paginator->url(1),
                'last'  => $paginator->url($paginator->lastPage()),
                'prev'  => $paginator->previousPageUrl(),
                'next'  => $paginator->nextPageUrl(),
            ],
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ];
    }

    /**
     * Execute high-performance keyset/cursor pagination (`?cursor=...&per_page=20`).
     */
    public function cursorPaginate(?string $resourceClass = null, string $cursorColumn = 'id', string $direction = 'ASC'): array
    {
        $this->applyConstraints(false);
        $perPage = $this->resolvePerPage();
        $dir = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';

        $cursorToken = trim((string) $this->request->get('cursor', ''));
        if ($cursorToken !== '') {
            $decoded = json_decode((string) base64_decode(strtr($cursorToken, '-_', '+/'), true), true);
            if (is_array($decoded) && array_key_exists('v', $decoded)) {
                $op = $dir === 'DESC' ? '<' : '>';
                $this->query->where($cursorColumn, $op, $decoded['v']);
            }
        }

        $this->query->orderBy($cursorColumn, $dir)->limit($perPage + 1);
        $collection = $this->query->get()->all();

        $hasMore = count($collection) > $perPage;
        if ($hasMore) {
            array_pop($collection);
        }

        $nextCursor = null;
        if ($hasMore && !empty($collection)) {
            $last = end($collection);
            $lastVal = is_object($last) ? ($last->{$cursorColumn} ?? null) : ($last[$cursorColumn] ?? null);
            if ($lastVal !== null) {
                $nextCursor = rtrim(strtr(base64_encode((string) json_encode(['v' => $lastVal])), '+/', '-_'), '=');
            }
        }

        return [
            'data' => $this->formatItems($collection, $resourceClass),
            'meta' => [
                'per_page'    => $perPage,
                'next_cursor' => $nextCursor,
                'has_more'    => $hasMore,
            ],
        ];
    }

    /**
     * Automatically use cursor pagination if `?cursor` or `?pagination=cursor` is present; otherwise offset pagination.
     */
    public function autoPaginate(?string $resourceClass = null, string $cursorColumn = 'id'): array
    {
        if ($this->request->has('cursor') || strtolower((string) $this->request->get('pagination', '')) === 'cursor') {
            $sort = (string) $this->request->get('sort', '');
            $dir = str_starts_with($sort, '-') ? 'DESC' : 'ASC';
            return $this->cursorPaginate($resourceClass, $cursorColumn, $dir);
        }
        return $this->paginate($resourceClass);
    }

    /**
     * Return all matched rows (non-paginated) formatted via Resource & sparse fields.
     */
    public function get(?string $resourceClass = null): array
    {
        $this->applyConstraints(true);
        return $this->formatItems($this->query->get()->all(), $resourceClass);
    }
}
