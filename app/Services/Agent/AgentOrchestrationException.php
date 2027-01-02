<?php

namespace App\Services\Agent;

use RuntimeException;

final class AgentOrchestrationException extends RuntimeException
{
    public const PROCESSING_NOT_APPROVED = 'processing_not_approved';
    public const AUTHENTICATION_REQUIRED = 'authentication_required';
    public const AUTHORIZATION_DENIED = 'authorization_denied';
    public const EXECUTION_LIMIT = 'execution_limit';
    public const PROVIDER_FAILURE = 'provider_failure';
    public const TOOL_FAILURE = 'tool_failure';
    public const TOOL_TIMEOUT = 'tool_timeout';
    public const INVALID_OUTPUT = 'invalid_output';
    public const INVALID_REQUEST = 'invalid_request';

    private const SAFE_MESSAGES = [
        self::PROCESSING_NOT_APPROVED => 'The assistant is not enabled for external processing.',
        self::AUTHENTICATION_REQUIRED => 'Authentication is required to use the assistant.',
        self::AUTHORIZATION_DENIED => 'You are not authorized to use the assistant.',
        self::EXECUTION_LIMIT => 'The assistant execution limit was reached.',
        self::PROVIDER_FAILURE => 'The assistant could not complete the request.',
        self::TOOL_FAILURE => 'The assistant could not complete the requested operation.',
        self::TOOL_TIMEOUT => 'The assistant operation exceeded its execution limit.',
        self::INVALID_OUTPUT => 'The assistant could not produce a safe response.',
        self::INVALID_REQUEST => 'The assistant request is invalid.',
    ];

    public function __construct(private readonly string $category)
    {
        parent::__construct(
            self::SAFE_MESSAGES[$category] ?? 'The assistant request failed safely.'
        );
    }

    public function category(): string
    {
        return $this->category;
    }
}
