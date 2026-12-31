<?php

namespace Tests\Fixtures;

use App\Core\Request;

class ZenTimingOnionMiddleware
{
    public static array $trace = [];

    public function handle(Request $request, callable $next): mixed
    {
        self::$trace[] = 'before';
        $response = $next($request);
        self::$trace[] = 'after';
        if (is_string($response)) {
            return $response . '|wrapped';
        }
        return $response;
    }
}
