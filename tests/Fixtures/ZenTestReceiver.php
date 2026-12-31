<?php

namespace Tests\Fixtures;

use App\Core\Attributes\On;
use App\Core\ZenPulseComponent;

class ZenTestReceiver extends ZenPulseComponent
{
    public string $title = 'Sync';
    public int $lastCount = 0;
    public string $lastSender = 'Zen Developer';
    public int $updates = 0;

    #[On('counter-updated')]
    public function syncFromCounter(array $payload = []): void
    {
        $this->lastCount = (int) ($payload['count'] ?? 0);
        $this->lastSender = (string) ($payload['name'] ?? 'Guest');
        $this->updates++;
    }

    public function render(): string
    {
        return '<div><h3>' . e($this->title) . '</h3><p>' . $this->lastCount . '</p><div>' . $this->slot . '</div></div>';
    }
}
