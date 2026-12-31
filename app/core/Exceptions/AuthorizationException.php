<?php

namespace App\Core\Exceptions;

class AuthorizationException extends HttpException
{
    public function __construct(string $message = 'This action is unauthorized.', ?string $hint = null)
    {
        parent::__construct(403, $message, [], $hint);
    }
}
