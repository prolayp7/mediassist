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



if (! function_exists('validateDate')) {
    /**
     * Validate a date string in YYYY-MM-DD format.
     *
     * @throws InvalidArgumentException if the date is invalid
     */

    function validateDate(string $date, string $field): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $parsed === false
            || ($errors !== false && (
                $errors['warning_count'] > 0
                || $errors['error_count'] > 0
            ))
            || $parsed->format('Y-m-d') !== $date
        ) {
            throw new InvalidArgumentException(
                "{$field} must use YYYY-MM-DD format."
            );
        }

        return $date;
    }
}