<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\Api\ErrorCode;
use RuntimeException;

class ApiException extends RuntimeException
{
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly int $status = 400,
    ) {
        parent::__construct($message);
    }

    public static function forbidden(string $message = 'No tienes permiso para realizar esta acción.'): self
    {
        return new self(ErrorCode::Forbidden, $message, 403);
    }

    public static function invalidTransition(string $message): self
    {
        return new self(ErrorCode::InvalidTransition, $message, 422);
    }
}
