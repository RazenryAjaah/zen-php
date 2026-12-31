<?php

use App\Core\Log;
use App\Core\Scheduler;

/*
|--------------------------------------------------------------------------
| Console & Scheduled Tasks
|--------------------------------------------------------------------------
| Loaded automatically when running `php zen schedule:run`.
*/

Scheduler::call(function () {
    Log::info('Zen PHP Scheduler heartbeat executed');
})->hourly();
