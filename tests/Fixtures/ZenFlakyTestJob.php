<?php

namespace Tests\Fixtures;

use App\Core\Job;

class ZenFlakyTestJob extends Job
{
    public static int $runs = 0;

    public function handle(): void
    {
        self::$runs++;
        throw new \RuntimeException('Simulated failure #' . self::$runs);
    }
}
