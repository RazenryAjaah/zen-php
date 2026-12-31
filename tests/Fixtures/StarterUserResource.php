<?php

namespace Tests\Fixtures;

use App\Core\ApiResource;

class StarterUserResource extends ApiResource
{
    public function toArray(): array
    {
        return [
            'id'    => $this->resource->id ?? null,
            'name'  => $this->resource->name ?? null,
            'email' => $this->resource->email ?? null,
        ];
    }
}
