<?php

if (! function_exists('isDuplicateKeyException')) {
    /**
     * Determine whether a database exception is caused by a duplicate key violation.
     */
    function isDuplicateKeyException(Throwable $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return (int) $exception->getCode() === 1062
            || str_contains($message, 'duplicate entry')
            || str_contains($message, '1062');
    }
}
