<?php

namespace App\Core\Exceptions;

class ValidationException extends HttpException
{
    protected array $errors;

    public function __construct(array $errors, string $message = 'Validation failed.')
    {
        $this->errors = $errors;
        parent::__construct(422, $message);
    }

    public function errors(): array
    {
        return $this->errors;
    }
}
