<?php

namespace App\Services\Agent;

use App\Services\{AuditLogService,AuthorizationService};
use Config\AgentOrchestration as AgentOrchestrationConfig;
use Throwable;

final class AgentToolExecutor
{
    private \Closure $clock;
    private AgentOrchestrationConfig $config;

    public function __construct(
        private readonly AgentToolRegistry $registry,
        private readonly AuthorizationService $authorizationService,
        private readonly AuditLogService $auditLogService,
        private readonly AgentSecurityLogger $logger,
        private readonly AgentToolArgumentValidator $argumentValidator = new AgentToolArgumentValidator(),
        private readonly AgentToolResultValidator $resultValidator = new AgentToolResultValidator(),
        ?callable $clock = null,
        ?AgentOrchestrationConfig $config = null,
        private readonly ?AgentDatabaseDeadlineScope $databaseDeadlineScope = null
    ) {
        $this->config = $config ?? new AgentOrchestrationConfig();
        $this->config->validate();
        $this->clock = $clock === null
            ? static fn (): float => hrtime(true) / 1_000_000_000
            : \Closure::fromCallable($clock);
    }

    /**
     * Validate the complete batch before sequentially executing any tool.
     *
     * @param list<array{id: string, name: string, arguments: array}> $calls
     * @return list<array{id: string, name: string, response: array}>
     */
    public function executeBatch(
        int $authenticatedUserId,
        array $calls,
        int $priorToolCallCount,
        float $runDeadline,
        ?string $conversationId = null
    ): array {
        if (
            $authenticatedUserId <= 0
            || ! array_is_list($calls)
            || $calls === []
        ) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }

        if (! $this->config->toolExecutionEnabled) {
            $this->recordLimit('production_tools_disabled');
            throw new AgentToolException(AgentToolException::DISABLED_TOOL);
        }

        if (
            count($calls) > $this->config->maxToolCallsPerResponse
            || $priorToolCallCount + count($calls)
                > $this->config->maxToolCallsPerRun
        ) {
            $this->recordLimit(
                count($calls) > $this->config->maxToolCallsPerResponse
                    ? 'tool_calls_per_response'
                    : 'total_tool_calls'
            );
            throw new AgentToolException(
                AgentToolException::EXECUTION_LIMIT
            );
        }

        $validatedCalls = [];
        $seenIds = [];
        foreach ($calls as $call) {
            if (
                ! is_array($call)
                || array_is_list($call)
                || array_diff(
                    array_keys($call),
                    ['id', 'name', 'arguments']
                ) !== []
                || count($call) !== 3
                || ! is_string($call['id'] ?? null)
                || trim($call['id']) === ''
                || strlen($call['id']) > 128
                || ! mb_check_encoding($call['id'], 'UTF-8')
                || preg_match('/[\x00-\x1F\x7F]/', $call['id']) === 1
                || isset($seenIds[$call['id']])
                || ! is_string($call['name'] ?? null)
                || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $call['name']) !== 1
                || ! is_array($call['arguments'] ?? null)
                || (
                    $call['arguments'] !== []
                    && array_is_list($call['arguments'])
                )
            ) {
                throw new AgentToolException(
                    AgentToolException::INVALID_ARGUMENTS
                );
            }

            $tool = $this->registry->get($call['name']);
            if ($tool === null) {
                $category = $this->registry->isDisabled($call['name'])
                    ? AgentToolException::DISABLED_TOOL
                    : AgentToolException::UNKNOWN_TOOL;
                $this->recordToolFailure(
                    $call['name'],
                    $category
                );
                throw new AgentToolException($category);
            }

