<?php

namespace App\Exceptions;

use Exception;

/**
 * Domain / HTTP error that is rendered as the standard API error envelope:
 * { "success": false, "message": "...", "error": { "code": "...", "details": {...} } }
 */
class ApiException extends Exception
{
    public int $status;
    public string $errorCode;
    public array $details;

    public function __construct(string $message, string $errorCode, int $status = 422, array $details = [])
    {
        parent::__construct($message);

        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->details = $details;
    }

    public static function conflict(string $errorCode, string $message, array $details = []): self
    {
        return new self($message, $errorCode, 409, $details);
    }

    public static function unprocessable(string $errorCode, string $message, array $details = []): self
    {
        return new self($message, $errorCode, 422, $details);
    }

    public static function forbidden(string $message, string $errorCode = 'FORBIDDEN', array $details = []): self
    {
        return new self($message, $errorCode, 403, $details);
    }

    public static function notFound(string $message = 'Resource not found.', string $errorCode = 'NOT_FOUND'): self
    {
        return new self($message, $errorCode, 404);
    }
}
