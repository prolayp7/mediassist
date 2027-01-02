<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;
use LogicException;

class AgentOrchestration extends BaseConfig
{
    public bool $externalProcessingApproved = false;
    public bool $toolExecutionEnabled = ENVIRONMENT !== 'production';
    public int $maxModelRequests = 6;
    public int $maxToolCallsPerResponse = 3;
    public int $maxToolCallsPerRun = 8;
    public int $maxToolExecutionSeconds = 5;
    public int $maxRunSeconds = 30;
    public int $maxProviderTimeoutSeconds = 12;

    public function __construct()
    {
        parent::__construct();

        $approval = filter_var(
            env('AGENT_LLM_PROCESSING_APPROVED', false),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );
        $this->externalProcessingApproved = $approval === true;
        $this->maxModelRequests = self::boundedInteger(
            env('AGENT_MAX_MODEL_REQUESTS', 6),
            1,
            6
        );
        $this->maxToolCallsPerResponse = self::boundedInteger(
            env('AGENT_MAX_TOOL_CALLS_PER_RESPONSE', 3),
            1,
            3
        );
        $this->maxToolCallsPerRun = self::boundedInteger(
            env('AGENT_MAX_TOOL_CALLS_PER_RUN', 8),
            1,
            8
        );
        $this->maxToolExecutionSeconds = self::boundedInteger(
            env('AGENT_MAX_TOOL_EXECUTION_SECONDS', 5),
            1,
            5
        );
        $this->maxRunSeconds = self::boundedInteger(
            env('AGENT_MAX_RUN_SECONDS', 30),
            1,
            30
        );
        $this->maxProviderTimeoutSeconds = self::boundedInteger(
            env('GEMINI_TIMEOUT_SECONDS', 12),
            1,
            12
        );
    }

    public function validate(): void
    {
        if (
            $this->maxModelRequests < 1
            || $this->maxModelRequests > 6
            || $this->maxToolCallsPerResponse < 1
            || $this->maxToolCallsPerResponse > 3
            || $this->maxToolCallsPerRun < 1
            || $this->maxToolCallsPerRun > 8
            || $this->maxToolExecutionSeconds < 1
            || $this->maxToolExecutionSeconds > 5
            || $this->maxRunSeconds < 1
            || $this->maxRunSeconds > 30
            || $this->maxProviderTimeoutSeconds < 1
            || $this->maxProviderTimeoutSeconds > 12
        ) {
            throw new LogicException(
                'Agent orchestration limits exceed their safe bounds.'
            );
        }
    }

    private static function boundedInteger(
        mixed $value,
        int $minimum,
        int $maximum
    ): int {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if (
            $integer === false
            || $integer < $minimum
            || $integer > $maximum
        ) {
            throw new LogicException(
                'Agent orchestration limit configuration is invalid.'
            );
        }

        return $integer;
    }
}
