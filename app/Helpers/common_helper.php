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


if (! function_exists('encode')) {
    /**
     * Encode an array as a JSON string, or return null if the array is empty.
     *
     * @throws JsonException if encoding fails
     */
    function encode(array $data): ?string
    {
        if ($data === []) {
            return null;
        }

        return json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );
    }
}


if (! function_exists('decode')) {
    /**
     * Decode a JSON string into an array, or return null if the string is null or empty.
     * @throws JsonException if decoding fails
     */
    function decode(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}


if (! function_exists('validateUserId')) {
    /**
     * Validate the supplied user ID.
     */
    function validateUserId(int $userId): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'A valid user ID is required.'
            );
        }
    }
}