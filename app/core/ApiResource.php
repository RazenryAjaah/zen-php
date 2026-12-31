<?php

namespace App\Core;

abstract class ApiResource
{
    protected mixed $resource;

    public function __construct(mixed $resource)
    {
        $this->resource = is_array($resource) ? (object) $resource : $resource;
    }

    abstract public function toArray(): array;

    public function when(bool $condition, mixed $value, mixed $default = null): mixed
    {
        if ($condition) {
            return is_callable($value) ? $value() : $value;
        }
        return is_callable($default) ? $default() : $default;
    }

    public function whenLoaded(string $relationship, mixed $value = null, mixed $default = null): mixed
    {
        $isLoaded = false;
        if (is_object($this->resource)) {
            if (method_exists($this->resource, 'relationLoaded')) {
                $isLoaded = $this->resource->relationLoaded($relationship);
            } else {
                $isLoaded = isset($this->resource->{$relationship}) && $this->resource->{$relationship} !== null;
            }
        }

        if ($isLoaded) {
            $relVal = is_object($this->resource) ? ($this->resource->{$relationship} ?? null) : null;
            if ($value === null) {
                return $relVal;
            }
            return is_callable($value) ? $value($relVal) : $value;
        }

        return is_callable($default) ? $default() : $default;
    }

    public function mergeWhen(bool $condition, array $data): array
    {
        return $condition ? $data : [];
    }

    public static function make(mixed $resource): ?array
    {
        if ($resource === null) {
            return null;
        }

        if (($resource instanceof Collection || is_array($resource)) && isset($resource[0]) && is_object($resource[0])) {
            return static::collection($resource);
        }

        $instance = new static($resource);
        return $instance->resolve();
    }

    public function resolve(): array
    {
        return $this->toArray();
    }

    public static function collection(mixed $resources): array
    {
        if ($resources instanceof Collection) {
            $resources = $resources->all();
        } elseif ($resources instanceof \Traversable) {
            $resources = iterator_to_array($resources);
        } elseif (!is_array($resources)) {
            $resources = (array) $resources;
        }

        return array_map(function ($item) {
            $instance = new static($item);
            return $instance->resolve();
        }, $resources);
    }

    /**
     * Wrap paginated resource with metadata and links (supports Database\Paginator & arrays).
     */
    public static function paginated(mixed $paginator): array
    {
        $isObj = is_object($paginator);
        $items = $isObj
            ? (method_exists($paginator, 'items') ? $paginator->items() : ($paginator->items ?? []))
            : (is_array($paginator) ? ($paginator['data'] ?? []) : []);

        $lastPage = $isObj
            ? (method_exists($paginator, 'lastPage') ? $paginator->lastPage() : ($paginator->lastPage ?? 1))
            : (is_array($paginator) ? ($paginator['last_page'] ?? 1) : 1);

        $currentPage = $isObj
            ? (method_exists($paginator, 'currentPage') ? $paginator->currentPage() : ($paginator->currentPage ?? 1))
            : (is_array($paginator) ? ($paginator['current_page'] ?? 1) : 1);

        $perPage = $isObj
            ? (method_exists($paginator, 'perPage') ? $paginator->perPage() : ($paginator->perPage ?? 15))
            : (is_array($paginator) ? ($paginator['per_page'] ?? 15) : 15);

        $total = $isObj
            ? (method_exists($paginator, 'total') ? $paginator->total() : ($paginator->total ?? count($items)))
            : (is_array($paginator) ? ($paginator['total'] ?? count($items)) : count($items));

        return [
            'data'  => static::collection($items),
            'links' => [
                'first' => ($isObj && method_exists($paginator, 'url')) ? $paginator->url(1) : null,
                'last'  => ($isObj && method_exists($paginator, 'url')) ? $paginator->url((int)$lastPage) : null,
                'prev'  => ($isObj && method_exists($paginator, 'previousPageUrl')) ? $paginator->previousPageUrl() : null,
                'next'  => ($isObj && method_exists($paginator, 'nextPageUrl')) ? $paginator->nextPageUrl() : null,
            ],
            'meta'  => [
                'current_page' => (int) $currentPage,
                'last_page'    => (int) $lastPage,
                'per_page'     => (int) $perPage,
                'total'        => (int) $total,
            ],
        ];
    }
}
