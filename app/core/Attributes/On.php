<?php

namespace App\Core\Attributes;

use Attribute;

/**
 * Mark a Zen Pulse component method as a listener for cross-component events.
 *
 * Example:
 *   #[On('cart:added')]
 *   public function handleCartAdded(array $item): void { ... }
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class On
{
    public function __construct(public string $event) {}
}
