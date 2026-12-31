<?php

namespace App\Core\Attributes;

use Attribute;

/**
 * Attach OpenAPI 3.0 documentation metadata directly to API controller actions (FastAPI-style).
 *
 * Example:
 *   #[ApiDoc(
 *       summary: 'List products with filtering, sorting & pagination',
 *       tag: 'Products',
 *       query: ['search' => 'Search keyword', 'sort' => 'e.g. -price,name', 'per_page' => 'Items per page (max 100)'],
 *       responses: [200 => 'Paginated list of products']
 *   )]
 */
#[Attribute(Attribute::TARGET_METHOD)]
class ApiDoc
{
    public function __construct(
        public string $summary = '',
        public string $description = '',
        public ?string $tag = null,
        public array $query = [],
        public array $responses = [],
        public bool $deprecated = false,
        public ?string $security = null
    ) {}
}
