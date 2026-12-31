<?php

namespace Tests\Fixtures;

class ZenCircularB
{
    public function __construct(public ZenCircularA $a) {}
}
