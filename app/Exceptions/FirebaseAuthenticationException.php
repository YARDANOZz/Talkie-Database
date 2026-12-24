<?php

namespace App\Exceptions;

use RuntimeException;

class FirebaseAuthenticationException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $statusCode = 401,
    ) {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