            $arguments = $this->argumentValidator->validate(
                $call['arguments'],
                $tool->argumentSchema()
            );
            $seenIds[$call['id']] = true;
            $validatedCalls[] = [
                'id' => $call['id'],
                'tool' => $tool,
                'arguments' => $arguments,
            ];
        }

        $responses = [];
        foreach ($validatedCalls as $validatedCall) {
            $deadline = AgentExecutionDeadline::forTool(
                $runDeadline,
                $this->config->maxToolExecutionSeconds,
                $this->clock
            );
            $startedAt = ($this->clock)();
            try {
                $operation = function () use (
                    $authenticatedUserId,
                    $validatedCall,
                    $deadline,
                    $startedAt,
                    $conversationId
                ): array {
                    $this->authorize(
                        $authenticatedUserId,
                        $validatedCall['tool'],
                        $deadline
                    );
                    $result = $validatedCall['tool']->execute(
                        $authenticatedUserId,
                        $validatedCall['arguments'],
                        $deadline,
                        $conversationId
                    );
                    $deadline->assertActive();

                    $safeResult = $this->resultValidator->validate(
                        $result,
                        $validatedCall['tool']->resultSchema()
                    );
                    $deadline->assertActive();
                    $durationMs = max(
                        0,
                        (int) ((($this->clock)() - $startedAt) * 1000)
                    );

                    try {
                        $this->auditLogService->record(
                            $authenticatedUserId,
                            'agent.tool.executed',
                            'agent_tool',
                            null,
                            metadata: [
                                'tool_name' => $validatedCall['tool']->name(),
                                'outcome' => 'completed',
                                'duration_ms' => $durationMs,
                            ]
                        );
                    } catch (AgentToolException $exception) {
                        throw $exception;
                    } catch (Throwable) {
                        throw new AgentToolException(
                            AgentToolException::AUDIT_FAILURE
                        );
                    }
                    $deadline->assertActive();

                    return $safeResult;
                };
                $safeResult = $this->databaseDeadlineScope === null
                    ? $operation()
                    : $this->databaseDeadlineScope->run(
                        $deadline,
                        $operation
                    );
            } catch (AgentToolException $exception) {
                $this->recordToolFailure(
                    $validatedCall['tool']->name(),
                    $exception->category()
                );
                throw $exception;
            } catch (Throwable) {
                $this->recordToolFailure(
                    $validatedCall['tool']->name(),
                    AgentToolException::TOOL_FAILURE
                );
                throw new AgentToolException(
                    AgentToolException::TOOL_FAILURE
                );
            }

            $durationMs = max(
                0,
                (int) ((($this->clock)() - $startedAt) * 1000)
            );
            if (
                $deadline->isExceeded()
            ) {
                $this->recordLimit('tool_timeout');
                $this->recordToolFailure(
                    $validatedCall['tool']->name(),
                    AgentToolException::TOOL_TIMEOUT,
                    $durationMs
                );
                throw new AgentToolException(
                    AgentToolException::TOOL_TIMEOUT
                );
            }

            $this->logger->record(
                'agent.tool.completed',
                [
                    'tool_name' => $validatedCall['tool']->name(),
                    'tool_category' => $validatedCall['tool']->category(),
                    'outcome' => 'tool_completed',
                    'duration_ms' => $durationMs,
                ]
            );
            $responses[] = [
                'id' => $validatedCall['id'],
                'name' => $validatedCall['tool']->name(),
                'response' => $safeResult,
            ];
        }

        return $responses;
    }

    private function authorize(
        int $authenticatedUserId,
        AgentToolInterface $tool,
        AgentExecutionDeadline $deadline
    ): void {
        try {
            $deadline->assertActive();
            $hasRole = false;
            foreach ($tool->allowedRoles() as $role) {
                if ($this->authorizationService->hasRole(
                    $authenticatedUserId,
                    $role,
                    $deadline
                )) {
                    $hasRole = true;
                    break;
                }
            }

            if (
                ! $hasRole
                || ! $this->authorizationService->hasPermission(
                    $authenticatedUserId,
                    $tool->requiredPermission(),
                    $deadline
                )
            ) {
                $this->recordToolFailure(
                    $tool->name(),
                    AgentToolException::AUTHORIZATION_DENIED
                );
                throw new AgentToolException(
                    AgentToolException::AUTHORIZATION_DENIED
                );
            }
            $deadline->assertActive();
        } catch (AgentToolException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->recordToolFailure(
                $tool->name(),
                AgentToolException::AUTHORIZATION_DENIED
            );
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }
    }

    private function recordToolFailure(
        string $toolName,
        string $category,
        int $durationMs = 0
    ): void {
        $this->logger->record(
            'agent.tool.failed',
            [
                'tool_name' => $toolName,
                'tool_category' => 'read',
                'outcome' => 'tool_failed',
                'error_category' => $category,
                'duration_ms' => $durationMs,
            ]
        );
    }

    private function recordLimit(string $category): void
    {
        $this->logger->record(
            'agent.execution.limit_reached',
            [
                'limit_category' => $category,
                'outcome' => 'limit_reached',
            ]
        );
    }
}
