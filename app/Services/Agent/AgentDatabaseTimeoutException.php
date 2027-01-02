<?php

namespace App\Services\Agent;

final class AgentDatabaseTimeoutException extends AgentToolException
{
    public function __construct()
    {
        parent::__construct(AgentToolException::TOOL_TIMEOUT);
    }
}
