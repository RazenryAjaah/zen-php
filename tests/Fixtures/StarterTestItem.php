<?php

namespace Tests\Fixtures;

use App\Core\Model;

class StarterTestItem extends Model
{
    protected $table = 'test_items';
    protected $fillable = ['name', 'price', 'description'];
    protected $casts = ['price' => 'integer'];
}
