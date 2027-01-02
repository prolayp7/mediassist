<?php

namespace App\Services\Agent;

use RuntimeException;

final class ElevenLabsProviderException extends RuntimeException
{
    public const INVALID_CONFIGURATION = 'invalid_configuration';
    public const AUTHENTICATION_FAILURE = 'authentication_failure';
    public const PROVIDER_TIMEOUT = 'provider_timeout';
    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';
    public const INVALID_PROVIDER_RESPONSE = 'invalid_provider_response';
    public const TRANSPORT_FAILURE = 'transport_failure';
    public const LOCAL_VALIDATION_FAILURE = 'local_validation_failure';

    private const SAFE_MESSAGES = [
        self::INVALID_CONFIGURATION => 'The voice assistant is not configured.',
        self::AUTHENTICATION_FAILURE => 'Voice provider authentication failed.',
        self::PROVIDER_TIMEOUT => 'The voice provider request timed out.',
        self::PROVIDER_UNAVAILABLE => 'The voice assistant is temporarily unavailable.',
        self::INVALID_PROVIDER_RESPONSE => 'The voice provider returned an invalid response.',
        self::TRANSPORT_FAILURE => 'The voice assistant could not complete the request.',
        self::LOCAL_VALIDATION_FAILURE => 'The voice conversation could not be validated.',
    ];

    public function __construct(
        private readonly string $category,
        private readonly ?int $httpStatus = null
    ) {
        parent::__construct(
            self::SAFE_MESSAGES[$category]
                ?? 'The voice assistant request failed.'
        );
    }

    public function category(): string
    {
        return $this->category;
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
