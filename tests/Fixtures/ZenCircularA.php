<?php

namespace Tests\Fixtures;

class ZenCircularA
{
    public function __construct(public ZenCircularB $b) {}
}
