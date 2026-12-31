<?php

namespace App\Core;

use App\Core\Attributes\ApiDoc;
use App\Middleware\ApiKeyMiddleware;
use App\Middleware\AuthMiddleware;
use App\Middleware\IdempotencyMiddleware;

/**
 * FastAPI-Style Dynamic OpenAPI 3.0.3 Generator, Postman v2.1 Exporter & TypeScript Interface Generator.
 *
 * Automatically reflects:
 *  - Registered API routes, path parameters & middleware (BearerAuth, ApiKeyAuth, Idempotency-Key)
 *  - `FormRequest::rules()` -> exact OpenAPI JSON Schema & TypeScript input types
 *  - PHP 8 `#[ApiDoc(...)]` attributes -> summary, description, tags, query params & custom responses
 */
class OpenApiGenerator
{
    public static function generate(): array
    {
        $paths = [];
        $schemas = self::baseSchemas();

        foreach (Route::all() as $route) {
            $uri = $route['original_uri'];
            if (!str_starts_with($uri, '/api/') && !in_array($uri, ['/health', '/ready'], true)) {
                continue;
            }

            $method = strtolower($route['method']);
            if ($method === 'options') {
                continue;
            }

            $reflection = self::reflectCallback($route['callback'] ?? null);
            $apiDoc = self::extractApiDoc($reflection);
            $formRequestClass = self::extractFormRequestClass($reflection);

            $segments = array_values(array_filter(explode('/', trim($uri, '/'))));
            $tag = $apiDoc?->tag;
            if (!$tag) {
                $tag = 'System';
                if (($segments[0] ?? '') === 'api') {
                    $tag = ucfirst($segments[2] ?? $segments[1] ?? 'API');
                }
            }

            $parameters = [];
            foreach ($route['params'] ?? [] as $param) {
                $parameters[] = [
                    'name'     => $param,
                    'in'       => 'path',
                    'required' => true,
                    'schema'   => ['type' => 'string'],
                ];
            }

            // Query parameters from #[ApiDoc(query: [...])]
            if ($apiDoc && !empty($apiDoc->query)) {
                foreach ($apiDoc->query as $qName => $qDesc) {
                    $parameters[] = [
                        'name'        => (string) $qName,
                        'in'          => 'query',
                        'required'    => false,
                        'description' => is_string($qDesc) ? $qDesc : '',
                        'schema'      => ['type' => 'string'],
                    ];
                }
            }

            // Detect Idempotency-Key middleware
            $middlewares = $route['middleware'] ?? [];
            if (self::hasMiddleware($middlewares, [IdempotencyMiddleware::class, 'idempotent'])) {
                $parameters[] = [
                    'name'        => 'Idempotency-Key',
                    'in'          => 'header',
                    'required'    => false,
                    'description' => 'Unique client key to safely retry mutating requests without duplicates.',
                    'schema'      => ['type' => 'string', 'example' => 'idem_9f8e7d6c5b4a'],
                ];
            }

            $responses = self::buildResponses($apiDoc, $method);

            $operation = [
                'tags'        => [$tag],
                'summary'     => ($apiDoc && $apiDoc->summary !== '')
                    ? $apiDoc->summary
                    : self::buildSummary($method, $uri, $route['name'] ?? null),
                'operationId' => $route['name'] ?? ($method . '_' . preg_replace('/[^a-zA-Z0-9_]/', '_', trim($uri, '/'))),
                'responses'   => $responses,
            ];

            if ($apiDoc && $apiDoc->description !== '') {
                $operation['description'] = $apiDoc->description;
            }
            if ($apiDoc && $apiDoc->deprecated) {
                $operation['deprecated'] = true;
            }
            if (!empty($parameters)) {
                $operation['parameters'] = $parameters;
            }

            // Detect Security schemes automatically from middleware OR #[ApiDoc(security: ...)]
            $security = [];
            if ($apiDoc && $apiDoc->security) {
                $security[] = [$apiDoc->security => []];
            } else {
                if (self::hasMiddleware($middlewares, [AuthMiddleware::class, 'auth'])) {
                    $security[] = ['BearerAuth' => []];
                }
                if (self::hasMiddleware($middlewares, [ApiKeyMiddleware::class, 'apikey'])) {
                    $security[] = ['ApiKeyAuth' => []];
                }
            }
            if (!empty($security)) {
                $operation['security'] = $security;
            }

            // Auto-build RequestBody schema from injected FormRequest::rules()!
            if (in_array($method, ['post', 'put', 'patch'], true)) {
                if ($formRequestClass !== null) {
                    $schemaName = (new \ReflectionClass($formRequestClass))->getShortName();
                    $schemas[$schemaName] = self::rulesToJsonSchema(self::extractRules($formRequestClass));
                    $bodySchema = ['$ref' => "#/components/schemas/{$schemaName}"];
                } else {
                    $bodySchema = ['type' => 'object'];
                }

                $operation['requestBody'] = [
                    'required' => true,
                    'content'  => [
                        'application/json' => [
                            'schema' => $bodySchema,
                        ],
                    ],
                ];
            }

            $paths[$uri][$method] = $operation;
        }

        return [
            'openapi' => '3.0.3',
            'info'    => [
                'title'       => (getenv('APP_NAME') ?: 'Zen PHP Framework') . ' API',
                'description' => 'Auto-generated OpenAPI 3.0.3 specification from Zen PHP routes, FormRequests & #[ApiDoc] attributes.',
                'version'     => '11.0.0',
            ],
            'servers' => [
                ['url' => '/', 'description' => 'Current Server'],
            ],
            'components' => [
                'securitySchemes' => [
                    'BearerAuth' => [
                        'type'         => 'http',
                        'scheme'       => 'bearer',
                        'bearerFormat' => 'JWT',
                    ],
                    'ApiKeyAuth' => [
                        'type' => 'apiKey',
                        'in'   => 'header',
                        'name' => 'X-API-Key',
                    ],
                ],
                'schemas' => $schemas,
            ],
            'paths' => $paths,
        ];
    }

