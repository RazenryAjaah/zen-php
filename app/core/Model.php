<?php

namespace App\Core;

use App\Core\Relations\BelongsTo;
use App\Core\Relations\BelongsToMany;
use App\Core\Relations\HasMany;
use App\Core\Relations\HasOne;
use App\Core\Relations\Relation;
use Database\Database;

/**
 * Zen PHP Active Record ORM Model
 *
 * Supports fluent query chaining (both static entry and instance chaining),
 * mass-assignment protection ($fillable/$guarded), attribute casting ($casts),
 * hidden/visible serialization, relationships (HasOne, HasMany, BelongsTo, BelongsToMany),
 * eager loading (`with`), `whereHas` with callback filtering, SoftDeletes, and Factories.
 *
 * @method static static where(string $column, mixed $operator = null, mixed $value = null)
 * @method static static orWhere(string $column, mixed $operator = null, mixed $value = null)
 * @method static static whereIn(string $column, array $values)
 * @method static static whereNull(string $column)
 * @method static static whereNotNull(string $column)
 * @method static static select(string|array $columns = '*')
 * @method static static join(string $table, string $first, string $operator, string $second, string $type = 'INNER')
 * @method static static leftJoin(string $table, string $first, string $operator, string $second)
 * @method static static orderBy(string $column, string $direction = 'ASC')
 * @method static static limit(int $limit, int $offset = 0)
 * @method static static with(string|array $relations)
 * @method static static withTrashed()
 * @method static static onlyTrashed()
 * @method static static withoutTrashed()
 */
class Model implements \JsonSerializable
{
    protected $table;
    protected $primaryKey = 'id';
    protected $fillable = [];
    protected $guarded = ['id'];
    protected ?Database $db = null;
    protected $attributes = [];
    protected $casts = [];
    protected $hidden = [];
    protected $visible = [];
    protected $relations = [];
    protected $withRelations = [];
    protected $softDeleteScope = null; // 'with', 'only', 'without', or null
    protected bool $exists = false;
    protected bool $timestamps = false;

    /** @var array<string, array<string, callable[]>> */
    protected static array $modelHooks = [];

    public static function observe(string|object $observer): void
    {
        $obj = is_string($observer) ? Container::getInstance()->make($observer) : $observer;
        foreach (['creating', 'created', 'updating', 'updated', 'deleting', 'deleted'] as $event) {
            if (method_exists($obj, $event)) {
                static::$modelHooks[static::class][$event][] = fn(self $model) => $obj->{$event}($model);
            }
        }
    }

    public static function creating(callable $cb): void { static::$modelHooks[static::class]['creating'][] = $cb; }
    public static function created(callable $cb): void { static::$modelHooks[static::class]['created'][] = $cb; }
    public static function updating(callable $cb): void { static::$modelHooks[static::class]['updating'][] = $cb; }
    public static function updated(callable $cb): void { static::$modelHooks[static::class]['updated'][] = $cb; }
    public static function deleting(callable $cb): void { static::$modelHooks[static::class]['deleting'][] = $cb; }
    public static function deleted(callable $cb): void { static::$modelHooks[static::class]['deleted'][] = $cb; }

    public static function clearObservers(): void
    {
        unset(static::$modelHooks[static::class]);
    }

    protected function fireModelEvent(string $event): bool
    {
        foreach (static::$modelHooks[static::class][$event] ?? [] as $cb) {
            if ($cb($this) === false) {
                return false;
            }
        }
        return true;
    }

    public function __construct(array $attributes = [])
    {
        if (!$this->table) {
            if (str_contains(static::class, '@anonymous')) {
                $this->table = 'models';
            } else {
                $this->table = strtolower(basename(str_replace('\\', '/', static::class))) . 's';
            }
        }

        foreach ($attributes as $key => $value) {
            $this->$key = $value;
        }
    }

