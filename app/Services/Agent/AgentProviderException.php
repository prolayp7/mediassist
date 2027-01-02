<?php

namespace App\Services\Agent;

use RuntimeException;

final class AgentProviderException extends RuntimeException
{
    public const INVALID_CONFIGURATION = 'invalid_configuration';
    public const AUTHENTICATION_FAILURE = 'authentication_failure';
    public const RATE_LIMIT = 'rate_limit';
    public const PROVIDER_TIMEOUT = 'provider_timeout';
    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';
    public const INVALID_PROVIDER_RESPONSE = 'invalid_provider_response';
    public const LOCAL_VALIDATION_FAILURE = 'local_validation_failure';
    public const TRANSPORT_FAILURE = 'transport_failure';
    public const INVALID_REQUEST = 'invalid_request';

    private const SAFE_MESSAGES = [
        self::INVALID_CONFIGURATION => 'The Gemini provider is not configured.',
        self::AUTHENTICATION_FAILURE => 'Gemini authentication failed.',
        self::RATE_LIMIT => 'Gemini rate limit reached.',
        self::PROVIDER_TIMEOUT => 'The Gemini request timed out.',
        self::PROVIDER_UNAVAILABLE => 'Gemini is temporarily unavailable.',
        self::INVALID_PROVIDER_RESPONSE => 'Gemini returned an invalid response.',
        self::LOCAL_VALIDATION_FAILURE => 'The provider response failed validation.',
        self::TRANSPORT_FAILURE => 'The Gemini request could not be completed.',
        self::INVALID_REQUEST => 'The provider request is invalid.',
    ];

    public function __construct(
        private readonly string $category,
        private readonly ?int $httpStatus = null
    ) {
        parent::__construct(
            self::SAFE_MESSAGES[$category] ?? 'The provider request failed.'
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

    public function isRetryable(): bool
    {
        return in_array(
            $this->category,
            [
                self::RATE_LIMIT,
                self::PROVIDER_TIMEOUT,
                self::PROVIDER_UNAVAILABLE,
            ],
            true
        );
    }
}
