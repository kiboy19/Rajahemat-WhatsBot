<?php

namespace App\Domains\Waha\Exceptions;

use RuntimeException;
use Throwable;

class WahaClientException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
