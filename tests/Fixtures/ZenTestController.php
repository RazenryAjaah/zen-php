<?php

namespace Tests\Fixtures;

use App\Core\Request;

class ZenTestController
{
    public function __construct(public ZenTestService $service) {}

    public function show(Request $request, ZenTestRepo $repo, int $id): string
    {
        return jsonResponse([
            'id'      => $id,
            'repo'    => $repo->tag(),
            'gateway' => $this->service->gateway->provider(),
            'method'  => $request->method(),
        ]);
    }
}