    /**
     * Export a ready-to-import Postman Collection v2.1 JSON array.
     */
    public static function exportPostman(): array
    {
        $spec = self::generate();
        $folders = [];

        foreach ($spec['paths'] as $uri => $methods) {
            foreach ($methods as $method => $op) {
                $tag = $op['tags'][0] ?? 'General';
                $rawUrl = '{{base_url}}' . preg_replace('/\{([a-zA-Z0-9_]+)\}/', ':$1', $uri);

                $headers = [
                    ['key' => 'Accept', 'value' => 'application/json'],
                ];

                if (!empty($op['security'])) {
                    foreach ($op['security'] as $sec) {
                        if (isset($sec['BearerAuth'])) {
                            $headers[] = ['key' => 'Authorization', 'value' => 'Bearer {{bearer_token}}'];
                        }
                        if (isset($sec['ApiKeyAuth'])) {
                            $headers[] = ['key' => 'X-API-Key', 'value' => '{{api_key}}'];
                        }
                    }
                }

                $request = [
                    'method' => strtoupper($method),
                    'header' => $headers,
                    'url'    => [
                        'raw'  => $rawUrl,
                        'host' => ['{{base_url}}'],
                        'path' => array_values(array_filter(explode('/', ltrim($uri, '/')))),
                    ],
                ];

                if (isset($op['requestBody']['content']['application/json']['schema'])) {
                    $headers[] = ['key' => 'Content-Type', 'value' => 'application/json'];
                    $request['header'] = $headers;
                    $sample = self::schemaToSample($op['requestBody']['content']['application/json']['schema'], $spec['components']['schemas']);
                    $request['body'] = [
                        'mode' => 'raw',
                        'raw'  => (string) json_encode($sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                    ];
                }

                $folders[$tag][] = [
                    'name'    => $op['summary'] ?? (strtoupper($method) . ' ' . $uri),
                    'request' => $request,
                ];
            }
        }

        $items = [];
        foreach ($folders as $folderName => $requests) {
            $items[] = [
                'name' => $folderName,
                'item' => $requests,
            ];
        }

        return [
            'info' => [
                'name'   => $spec['info']['title'],
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'variable' => [
                ['key' => 'base_url', 'value' => 'http://localhost:8000'],
                ['key' => 'bearer_token', 'value' => ''],
                ['key' => 'api_key', 'value' => ''],
            ],
            'item' => $items,
        ];
    }

    /**
     * Export TypeScript interfaces (`api-types.ts`) for React / Next.js / Vue / Mobile frontends.
     */
    public static function exportTypeScript(): string
    {
        $spec = self::generate();
        $lines = [
            '// Auto-generated by Zen PHP Framework (`php zen api:export types`)',
            '// Do not edit manually — regenerate whenever FormRequests or API routes change.',
            '',
            'export interface ApiMeta {',
            '  request_id?: string;',
            '  timestamp: string;',
            '  pagination?: PaginationMeta;',
            '  cursor?: CursorMeta;',
            '}',
            '',
            'export interface PaginationMeta {',
            '  current_page: number;',
            '  last_page: number;',
            '  per_page: number;',
            '  total: number;',
            '}',
            '',
            'export interface CursorMeta {',
            '  per_page: number;',
            '  next_cursor: string | null;',
            '  has_more: boolean;',
            '}',
            '',
            'export interface ApiLinks {',
            '  first: string | null;',
            '  last: string | null;',
            '  prev: string | null;',
            '  next: string | null;',
            '}',
            '',
            'export interface ApiResponse<T = unknown> {',
            '  success: true;',
            '  status_code: number;',
            '  message: string;',
            '  data: T;',
            '  links?: ApiLinks;',
            '  meta: ApiMeta;',
            '}',
            '',
            'export interface ApiErrorResponse {',
            '  success: false;',
            '  status_code: number;',
            '  error_code: string;',
            '  message: string;',
            '  errors?: Record<string, string[]>;',
            '  meta: ApiMeta;',
            '}',
            '',
        ];

        $skipSchemas = ['ApiSuccessEnvelope', 'ApiErrorEnvelope'];
        foreach ($spec['components']['schemas'] ?? [] as $name => $schema) {
            if (in_array($name, $skipSchemas, true)) {
                continue;
            }
            $required = $schema['required'] ?? [];
            $lines[] = "export interface {$name} {";
            foreach ($schema['properties'] ?? [] as $prop => $def) {
                $isReq = in_array($prop, $required, true);
                $tsType = self::jsonSchemaToTsType($def);
                $opt = $isReq ? '' : '?';
                $nullable = !empty($def['nullable']) ? ' | null' : '';
                $lines[] = "  {$prop}{$opt}: {$tsType}{$nullable};";
            }
            $lines[] = '}';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    protected static function baseSchemas(): array
    {
        return [
            'ApiSuccessEnvelope' => [
                'type'       => 'object',
                'properties' => [
                    'success'     => ['type' => 'boolean', 'example' => true],
                    'status_code' => ['type' => 'integer', 'example' => 200],
                    'message'     => ['type' => 'string', 'example' => 'Success'],
                    'data'        => ['type' => 'object', 'nullable' => true],
                    'meta'        => [
                        'type'       => 'object',
                        'properties' => [
                            'request_id' => ['type' => 'string', 'example' => 'req_a1b2c3d4'],
                            'timestamp'  => ['type' => 'string', 'format' => 'date-time'],
                        ],
                    ],
                ],
            ],
            'ApiErrorEnvelope' => [
                'type'       => 'object',
                'properties' => [
                    'success'     => ['type' => 'boolean', 'example' => false],
                    'status_code' => ['type' => 'integer', 'example' => 422],
                    'error_code'  => ['type' => 'string', 'example' => 'VALIDATION_ERROR'],
                    'message'     => ['type' => 'string', 'example' => 'Validation failed'],
                    'errors'      => ['type' => 'object', 'nullable' => true],
                    'meta'        => [
                        'type'       => 'object',
                        'properties' => [
                            'request_id' => ['type' => 'string'],
                            'timestamp'  => ['type' => 'string', 'format' => 'date-time'],
                        ],
                    ],
                ],
            ],
        ];
    }

    protected static function buildResponses(?ApiDoc $apiDoc, string $method): array
    {
        $successCode = $method === 'post' ? '201' : '200';
        $responses = [];

        if ($apiDoc && !empty($apiDoc->responses)) {
            foreach ($apiDoc->responses as $code => $desc) {
                $codeStr = (string) $code;
                $isErr = ((int) $code) >= 400;
                $responses[$codeStr] = [
                    'description' => (string) $desc,
                    'content'     => [
                        'application/json' => [
                            'schema' => [
                                '$ref' => $isErr
                                    ? '#/components/schemas/ApiErrorEnvelope'
                                    : '#/components/schemas/ApiSuccessEnvelope',
                            ],
                        ],
                    ],
                ];
            }
            return $responses;
        }

        $responses[$successCode] = [
            'description' => 'Successful response',
            'content'     => [
                'application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/ApiSuccessEnvelope'],
                ],
            ],
        ];

        return $responses;
    }

    protected static function reflectCallback(mixed $callback): ?\ReflectionFunctionAbstract
    {
        try {
            if (is_array($callback) && count($callback) === 2 && is_string($callback[0]) && class_exists($callback[0]) && method_exists($callback[0], $callback[1])) {
                return new \ReflectionMethod($callback[0], $callback[1]);
            }
            if ($callback instanceof \Closure) {
                return new \ReflectionFunction($callback);
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    protected static function extractApiDoc(?\ReflectionFunctionAbstract $ref): ?ApiDoc
    {
        if (!$ref) {
            return null;
        }
        $attrs = $ref->getAttributes(ApiDoc::class);
        if (empty($attrs)) {
            return null;
        }
        /** @var ApiDoc $instance */
        $instance = $attrs[0]->newInstance();
        return $instance;
    }

    protected static function extractFormRequestClass(?\ReflectionFunctionAbstract $ref): ?string
    {
        if (!$ref) {
            return null;
        }
        foreach ($ref->getParameters() as $param) {
            $type = $param->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $class = $type->getName();
                if (class_exists($class) && is_subclass_of($class, FormRequest::class)) {
                    return $class;
                }
            }
        }
        return null;
    }

    protected static function extractRules(string $formRequestClass): array
    {
        try {
            $rc = new \ReflectionClass($formRequestClass);
            /** @var FormRequest $instance */
            $instance = $rc->newInstanceWithoutConstructor();
            $rules = $instance->rules();
            return is_array($rules) ? $rules : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Convert Zen Validator rules into an OpenAPI 3.0.3 JSON Schema object.
     */
    public static function rulesToJsonSchema(array $rules): array
    {
        $properties = [];
        $required = [];

        foreach ($rules as $field => $ruleDef) {
            if (str_contains((string) $field, '*')) {
                continue;
            }
            $ruleList = is_array($ruleDef) ? $ruleDef : explode('|', (string) $ruleDef);
            $prop = ['type' => 'string'];

            foreach ($ruleList as $rule) {
                $rule = trim((string) $rule);
                if ($rule === '') {
                    continue;
                }

                [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);
                $name = strtolower($name);

                switch ($name) {
                    case 'required':
                        $required[] = $field;
                        break;
                    case 'nullable':
                        $prop['nullable'] = true;
                        break;
                    case 'integer':
                    case 'int':
                        $prop['type'] = 'integer';
                        break;
                    case 'numeric':
                    case 'float':
                        $prop['type'] = 'number';
                        break;
                    case 'boolean':
                    case 'bool':
                        $prop['type'] = 'boolean';
                        break;
                    case 'array':
                        $prop['type'] = 'array';
                        $prop['items'] = ['type' => 'string'];
                        break;
                    case 'email':
                        $prop['type'] = 'string';
                        $prop['format'] = 'email';
                        $prop['example'] = 'user@example.com';
                        break;
                    case 'url':
                        $prop['type'] = 'string';
                        $prop['format'] = 'uri';
                        break;
                    case 'uuid':
                        $prop['type'] = 'string';
                        $prop['format'] = 'uuid';
                        break;
                    case 'date':
                        $prop['type'] = 'string';
                        $prop['format'] = 'date';
                        break;
                    case 'in':
                        if ($param !== null) {
                            $prop['enum'] = array_map('trim', explode(',', $param));
                        }
                        break;
                    case 'min':
                        if ($param !== null && is_numeric($param)) {
                            if (in_array($prop['type'], ['integer', 'number'], true)) {
                                $prop['minimum'] = (float) $param;
                            } else {
                                $prop['minLength'] = (int) $param;
                            }
                        }
                        break;
                    case 'max':
                        if ($param !== null && is_numeric($param)) {
                            if (in_array($prop['type'], ['integer', 'number'], true)) {
                                $prop['maximum'] = (float) $param;
                            } else {
                                $prop['maxLength'] = (int) $param;
                            }
                        }
                        break;
                }
            }

            $properties[$field] = $prop;
        }

        $schema = [
            'type'       => 'object',
            'properties' => $properties,
        ];
        if (!empty($required)) {
            $schema['required'] = array_values(array_unique($required));
        }
        return $schema;
    }

    protected static function hasMiddleware(array $routeMiddlewares, array $targets): bool
    {
        foreach ($routeMiddlewares as $mw) {
            if (!is_string($mw)) {
                continue;
            }
            $base = explode(':', $mw, 2)[0];
            foreach ($targets as $target) {
                if (strcasecmp($mw, $target) === 0 || strcasecmp($base, $target) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    protected static function schemaToSample(array $schema, array $components): array
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $name = basename($schema['$ref']);
            $schema = $components[$name] ?? ['type' => 'object'];
        }

        $sample = [];
        foreach ($schema['properties'] ?? [] as $field => $def) {
            if (isset($def['example'])) {
                $sample[$field] = $def['example'];
            } elseif (isset($def['enum'][0])) {
                $sample[$field] = $def['enum'][0];
            } else {
                $sample[$field] = match ($def['type'] ?? 'string') {
                    'integer' => 1,
                    'number'  => 100.0,
                    'boolean' => true,
                    'array'   => [],
                    default   => $field === 'password' ? 'Secret123!' : "sample_{$field}",
                };
            }
        }
        return $sample;
    }

    protected static function jsonSchemaToTsType(array $def): string
    {
        if (!empty($def['enum']) && is_array($def['enum'])) {
            return implode(' | ', array_map(static fn($v) => "'" . addslashes((string) $v) . "'", $def['enum']));
        }
        return match ($def['type'] ?? 'string') {
            'integer', 'number' => 'number',
            'boolean'           => 'boolean',
            'array'             => 'unknown[]',
            'object'            => 'Record<string, unknown>',
            default             => 'string',
        };
    }

    protected static function buildSummary(string $method, string $uri, ?string $name): string
    {
        if ($name) {
            return strtoupper($method) . ' ' . $uri . " ({$name})";
        }
        return strtoupper($method) . ' ' . $uri;
    }
}
