<?php

namespace Tests\Fixtures;

class ZenTestMidtransGateway implements ZenTestPaymentGateway
{
    public function provider(): string
    {
        return 'midtrans';
    }
}
