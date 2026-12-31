<?php

namespace App\Core\Exceptions;

class HttpException extends \RuntimeException
{
    protected int $statusCode;
    protected array $headers;
    protected ?string $hint;
    protected string $errorCode;

    public function __construct(
        int $statusCode = 500,
        string $message = '',
        array $headers = [],
        ?string $hint = null,
        ?\Throwable $previous = null,
        ?string $errorCode = null
    ) {
        $this->statusCode = $statusCode;
        $this->headers = $headers;
        $this->hint = $hint;
        $this->errorCode = $errorCode ?: self::defaultErrorCode($statusCode);
        parent::__construct($message ?: self::defaultMessage($statusCode), $statusCode, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getHint(): ?string
    {
        return $this->hint;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public static function defaultMessage(int $code): string
    {
        return match ($code) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            419 => 'Page Expired (CSRF Token Mismatch)',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            503 => 'Service Unavailable',
            default => 'Internal Server Error',
        };
    }

    public static function defaultErrorCode(int $code): string
    {
        return match ($code) {
            400 => 'BAD_REQUEST',
            401 => 'UNAUTHORIZED',
            403 => 'FORBIDDEN',
            404 => 'NOT_FOUND',
            405 => 'METHOD_NOT_ALLOWED',
            409 => 'CONFLICT',
            419 => 'CSRF_TOKEN_MISMATCH',
            422 => 'VALIDATION_ERROR',
            429 => 'RATE_LIMITED',
            503 => 'SERVICE_UNAVAILABLE',
            default => 'INTERNAL_SERVER_ERROR',
        };
    }
}
