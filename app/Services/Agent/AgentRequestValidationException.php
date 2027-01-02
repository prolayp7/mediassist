<?php

namespace App\Services\Agent;

use RuntimeException;

class AgentRequestValidationException extends RuntimeException
{
    public function __construct(
        private readonly string $errorCategory,
        string $message
    ) {
        parent::__construct($message);
    }

    public function errorCategory(): string
    {
        return $this->errorCategory;
    }
}
