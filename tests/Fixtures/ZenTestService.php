<?php

namespace Tests\Fixtures;

class ZenTestService
{
    public function __construct(
        public ZenTestRepo $repo,
        public ZenTestPaymentGateway $gateway
    ) {}
}
