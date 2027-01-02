<?php

namespace App\Services;

use RuntimeException;

class KnowledgeIndexingExecutionException extends RuntimeException
{
    public function __construct(
        public readonly string $outcome,
        public readonly string $errorCode,
        public readonly ?int $httpStatus = null
    ) {
        $message = match ($outcome) {
            'authorization_rejected' => (
                'Python rejected the delegated execution authorization.'
            ),
            'request_rejected' => (
                'Python rejected the indexing execution request.'
            ),
            'execution_error' => (
                'Python execution failed before acceptance was confirmed.'
            ),
            default => (
                'The Python indexing outcome could not be confirmed.'
            ),
        };

        parent::__construct($message);
    }
}