    public function getPrimaryKey(): string
    {
        return $this->primaryKey;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    public function getFillable(): array
    {
        return $this->fillable;
    }

    public function getDbInstance(): Database
    {
        if ($this->db === null) {
            $this->db = new Database();
            $this->db->table($this->table);
        }
        return $this->db;
    }

    public function existsInDatabase(): bool
    {
        return $this->exists;
    }

    /**
     * Filter attributes against $fillable / $guarded to prevent Mass Assignment attacks.
     */
    protected function filterMassAssignable(array $data): array
    {
        if (!empty($this->fillable)) {
            return array_intersect_key($data, array_flip($this->fillable));
        }

        if (!empty($this->guarded)) {
            if (in_array('*', $this->guarded, true)) {
                return [];
            }
            return array_diff_key($data, array_flip($this->guarded));
        }

        return $data;
    }

    /**
     * Route fluent query methods cleanly for BOTH static (`User::where(...)`) and chained (`->where(...)`) calls!
     */
    public function __call(string $method, array $parameters): mixed
    {
        return match ($method) {
            'where'        => $this->applyWhere(...$parameters),
            'orWhere'      => $this->applyOrWhere(...$parameters),
            'whereIn'      => $this->applyWhereIn(...$parameters),
            'whereNull'    => $this->applyWhereNull(...$parameters),
            'whereNotNull' => $this->applyWhereNotNull(...$parameters),
            'select'       => $this->applySelect(...$parameters),
            'distinct'     => $this->applyDistinct(),
            'groupBy'      => $this->applyGroupBy(...$parameters),
            'having'       => $this->applyHaving(...$parameters),
            'join'         => $this->applyJoin(...$parameters),
            'leftJoin'     => $this->applyLeftJoin(...$parameters),
            'orderBy'      => $this->applyOrderBy(...$parameters),
            'limit'        => $this->applyLimit(...$parameters),
            'with'         => $this->applyWith(...$parameters),
            'search'       => $this->applySearch(...$parameters),
            default        => throw new \BadMethodCallException("Method " . static::class . "::{$method}() does not exist."),
        };
    }

    public static function __callStatic(string $method, array $parameters): mixed
    {
        if ($method === 'factory') {
            return static::factory(...$parameters);
        }
        return (new static())->$method(...$parameters);
    }

    protected function applyWhere(string|callable $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 1) {
            $this->getDbInstance()->where($column);
        } elseif (func_num_args() === 2) {
            $this->getDbInstance()->where($column, $operator);
        } else {
            $this->getDbInstance()->where($column, $operator, $value);
        }
        return $this;
    }

