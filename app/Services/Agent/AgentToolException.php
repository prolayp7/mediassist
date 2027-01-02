<?php

namespace App\Services\Agent;

use RuntimeException;

class AgentToolException extends RuntimeException
{
    public const UNKNOWN_TOOL = 'unknown_tool';
    public const DISABLED_TOOL = 'disabled_tool';
    public const INVALID_ARGUMENTS = 'invalid_arguments';
    public const AUTHORIZATION_DENIED = 'authorization_denied';
    public const TOOL_FAILURE = 'tool_failure';
    public const INVALID_RESULT = 'invalid_result';
    public const EXECUTION_LIMIT = 'execution_limit';
    public const TOOL_TIMEOUT = 'tool_timeout';
    public const TIMEOUT_UNAVAILABLE = 'timeout_unavailable';
    public const AUDIT_FAILURE = 'audit_failure';

    private const SAFE_MESSAGES = [
        self::UNKNOWN_TOOL => 'The requested tool is unavailable.',
        self::DISABLED_TOOL => 'The requested tool is not enabled.',
        self::INVALID_ARGUMENTS => 'The tool arguments are invalid.',
        self::AUTHORIZATION_DENIED => 'The requested operation is not authorized.',
        self::TOOL_FAILURE => 'The requested operation could not be completed.',
        self::INVALID_RESULT => 'The operation returned an invalid result.',
        self::EXECUTION_LIMIT => 'The tool execution limit was reached.',
        self::TOOL_TIMEOUT => 'The operation exceeded its execution limit.',
        self::TIMEOUT_UNAVAILABLE => 'The operation could not run with a safe timeout.',
        self::AUDIT_FAILURE => 'The operation could not be safely recorded.',
    ];

    public function __construct(private readonly string $category)
    {
        parent::__construct(
            self::SAFE_MESSAGES[$category] ?? 'The tool request failed safely.'
        );
    }

    public function category(): string
    {
        return $this->category;
    }
}
