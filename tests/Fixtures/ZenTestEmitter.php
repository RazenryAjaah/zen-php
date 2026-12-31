<?php

namespace Tests\Fixtures;

use App\Core\ZenPulseComponent;

class ZenTestEmitter extends ZenPulseComponent
{
    public int $count = 0;
    public string $name = 'Zen Developer';

    public function increment(int $step = 1): void
    {
        $this->count += $step;
        $this->dispatch('counter-updated', ['count' => $this->count, 'name' => $this->name]);
    }

    public function updatedName(string $value): void
    {
        $this->dispatch('counter-updated', ['count' => $this->count, 'name' => $value]);
    }

    public function render(): string
    {
        return '<div><span>' . e($this->name) . '</span><b>' . $this->count . '</b></div>';
    }
}