    protected function applyOrWhere(string $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 2) {
            $this->getDbInstance()->orWhere($column, $operator);
        } else {
            $this->getDbInstance()->orWhere($column, $operator, $value);
        }
        return $this;
    }

    protected function applyWhereIn(string $column, array $values): static
    {
        $this->getDbInstance()->whereIn($column, $values);
        return $this;
    }

    protected function applyWhereNull(string $column): static
    {
        $this->getDbInstance()->whereNull($column);
        return $this;
    }

    protected function applyWhereNotNull(string $column): static
    {
        $this->getDbInstance()->whereNotNull($column);
        return $this;
    }

    protected function applySelect(string|array $columns = '*'): static
    {
        $this->getDbInstance()->select($columns);
        return $this;
    }

    protected function applyDistinct(): static
    {
        $this->getDbInstance()->distinct();
        return $this;
    }

    protected function applyGroupBy(string|array $columns): static
    {
        $this->getDbInstance()->groupBy($columns);
        return $this;
    }

    protected function applyHaving(string $column, string $operator, mixed $value): static
    {
        $this->getDbInstance()->having($column, $operator, $value);
        return $this;
    }

    protected function applyJoin(string $table, string $first, string $operator, string $second, string $type = 'INNER'): static
    {
        $this->getDbInstance()->join($table, $first, $operator, $second, $type);
        return $this;
    }

    protected function applyLeftJoin(string $table, string $first, string $operator, string $second): static
    {
        $this->getDbInstance()->leftJoin($table, $first, $operator, $second);
        return $this;
    }

    protected function applyOrderBy(string $column, string $direction = 'ASC'): static
    {
        $this->getDbInstance()->orderBy($column, $direction);
        return $this;
    }

    protected function applyLimit(int $limit, int $offset = 0): static
    {
        $this->getDbInstance()->limit($limit, $offset);
        return $this;
    }

    protected function applyWith(string|array $relations): static
    {
        $list = is_array($relations) ? $relations : func_get_args();
        $this->withRelations = array_values(array_unique(array_merge($this->withRelations, $list)));
        return $this;
    }

    /**
     * Beginner-friendly multi-column LIKE search: Product::search(['name', 'description'], 'keyboard')->get()
     */
    protected function applySearch(string|array $columns, string $term): static
    {
        $term = trim($term);
        if ($term === '') {
            return $this;
        }
        $cols = is_array($columns) ? $columns : [$columns];
        $clauses = [];
        $params = [];
        foreach ($cols as $col) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', (string)$col)) {
                throw new \InvalidArgumentException("Unsafe search column: {$col}");
            }
            $clauses[] = "{$col} LIKE ?";
            $params[] = "%{$term}%";
        }
        if (!empty($clauses)) {
            $this->getDbInstance()->whereRaw('(' . implode(' OR ', $clauses) . ')', $params);
        }
        return $this;
    }

    /**
     * Create a new factory instance for the model.
     */
    public static function factory(int $count = 1): Factory
    {
        $modelClass = static::class;
        $shortName = str_contains($modelClass, '@anonymous')
            ? 'User'
            : (new \ReflectionClass($modelClass))->getShortName();

        $factoryClasses = [
            "Database\\Factories\\{$shortName}Factory",
            "Database\\Factories\\{$shortName}",
            "App\\Factories\\{$shortName}Factory",
        ];

        foreach ($factoryClasses as $factoryClass) {
            if (class_exists($factoryClass)) {
                $factory = new $factoryClass();
                return $count > 1 ? $factory->count($count) : $factory;
            }
        }

        $anonymousFactory = new class($modelClass) extends Factory {
            public function __construct(private string $targetModel)
            {
                $this->model = $targetModel;
            }
            public function definition(): array
            {
                return [];
            }
        };

        return $count > 1 ? $anonymousFactory->count($count) : $anonymousFactory;
    }

    public function __set(string $name, mixed $value): void
    {
        $mutator = 'set' . str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $name))) . 'Attribute';
        if (method_exists($this, $mutator)) {
            $value = $this->$mutator($value);
        }
        $this->attributes[$name] = $this->castAttribute($name, $value);
    }

    public function __get(string $name): mixed
    {
        if (array_key_exists($name, $this->relations)) {
            return $this->relations[$name];
        }

        $accessor = 'get' . str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $name))) . 'Attribute';
        $value = $this->attributes[$name] ?? null;

        if (method_exists($this, $accessor)) {
            return $this->$accessor($value);
        }

        if (method_exists($this, $name)) {
            $relation = $this->$name();
            if ($relation instanceof Relation) {
                $results = $relation->getResults();
                $this->relations[$name] = $results;
                return $results;
            }
            return $relation;
        }

        return $value;
    }

    public function __isset(string $name): bool
    {
        return array_key_exists($name, $this->attributes) || array_key_exists($name, $this->relations);
    }

    public function setRelation(string $relation, mixed $value): static
    {
        $this->relations[$relation] = $value;
        return $this;
    }

    protected function castAttribute(string $key, mixed $value): mixed
    {
        if (!isset($this->casts[$key]) || $value === null) {
            return $value;
        }

        return match (strtolower((string)$this->casts[$key])) {
            'int', 'integer'          => (int) $value,
            'real', 'float', 'double' => (float) $value,
            'bool', 'boolean'         => (bool) $value,
            'array', 'json'           => is_string($value) ? json_decode($value, true) : (array) $value,
            'date', 'datetime'        => is_string($value) ? new \DateTime($value) : $value,
            default                   => $value,
        };
    }

    // --- Soft Delete Helpers ---

    public function usesSoftDeletes(): bool
    {
        return method_exists($this, 'isSoftDeleteEnabled') && $this->isSoftDeleteEnabled();
    }

    public function withTrashed(): static
    {
        $this->softDeleteScope = 'with';
        return $this;
    }

    public function onlyTrashed(): static
    {
        $this->softDeleteScope = 'only';
        return $this;
    }

    public function withoutTrashed(): static
    {
        $this->softDeleteScope = 'without';
        return $this;
    }

    protected function applySoftDeleteScope(): void
    {
        if (!$this->usesSoftDeletes()) {
            return;
        }

        $column = method_exists($this, 'getDeletedAtColumn') ? $this->getDeletedAtColumn() : 'deleted_at';
        $fullColumn = "{$this->table}.{$column}";

        if ($this->softDeleteScope === 'only') {
            $this->getDbInstance()->whereNotNull($fullColumn);
        } elseif ($this->softDeleteScope !== 'with') {
            $this->getDbInstance()->whereNull($fullColumn);
        }
    }

    // --- Relationship Helpers ---

    public function hasOne(string $relatedModel, ?string $foreignKey = null, ?string $localKey = null): HasOne
    {
        $foreignKey = $foreignKey ?: strtolower(basename(str_replace('\\', '/', static::class))) . '_id';
        return new HasOne($this, $relatedModel, $foreignKey, $localKey ?? $this->primaryKey);
    }

    public function hasMany(string $relatedModel, ?string $foreignKey = null, ?string $localKey = null): HasMany
    {
        $foreignKey = $foreignKey ?: strtolower(basename(str_replace('\\', '/', static::class))) . '_id';
        return new HasMany($this, $relatedModel, $foreignKey, $localKey ?? $this->primaryKey);
    }

    public function belongsTo(string $relatedModel, ?string $foreignKey = null, string $ownerKey = 'id'): BelongsTo
    {
        $foreignKey = $foreignKey ?: strtolower(basename(str_replace('\\', '/', $relatedModel))) . '_id';
        return new BelongsTo($this, $relatedModel, $foreignKey, $ownerKey);
    }

    public function belongsToMany(
        string $relatedModel,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null
    ): BelongsToMany {
        return new BelongsToMany($this, $relatedModel, $table, $foreignPivotKey, $relatedPivotKey);
    }

    public function relationLoaded(string $relation): bool
    {
        return array_key_exists($relation, $this->relations);
    }

    // --- Relationship Existence Queries (whereHas WITH real callback constraints!) ---

    public static function has(string $relation, string $operator = '>=', int $count = 1): static
    {
        return static::whereHas($relation, null, $operator, $count);
    }

    public static function doesntHave(string $relation): static
    {
        return static::whereDoesntHave($relation);
    }

    public static function whereHas(string $relation, ?callable $callback = null, string $operator = '>=', int $count = 1): static
    {
        return (new static())->filterWhereHas($relation, $callback, $operator, $count);
    }

    public function filterWhereHas(string $relation, ?callable $callback = null, string $operator = '>=', int $count = 1): static
    {
        $relationObj = $this->{$relation}();
        if (!$relationObj instanceof Relation) {
            return $this;
        }

        [$subWhere, $subParams] = $this->buildRelationSubquery($relationObj, $callback);
        $relatedTable = (new ($relationObj->getRelatedModel())())->getTable();

        $safeOp = in_array($operator, ['=', '!=', '<', '>', '<=', '>='], true) ? $operator : '>=';
        $safeCount = max(0, $count);

        if ($safeCount === 1 && in_array($safeOp, ['>=', '>'], true) && $safeOp === '>=') {
            $this->getDbInstance()->whereRaw("EXISTS (SELECT 1 FROM {$relatedTable} WHERE {$subWhere})", $subParams);
        } else {
            $this->getDbInstance()->whereRaw("(SELECT COUNT(*) FROM {$relatedTable} WHERE {$subWhere}) {$safeOp} {$safeCount}", $subParams);
        }

        return $this;
    }

    public static function orWhereHas(string $relation, ?callable $callback = null): static
    {
        return (new static())->filterOrWhereHas($relation, $callback);
    }

    public function filterOrWhereHas(string $relation, ?callable $callback = null): static
    {
        $relationObj = $this->{$relation}();
        if (!$relationObj instanceof Relation) {
            return $this;
        }

        [$subWhere, $subParams] = $this->buildRelationSubquery($relationObj, $callback);
        $relatedTable = (new ($relationObj->getRelatedModel())())->getTable();

        $this->getDbInstance()->orWhereRaw("EXISTS (SELECT 1 FROM {$relatedTable} WHERE {$subWhere})", $subParams);
        return $this;
    }

    public static function whereDoesntHave(string $relation, ?callable $callback = null): static
    {
        return (new static())->filterWhereDoesntHave($relation, $callback);
    }

    public function filterWhereDoesntHave(string $relation, ?callable $callback = null): static
    {
        $relationObj = $this->{$relation}();
        if (!$relationObj instanceof Relation) {
            return $this;
        }

        [$subWhere, $subParams] = $this->buildRelationSubquery($relationObj, $callback);
        $relatedTable = (new ($relationObj->getRelatedModel())())->getTable();

        $this->getDbInstance()->whereRaw("NOT EXISTS (SELECT 1 FROM {$relatedTable} WHERE {$subWhere})", $subParams);
        return $this;
    }

    protected function buildRelationSubquery(Relation $relationObj, ?callable $callback = null): array
    {
        $relatedModelClass = $relationObj->getRelatedModel();
        $relatedModel = new $relatedModelClass();
        $relatedTable = $relatedModel->getTable();
        $foreignKey = $relationObj->getForeignKey();
        $localKey = $relationObj->getLocalKey();

        if ($relationObj instanceof BelongsTo) {
            $linkClause = "{$relatedTable}.{$localKey} = {$this->table}.{$foreignKey}";
        } else {
            $linkClause = "{$relatedTable}.{$foreignKey} = {$this->table}.{$localKey}";
        }

        $params = [];
        if ($callback) {
            $callback($relatedModel);
            $exported = $relatedModel->getDbInstance()->exportWhere();
            if ($exported['sql'] !== '') {
                $linkClause .= ' AND ' . $exported['sql'];
                $params = $exported['params'];
            }
        }

        return [$linkClause, $params];
    }

    // --- Execution Methods ---

    public static function all(): Collection
    {
        return (new static())->get();
    }

    public static function find(mixed $id): ?static
    {
        $instance = new static();
        $instance->applySoftDeleteScope();
        $pk = $instance->getPrimaryKey();
        $data = $instance->getDbInstance()->where("{$instance->table}.{$pk}", $id)->first();
        return $data ? static::hydrate($data) : null;
    }

    public function count(): int
    {
        $this->applySoftDeleteScope();
        return $this->getDbInstance()->count();
    }

    public function sum(string $column): float|int
    {
        $this->applySoftDeleteScope();
        return $this->getDbInstance()->sum($column);
    }

    public function avg(string $column): float
    {
        $this->applySoftDeleteScope();
        return $this->getDbInstance()->avg($column);
    }

    public function min(string $column): float|int|null
    {
        $this->applySoftDeleteScope();
        return $this->getDbInstance()->min($column);
    }

    public function max(string $column): float|int|null
    {
        $this->applySoftDeleteScope();
        return $this->getDbInstance()->max($column);
    }

    public function paginate(int $perPage = 15, string $pageName = 'page', ?int $page = null): \Database\Paginator
    {
        $this->applySoftDeleteScope();
        $paginator = $this->getDbInstance()->paginate($perPage, $pageName, $page);
        $paginator->items = array_map(fn($row) => static::hydrate($row), $paginator->items);
        return $paginator;
    }

    public function get(): Collection
    {
        $this->applySoftDeleteScope();
        $results = $this->getDbInstance()->get();

        $models = array_map(fn($data) => static::hydrate($data), $results);
        $collection = new Collection($models);

        if (!empty($this->withRelations) && $collection->isNotEmpty()) {
            $this->eagerLoadRelations($collection);
        }

        return $collection;
    }

    public function first(): ?static
    {
        $this->applySoftDeleteScope();
        $data = $this->getDbInstance()->first();
        if (!$data) {
            return null;
        }
        $model = static::hydrate($data);
        if (!empty($this->withRelations)) {
            $this->eagerLoadRelations(new Collection([$model]));
        }
        return $model;
    }

    protected function eagerLoadRelations(Collection $models): void
    {
        foreach ($this->withRelations as $relationName) {
            $firstModel = $models->first();
            if (!$firstModel || !method_exists($firstModel, $relationName)) {
                continue;
            }

            $relation = $firstModel->{$relationName}();
            if (!$relation instanceof Relation) {
                continue;
            }

            $relatedModelClass = $relation->getRelatedModel();
            $foreignKey = $relation->getForeignKey();
            $localKey = $relation->getLocalKey();

            if ($relation instanceof BelongsToMany) {
                $keys = array_values(array_filter(array_unique($models->pluck($localKey)->all())));
                if (empty($keys)) {
                    continue;
                }

                $pivotTable = $relation->getPivotTable();
                $foreignPivotKey = $relation->getForeignPivotKey();
                $relatedPivotKey = $relation->getRelatedPivotKey();

                $relatedInstance = new $relatedModelClass();
                $relatedTable = $relatedInstance->getTable();
                $relatedKey = $relatedInstance->getPrimaryKey();

                $db = new Database();
                $db->table($relatedTable)
                    ->select("{$relatedTable}.*, {$pivotTable}.{$foreignPivotKey} as _pivot_foreign_key")
                    ->join($pivotTable, "{$pivotTable}.{$relatedPivotKey}", '=', "{$relatedTable}.{$relatedKey}")
                    ->whereIn("{$pivotTable}.{$foreignPivotKey}", $keys);

                $results = $db->get();
                $dictionary = [];
                foreach ($results as $row) {
                    $fk = $row['_pivot_foreign_key'];
                    unset($row['_pivot_foreign_key']);
                    $dictionary[$fk][] = $relatedModelClass::hydrate($row);
                }

                foreach ($models as $model) {
                    $pkVal = $model->{$localKey};
                    $model->setRelation($relationName, new Collection($dictionary[$pkVal] ?? []));
                }
            } elseif ($relation instanceof BelongsTo) {
                $keys = array_values(array_filter(array_unique($models->pluck($foreignKey)->all())));
                if (empty($keys)) {
                    continue;
                }

                $relatedResults = $relatedModelClass::whereIn($localKey, $keys)->get();
                $dictionary = [];
                foreach ($relatedResults as $related) {
                    $dictionary[$related->{$localKey}] = $related;
                }

                foreach ($models as $model) {
                    $fkVal = $model->{$foreignKey};
                    $model->setRelation($relationName, $dictionary[$fkVal] ?? null);
                }
            } else {
                $keys = array_values(array_filter(array_unique($models->pluck($localKey)->all())));
                if (empty($keys)) {
                    continue;
                }

                $relatedResults = $relatedModelClass::whereIn($foreignKey, $keys)->get();
                $dictionary = [];
                foreach ($relatedResults as $related) {
                    $dictionary[$related->{$foreignKey}][] = $related;
                }

                foreach ($models as $model) {
                    $pkVal = $model->{$localKey};
                    $items = $dictionary[$pkVal] ?? [];
                    if ($relation instanceof HasOne) {
                        $model->setRelation($relationName, !empty($items) ? $items[0] : null);
                    } else {
                        $model->setRelation($relationName, new Collection($items));
                    }
                }
            }
        }
    }

    // --- Persistence (Safe & Scoped!) ---

    public static function create(array $data): static
    {
        $instance = new static();
        $filtered = $instance->filterMassAssignable($data);
        if (empty($filtered)) {
            throw new \InvalidArgumentException('No fillable attributes provided for ' . static::class . '::create().');
        }

        foreach ($filtered as $k => $v) {
            $instance->{$k} = $v;
        }
        if ($instance->timestamps) {
            $now = date('Y-m-d H:i:s');
            $filtered['created_at'] ??= $now;
            $filtered['updated_at'] ??= $now;
        }

        if (!$instance->fireModelEvent('creating')) {
            return $instance;
        }
        // Sync any attribute mutations applied by `creating` hooks
        foreach ($instance->attributes as $k => $v) {
            if (array_key_exists($k, $filtered) || empty($instance->fillable) || in_array($k, $instance->fillable, true)) {
                $filtered[$k] = $v;
            }
        }

        $instance->getDbInstance()->insert($filtered);
        $id = $instance->getDbInstance()->lastInsertId();
        $model = ($id ? static::find($id) : null) ?? static::hydrate(array_merge($filtered, [$instance->primaryKey => $id]));
        $model->fireModelEvent('created');
        return $model;
    }

    /**
     * Find first record matching $attributes, or create it with merged $values.
     */
    public static function firstOrCreate(array $attributes, array $values = []): static
    {
        $query = new static();
        foreach ($attributes as $col => $val) {
            $query->where($col, '=', $val);
        }
        $existing = $query->first();
        if ($existing !== null) {
            return $existing;
        }
        return static::create(array_merge($attributes, $values));
    }

    /**
     * Find first record matching $attributes and update it with $values, or create a new record.
     */
    public static function updateOrCreate(array $attributes, array $values = []): static
    {
        $query = new static();
        foreach ($attributes as $col => $val) {
            $query->where($col, '=', $val);
        }
        $existing = $query->first();
        if ($existing !== null) {
            $existing->update($values);
            return static::find($existing->{$existing->primaryKey}) ?? $existing;
        }
        return static::create(array_merge($attributes, $values));
    }

    public function save(): bool
    {
        $pk = $this->primaryKey;
        if ($this->exists && isset($this->attributes[$pk])) {
            $payload = $this->attributes;
            unset($payload[$pk]);
            return $this->update($payload);
        }

        $payload = $this->filterMassAssignable($this->attributes);
        if (empty($payload)) {
            return false;
        }

        $ok = $this->getDbInstance()->table($this->table)->insert($payload);
        if ($ok) {
            $id = $this->getDbInstance()->lastInsertId();
            if ($id) {
                $this->attributes[$pk] = is_numeric($id) ? (int)$id : $id;
            }
            $this->exists = true;
        }
        return $ok;
    }

    public function update(array $data): bool
    {
        $filtered = $this->filterMassAssignable($data);
        if (empty($filtered)) {
            return false;
        }

        $db = $this->getDbInstance();
        $pk = $this->primaryKey;

        // CRITICAL SAFETY: if called on a hydrated model without explicit WHERE, scope to this model's PK!
        if (!$db->hasWhereClauses()) {
            if (!isset($this->attributes[$pk])) {
                throw new \LogicException("Cannot update " . static::class . " without a primary key or explicit WHERE clause.");
            }
            $db->table($this->table)->where($pk, '=', $this->attributes[$pk]);
        }

        if (!$this->fireModelEvent('updating')) {
            return false;
        }
        if ($this->timestamps) {
            $filtered['updated_at'] ??= date('Y-m-d H:i:s');
        }

        $updated = $db->update($filtered);
        if ($updated) {
            foreach ($filtered as $k => $v) {
                $this->{$k} = $v;
            }
            $this->fireModelEvent('updated');
        }
        return $updated;
    }

    public function delete(mixed $id = null): bool
    {
        if (!$this->fireModelEvent('deleting')) {
            return false;
        }

        $db = $this->getDbInstance();
        $pk = $this->primaryKey;

        if ($id !== null) {
            $db->table($this->table)->where($pk, '=', $id);
        } elseif (!$db->hasWhereClauses()) {
            if (!isset($this->attributes[$pk])) {
                throw new \LogicException("Cannot delete " . static::class . " without an ID or explicit WHERE clause.");
            }
            $db->table($this->table)->where($pk, '=', $this->attributes[$pk]);
        }

        if ($this->usesSoftDeletes()) {
            $column = method_exists($this, 'getDeletedAtColumn') ? $this->getDeletedAtColumn() : 'deleted_at';
            $now = date('Y-m-d H:i:s');
            $this->{$column} = $now;
            $ok = $db->update([$column => $now]);
            if ($ok) {
                $this->fireModelEvent('deleted');
            }
            return $ok;
        }

        $ok = $db->delete();
        if ($ok) {
            $this->fireModelEvent('deleted');
        }
        return $ok;
    }

    public static function hydrate(array $data): static
    {
        $instance = new static();
        foreach ($data as $key => $value) {
            $instance->{$key} = $value;
        }
        $instance->exists = true;
        return $instance;
    }

    public function toArray(): array
    {
        $array = [];
        foreach ($this->attributes as $key => $value) {
            $val = $this->{$key};
            if ($val instanceof \DateTimeInterface) {
                $val = $val->format('Y-m-d H:i:s');
            }
            $array[$key] = $val;
        }

        foreach ($this->relations as $key => $value) {
            if ($value instanceof Collection) {
                $array[$key] = $value->toArray();
            } elseif (is_object($value) && method_exists($value, 'toArray')) {
                $array[$key] = $value->toArray();
            } else {
                $array[$key] = $value;
            }
        }

        if (!empty($this->visible)) {
            $array = array_intersect_key($array, array_flip($this->visible));
        } elseif (!empty($this->hidden)) {
            $array = array_diff_key($array, array_flip($this->hidden));
        }

        return $array;
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }
}
