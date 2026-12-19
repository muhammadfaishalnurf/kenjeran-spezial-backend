<?php

namespace App\Services;

use RuntimeException;

class MicrosoftGraphException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
    ) {
        parent::__construct($message, $status);
    }
}
